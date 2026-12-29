// Cobro con tarjeta: la firma se compara con otra implementación (Node) y los
// importes con los de la web. Necesita PHP; si no está, se salta.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createCipheriv, createHmac, randomBytes } from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { datosTienda } from '../scripts/wordpress/tienda.mjs';
import { computeTotals } from '../src/lib/pricing.ts';
import { ROUTES } from '../src/lib/i18n.ts';

const conPhp = spawnSync('php', ['-v']).status === 0;

function firma(clave, pedido, parametros) {
  const c = createCipheriv('des-ede3-cbc', Buffer.from(clave, 'base64'), Buffer.alloc(8)).setAutoPadding(false);
  const datos = Buffer.alloc(Math.ceil(pedido.length / 8) * 8);
  datos.write(pedido);
  const propia = Buffer.concat([c.update(datos), c.final()]);
  return createHmac('sha256', propia).update(parametros).digest('base64');
}

test('tienda.json: mismos precios que el catálogo y rutas con barra final', () => {
  const t = datosTienda();
  assert.equal(t.items['CPKO-500ML'].cent, 700);
  assert.equal(t.items['CPKO-20L'].cent, 13000);
  assert.ok(Object.values(t.items).every((i) => i.es && i.en && i.etiqueta && Number.isInteger(i.cent) && i.cent > 0));
  assert.deepEqual(t.pedido, { es: `${ROUTES.order.es}/`, en: `${ROUTES.order.en}/` });
  assert.deepEqual(t.paises.ES, { es: 'España', en: 'Spain' });
});

test('servidor: firma, importes, pedidos, avisos de Getnet y correos', { skip: !conPhp && 'sin PHP' }, () => {
  const vectores = ['2612ABCDEFGH', '1446068581', '26120001', '261200012'].map((pedido) => {
    const clave = randomBytes(24).toString('base64');
    const parametros = Buffer.from(JSON.stringify({ DS_MERCHANT_ORDER: pedido, x: randomBytes(9).toString('hex') })).toString('base64');
    return { clave, pedido, parametros, firma: firma(clave, pedido, parametros) };
  });
  const totales = [];
  for (const sub of [700, 1000, 1733, 9999, 31500, 130000]) {
    for (const envio of [0, 850, 1499]) {
      for (const iva of [400, 1000, 2100]) {
        for (const incluido of [true, false]) {
          const { vatCents, totalCents } = computeTotals(sub, envio, iva, incluido);
          totales.push([sub, envio, iva, incluido, vatCents, totalCents]);
        }
      }
    }
  }
  const dir = mkdtempSync(join(tmpdir(), 'mew-'));
  try {
    const tienda = join(dir, 'tienda.json');
    writeFileSync(tienda, JSON.stringify(datosTienda()));
    const out = execFileSync('php', ['tests/wordpress/pagos.php', tienda], {
      encoding: 'utf8',
      env: { ...process.env, MEW_SIM_DATOS: '', MEW_VECTORES: JSON.stringify(vectores), MEW_TOTALES: JSON.stringify(totales) },
    });
    assert.match(out, /comprobaciones/);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
