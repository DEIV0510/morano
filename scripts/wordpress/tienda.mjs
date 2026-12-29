// Datos de la tienda para el servidor (pages/tienda.json del plugin): salen de
// los mismos archivos que la web, así el importe cobrado es el publicado.
import { shopData } from '../../src/lib/catalog.ts';
import { getSettings } from '../../src/lib/settings.ts';
import { countryOptions } from '../../src/lib/countries.ts';
import { ROUTES } from '../../src/lib/i18n.ts';
import { contact } from '../../src/lib/config.ts';

const settings = await getSettings();

export function datosTienda() {
  const es = shopData('es');
  const en = shopData('en');
  const paises = {};
  for (const c of countryOptions('es')) paises[c.code] = { es: c.name };
  for (const c of countryOptions('en')) paises[c.code].en = c.name;
  const conBarra = (r) => ({ es: `${r.es}/`, en: `${r.en}/` });
  return {
    ivaBp: settings.vatRateBp,
    ivaIncluido: settings.pricesIncludeVat,
    items: Object.fromEntries(Object.entries(es).map(([sku, i]) => [sku, { es: i.n, en: en[sku].n, etiqueta: i.l, cent: i.p }])),
    paises,
    pedido: conBarra(ROUTES.order),
    condiciones: conBarra(ROUTES.terms),
    vendedor: { nombre: settings.legalName, nif: settings.taxId, whatsapp: contact.whatsapp },
  };
}
