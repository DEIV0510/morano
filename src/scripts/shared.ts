// Utilidades compartidas por los scripts del navegador.
export interface ShopItem {
  n: string; // producto
  l: string; // presentación
  p: number; // precio en céntimos
}

/** Pago con tarjeta: lo rellena el plugin de WordPress cuando está activo. */
export interface PayConfig {
  test: boolean;
  pagar: string;
  estado: string;
  envios: Record<string, [coste: number, gratisDesde: number | null]>;
  islas: boolean;
  nonce?: string;
}

export interface I18n {
  locale: 'es' | 'en';
  strings: Record<string, string>;
  home: string;
  whatsapp: string;
  pay: PayConfig | null; // null = solo pedidos por WhatsApp
  shop: { items: Record<string, ShopItem>; vatBp: number; vatIncluded: boolean; shipping: number | null; freeFrom: number | null };
}

let cached: I18n | undefined;
export function i18n(): I18n {
  if (cached) return cached;
  const el = document.getElementById('me-i18n');
  cached = JSON.parse(el?.textContent || '{}') as I18n;
  return cached;
}

export const tr = (key: string) => i18n().strings[key] ?? key;

/** Petición JSON al servidor de la tienda. */
export async function postJson(url: string, body: unknown): Promise<{ status: number; data: any }> {
  const nonce = i18n().pay?.nonce;
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...(nonce ? { 'X-WP-Nonce': nonce } : {}) },
    body: JSON.stringify(body),
  });
  return { status: res.status, data: await res.json().catch(() => ({})) };
}

/** Lleva al comprador a la página de pago con el formulario que firmó el servidor. */
export function goToPayment(url: string, fields: Record<string, string>) {
  const form = document.createElement('form');
  form.method = 'post';
  form.action = url;
  for (const [name, value] of Object.entries(fields)) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    form.append(input);
  }
  document.body.append(form);
  form.submit();
}

export const reduceMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

export const whatsappUrl = (text: string) => `https://wa.me/${i18n().whatsapp}?text=${encodeURIComponent(text)}`;

/** Abre WhatsApp en otra pestaña; si el navegador lo bloquea, en la misma. */
export function openWhatsApp(text: string): string {
  const url = whatsappUrl(text);
  const w = window.open(url, '_blank');
  if (w) w.opener = null;
  else location.href = url;
  return url;
}

/** Abre un <dialog> modal y devuelve el foco al disparador al cerrar. */
export function openDialog(d: HTMLDialogElement | null, trigger?: Element | null) {
  if (!d || d.open) return;
  d.showModal();
  const back = trigger instanceof HTMLElement ? trigger : (document.activeElement as HTMLElement | null);
  d.addEventListener(
    'close',
    () => {
      if (back && document.contains(back)) back.focus({ preventScroll: true });
    },
    { once: true }
  );
}

export function esc(s: string) {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!);
}
