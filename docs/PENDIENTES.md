# Pendientes que requieren a la empresa

Nada de esto impide publicar: cada punto tiene un comportamiento seguro mientras falta.

- **Precios** de las 10 presentaciones de CPKO y PKE (`src/data/catalogo.ts`). Mientras sean `null` se muestra «Precio a consultar» y el botón abre la cotización por WhatsApp.
- **Pago con tarjeta (Getnet)**: programado y apagado. Para encenderlo faltan la clave secreta del TPV, la notificación en línea «HTTP», el correo que recibe los pedidos y el coste de envío por países. Se escriben en WordPress, nunca aquí.
- **Compra autorizada de prueba**: el comercio de pruebas público rechaza todas las tarjetas (SIS0754). Hacerla con las claves de prueba propias antes de pasar a «Real».
- **Envío**: coste por país, plazo de entrega y si se envía a Canarias, Ceuta y Melilla. Sin tarifa, el carrito indica «Se confirma por WhatsApp».
- **IVA**: por defecto 21 % incluido en el precio. Confirmar con el asesor fiscal el tipo de cada producto **antes de cobrar**.
- **Datos legales**: datos registrales y correo público (`src/data/ajustes.ts`) para el aviso legal, la privacidad y las condiciones de compra.
- **Fichas técnicas** de los productos: el cliente las envía (2026-11-05). Mientras tanto no se publica ninguna especificación.
- **Textos de producto**: redactados solo con información documentada (brief y moranogruppo.com). Validarlos con las fichas técnicas.
- **Fotografías de producto** de CPKO y PKE envasados (el brief las menciona; no llegaron).
- **Revisión del inglés** por un hablante nativo (`src/lib/copy.ts`).
