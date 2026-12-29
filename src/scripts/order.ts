// Página de vuelta del pago: pregunta al servidor cómo quedó el pedido.
import * as cart from './cart-store.ts';
import { esc, goToPayment, i18n, openWhatsApp, postJson, tr } from './shared.ts';
import { shippingText } from './cart.ts';
import { formatMoney } from '../lib/pricing.ts';

const root = document.querySelector<HTMLElement>('[data-order]');

if (root) {
  const { locale, pay } = i18n();
  const $ = <T extends HTMLElement>(name: string) => root.querySelector<T>(`[data-or-${name}]`)!;
  const money = (c: number) => formatMoney(c, locale);
  const q = new URLSearchParams(location.search);
  const ref = q.get('ref') ?? '';
  const t = q.get('t') ?? '';
  const cancelled = q.get('r') === 'ko';
  const retry = $<HTMLButtonElement>('retry');

  const show = (key: string, canRetry = false, text = `${key}Text`) => {
    $('title').textContent = tr(key);
    $('text').textContent = tr(text);
    retry.hidden = !canRetry || !pay;
  };

  const paint = (d: any) => {
    $('ref').hidden = false;
    $('ref').textContent = tr('order.reference').replace('{ref}', d.ref);
    $('test').hidden = !d.prueba;
    $('summary').hidden = false;
    $('lines').innerHTML = d.lineas
      .map(
        (l: any) => `<li class="cart-line"><div><p class="cart-line__name">${esc(l.nombre)}</p>
        <p class="cart-line__meta">${Number(l.qty)} × ${esc(l.etiqueta)}</p></div><p class="cart-line__total num">${esc(money(l.importe))}</p></li>`
      )
      .join('');
    $('totals').innerHTML = `
      <dt>${esc(tr('cart.subtotal'))}</dt><dd class="num">${esc(money(d.subtotal))}</dd>
      <dt>${esc(tr('cart.shipping'))}</dt><dd class="num">${esc(shippingText(d.envio))}</dd>
      <dt>${esc(tr(d.ivaIncluido ? 'cart.vatIncludedLine' : 'cart.vat'))}</dt><dd class="num">${esc(money(d.iva))}</dd>
      <dt class="totals__total">${esc(tr('checkout.total'))}</dt><dd class="totals__total num">${esc(money(d.total))}</dd>`;
  };

  /** El carrito se vacía una sola vez, al confirmarse el pedido que salió de él. */
  const emptyCart = (paidRef: string) => {
    try {
      if (localStorage.getItem(cart.ORDER_KEY) !== paidRef) return;
      localStorage.removeItem(cart.ORDER_KEY);
    } catch {
      return;
    }
    cart.clear();
  };

  // La notificación de Getnet suele llegar antes que el comprador; si no, se pregunta durante un minuto.
  const check = async (left: number) => {
    let data: any = {};
    try {
      ({ data } = await postJson(pay?.estado ?? '/wp-json/mew/v1/estado', { ref, t }));
    } catch {
      /* sin conexión: se vuelve a intentar */
    }
    if (data.code === 'pedido') return show('order.notFound');
    if (data.ok) {
      paint(data);
      if (data.estado === 'pagado') {
        emptyCart(data.ref);
        return show('order.paid');
      }
      if (data.estado === 'revisar') return show('order.review');
      if (data.estado === 'devuelto') return show('order.refunded');
      if (data.estado === 'rechazado' || cancelled) return show('order.failed', true);
    }
    if (left > 0) setTimeout(() => check(left - 1), 4000);
    else show('order.checking', false, 'order.slowText');
  };
  if (ref && t) check(15);
  else show('order.notFound');

  retry.addEventListener('click', async () => {
    if (!pay) return;
    retry.disabled = true;
    try {
      const { data } = await postJson(pay.pagar, { ref, t });
      if (data.ok) return goToPayment(data.url, data.campos);
    } catch {
      /* se avisa abajo */
    }
    retry.disabled = false;
    $('text').textContent = tr('checkout.error');
  });
  addEventListener('pageshow', (e) => {
    if (e.persisted) retry.disabled = false;
  });

  // El cambio de idioma conserva el pedido.
  document.querySelectorAll<HTMLAnchorElement>('[data-lang-switch]').forEach((l) => (l.search = location.search));

  $('whatsapp').addEventListener('click', () => openWhatsApp(tr('wa.orderRef').replace('{ref}', ref)));
}
