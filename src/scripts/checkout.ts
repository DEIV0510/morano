// Finalizar compra: resumen con el envío del país elegido y paso a Getnet.
import * as cart from './cart-store.ts';
import { orderMessage, shippingText } from './cart.ts';
import { esc, goToPayment, i18n, openWhatsApp, postJson, tr } from './shared.ts';
import { formatMoney } from '../lib/pricing.ts';

const { locale, pay } = i18n();
const form = document.querySelector<HTMLFormElement>('[data-checkout]');
const off = document.querySelector<HTMLElement>('[data-co-off]');
const money = (c: number) => formatMoney(c, locale);

if (form && off) {
  const lines = form.querySelector<HTMLElement>('[data-co-lines]')!;
  const totals = form.querySelector<HTMLElement>('[data-co-totals]')!;
  const submit = form.querySelector<HTMLButtonElement>('[data-co-submit]')!;
  const status = form.querySelector<HTMLElement>('[data-form-status]')!;
  const country = form.elements.namedItem('country') as HTMLSelectElement;
  const offText = off.querySelector<HTMLElement>('[data-co-off-text]')!;
  const offWhatsApp = off.querySelector<HTMLButtonElement>('[data-co-whatsapp]')!;
  let busy = false;

  if (pay) {
    const names = new Intl.DisplayNames([locale], { type: 'region' });
    country.append(
      ...Object.keys(pay.envios)
        .map((code) => [names.of(code) ?? code, code] as const)
        .sort((a, b) => a[0].localeCompare(b[0], locale))
        .map(([name, code]) => new Option(name, code, code === 'ES', code === 'ES'))
    );
    form.querySelector<HTMLElement>('[data-co-test]')!.hidden = !pay.test;
  }

  const paint = () => {
    const p = cart.priced(country.value);
    const empty = p.lines.length === 0;
    form.hidden = !pay || empty;
    off.hidden = Boolean(pay) && !empty;
    offText.textContent = tr(empty ? 'checkout.empty' : 'checkout.off');
    offWhatsApp.hidden = empty;
    lines.innerHTML = p.lines
      .map(
        (l) => `<li class="cart-line"><div><p class="cart-line__name">${esc(l.name)}</p>
        <p class="cart-line__meta">${l.qty} × ${esc(l.label)} · ${esc(money(l.unitCents))}</p></div><p class="cart-line__total num">${esc(money(l.lineCents))}</p></li>`
      )
      .join('');
    totals.innerHTML = `
      <dt>${esc(tr('cart.subtotal'))}</dt><dd class="num">${esc(money(p.subtotal))}</dd>
      <dt>${esc(tr('cart.shipping'))}</dt><dd class="num">${esc(shippingText(p.shipping))}</dd>
      <dt>${esc(p.vatIncluded ? tr('cart.vatIncludedLine') : tr('cart.vat'))} (${esc((p.vatBp / 100).toLocaleString(locale))} %)</dt><dd class="num">${esc(money(p.vatCents))}</dd>
      <dt class="totals__total">${esc(tr('checkout.total'))}</dt><dd class="totals__total num">${esc(money(p.totalCents))}</dd>`;
    if (!busy) submit.textContent = tr('checkout.pay').replace('{total}', money(p.totalCents));
    return p;
  };
  paint();
  cart.onChange(paint);
  country.addEventListener('change', paint);
  document.querySelectorAll('[data-co-whatsapp]').forEach((b) => b.addEventListener('click', () => openWhatsApp(orderMessage())));

  const ready = () => {
    busy = false;
    submit.disabled = false;
    paint();
  };
  // Al volver atrás desde la página de pago, el navegador puede restaurar la página tal como quedó.
  addEventListener('pageshow', (e) => {
    if (e.persisted) ready();
  });

  const fail = (message: string, fields: string[] = []) => {
    status.dataset.kind = 'error';
    status.textContent = message;
    const bad = fields.map((n) => form.elements.namedItem(n)).filter((f): f is HTMLInputElement => f instanceof HTMLElement);
    bad.forEach((f) => f.setAttribute('aria-invalid', 'true'));
    bad[0]?.focus();
  };

  form.addEventListener('input', (e) => {
    const f = e.target as HTMLInputElement;
    if (f.getAttribute('aria-invalid') === 'true' && f.checkValidity()) f.removeAttribute('aria-invalid');
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!pay || busy) return;
    status.textContent = '';
    const fields = [...form.querySelectorAll<HTMLInputElement>('input, select, textarea')];
    fields.forEach((f) => f.removeAttribute('aria-invalid'));
    const bad = fields.filter((f) => !f.checkValidity()).map((f) => f.name);
    if (bad.length) return fail(tr('form.error'), bad);

    const p = paint();
    const customer = Object.fromEntries([...new FormData(form)].filter(([k]) => k !== 'acceptTerms'));
    busy = true;
    submit.disabled = true;
    submit.textContent = tr('checkout.processing');
    try {
      const { status: code, data } = await postJson(pay.pagar, {
        locale,
        items: p.lines.map(({ sku, qty }) => ({ sku, qty })),
        total: p.totalCents,
        acceptTerms: true,
        customer,
      });
      if (code === 200 && data.ok) {
        try {
          localStorage.setItem(cart.ORDER_KEY, data.ref);
        } catch {
          /* almacenamiento no disponible */
        }
        return goToPayment(data.url, data.campos);
      }
      ready();
      if (data.code === 'islas') fail(tr('checkout.errorIslands'), data.campos);
      else if (code === 422) fail(tr('form.error'), data.campos);
      else if (code === 409) fail(tr('checkout.errorAmount'));
      else if (code === 429) fail(tr('checkout.errorRate'));
      else fail(tr('checkout.error'));
    } catch {
      ready();
      fail(tr('checkout.error'));
    }
  });
}
