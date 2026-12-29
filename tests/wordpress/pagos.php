<?php
// Pruebas del cobro con tarjeta (las lanza tests/pagos.test.mjs con npm test).
// Uso: php tests/wordpress/pagos.php <tienda.json>
require __DIR__ . '/simulador.php';
$raiz = dirname( __DIR__, 2 );
define( 'MEW_DIR', sys_get_temp_dir() . '/mew-prueba-' . getmypid() );
mkdir( MEW_DIR . '/pages', 0777, true );
copy( $argv[1], MEW_DIR . '/pages/tienda.json' );
function mew_purge_cache() {}
require $raiz . '/wordpress/getnet.php';
require $raiz . '/wordpress/pagos.php';
do_action( 'admin_init' );

$n = 0;
function ok( $cond, $que ) {
	global $n;
	$n++;
	if ( ! $cond ) {
		fwrite( STDERR, "FALLA: $que\n" );
		exit( 1 );
	}
}
$CLAVE_T = base64_encode( str_repeat( 'prueba--', 3 ) );
$CLAVE_L = base64_encode( str_repeat( 'secreta-', 3 ) );

/* Firma: vectores calculados aparte con Node (llegan por el entorno). */
foreach ( json_decode( getenv( 'MEW_VECTORES' ), true ) as $v ) {
	ok( mew_getnet_firma( $v['clave'], $v['pedido'], $v['parametros'] ) === $v['firma'], 'firma de ' . $v['pedido'] );
	ok( mew_getnet_firma_valida( $v['clave'], $v['pedido'], $v['parametros'], strtr( $v['firma'], '+/', '-_' ), 'HMAC_SHA256_V1' ), 'firma con alfabeto de URL' );
	ok( ! mew_getnet_firma_valida( $v['clave'], $v['pedido'], $v['parametros'] . 'A', $v['firma'], 'HMAC_SHA256_V1' ), 'parámetros cambiados' );
	ok( ! mew_getnet_firma_valida( $v['clave'], $v['pedido'], $v['parametros'], $v['firma'], 'OTRA' ), 'versión desconocida' );
	ok( ! mew_getnet_firma_valida( '', $v['pedido'], $v['parametros'], $v['firma'], 'HMAC_SHA256_V1' ), 'sin clave no vale ninguna firma' );
}
foreach ( array( '0000' => true, '0099' => true, '0' => true, '0100' => false, '0190' => false, '0900' => false, '9915' => false, '' => false, 'abc' => false, '-1' => false ) as $r => $si ) {
	ok( mew_getnet_autorizada( (string) $r ) === $si, "respuesta «{$r}»" );
}

/* Ajustes. */
function ajustes( $cambios = array() ) {
	Sim::$avisos = array();
	update_option( 'mew_pago', $cambios + array( 'modo' => 'live', 'fuc' => '999008881', 'terminal' => '1', 'correo' => 'pedidos@ejemplo.test', 'zonas' => array( array( 'paises' => 'es', 'coste' => '8,50', 'gratis' => '100' ), array( 'paises' => 'PT, FR', 'coste' => '15', 'gratis' => '' ) ) ) );
}
ok( '' === mew_pago_activo(), 'apagado por defecto' );
ajustes();
ok( '' === mew_pago_activo(), 'sin clave no se activa' );
update_option( 'mew_pago_claves', array( 'test' => $CLAVE_T, 'live' => 'corta' ) );
ok( 1 === count( Sim::$avisos ) && '' === mew_pago_clave( 'live' ), 'clave mal copiada: no se guarda' );
update_option( 'mew_pago_claves', array( 'live' => $CLAVE_L ) );
ok( $CLAVE_T === mew_pago_clave( 'test' ) && $CLAVE_L === mew_pago_clave( 'live' ), 'el campo vacío conserva la clave' );
ok( 'live' === mew_pago_activo(), 'activo con todo relleno' );
ok( mew_pago_envios() === array( 'ES' => array( 850, 10000 ), 'PT' => array( 1500, null ), 'FR' => array( 1500, null ) ), 'zonas de envío' );
ajustes( array( 'zonas' => array( array( 'paises' => 'ES', 'coste' => '' ), array( 'paises' => 'ZZ', 'coste' => '5' ) ) ) );
ok( 2 === count( Sim::$avisos ) && '' === mew_pago_activo(), 'zona sin coste o país inventado: se avisa y no se cobra' );
ajustes( array( 'modo' => 'test' ) );
ok( '' === mew_pago_activo(), 'pruebas: los visitantes no lo ven' );
Sim::$admin = true;
ok( 'test' === mew_pago_activo(), 'pruebas: el administrador sí' );
Sim::$admin = false;
$pagina     = '<script type="application/json">{"pay":null}</script>';
ok( mew_pago_en_pagina( $pagina ) === $pagina && '' === mew_pago_form_action(), 'página sin cambios si no está activo' );
ajustes();
$con = mew_pago_en_pagina( $pagina );
ok( false === strpos( $con, 'null}</script>' ) && false === strpos( $con, $CLAVE_L ) && false === strpos( $con, '999008881' ), 'la página no lleva ni la clave ni el comercio' );
ok( ' https://sis.redsys.es' === mew_pago_form_action(), 'CSP: página de pago real' );

/* Pedido. */
$cliente = array( 'fullName' => "Ana O'Neill \"Prueba\"", 'company' => 'Panadería C:\\Sol', 'email' => 'ana@ejemplo.test', 'phone' => '+34 600 000 000', 'taxId' => '', 'address1' => 'Calle Mayor 1', 'address2' => '', 'postalCode' => '28001', 'city' => 'Madrid', 'region' => '', 'country' => 'ES', 'notes' => "Llamar antes\n<b>gracias</b>" );
$base    = array( 'locale' => 'es', 'acceptTerms' => true, 'items' => array( array( 'sku' => 'CPKO-500ML', 'qty' => 2 ), array( 'sku' => 'CPKO-1L', 'qty' => 1 ) ), 'total' => 3250, 'customer' => $cliente );
function pagar( $d, $cab = array(), $limite = false ) {
	if ( ! $limite ) {
		Sim::$d['temporales'] = array(); // El límite de intentos se prueba aparte.
	}
	return mew_pago_pagar( new WP_REST_Request( $d, array(), $cab ) );
}
function con( $d, $campo, $valor ) { $d['customer'][ $campo ] = $valor; return $d; }

$r = pagar( $base );
ok( 200 === $r->status && 'https://sis.redsys.es/sis/realizarPago' === $r->data['url'], 'pedido aceptado' );
ok( 'no-store' === $r->headers['Cache-Control'], 'la respuesta no se guarda en caché' );
$ref = $r->data['ref'];
$p   = json_decode( base64_decode( $r->data['campos']['Ds_MerchantParameters'] ), true );
ok( '3250' === $p['DS_MERCHANT_AMOUNT'] && '978' === $p['DS_MERCHANT_CURRENCY'] && $ref === $p['DS_MERCHANT_ORDER'], 'importe en céntimos, euros y número de pedido' );
ok( 1 === preg_match( '/^\d{4}[0-9A-Z]{8}$/', $ref ), 'número de pedido de 12 caracteres' );
ok( mew_getnet_firma( $CLAVE_L, $ref, $r->data['campos']['Ds_MerchantParameters'] ) === $r->data['campos']['Ds_Signature'], 'formulario firmado' );
foreach ( array( 'DS_MERCHANT_MERCHANTURL', 'DS_MERCHANT_URLOK', 'DS_MERCHANT_URLKO' ) as $k ) {
	ok( 0 === strpos( $p[ $k ], 'https://moranoeurope.com/' ) && strlen( $p[ $k ] ) <= 250, $k );
}
parse_str( parse_url( $p['DS_MERCHANT_URLOK'], PHP_URL_QUERY ), $q );
$id = mew_pago_buscar( $ref );
$d  = get_post_meta( $id, '_mew_datos', true );
ok( "Ana O'Neill \"Prueba\"" === $d['cliente']['fullName'] && 'Panadería C:\\Sol' === $d['cliente']['company'] && "Llamar antes\ngracias" === $d['cliente']['notes'], 'comillas y barras se guardan bien' );
ok( $q['t'] !== get_post_meta( $id, '_mew_token', true ), 'el código del enlace se guarda cifrado' );

foreach ( array(
	'otro total'             => array( array( 'total' => 1 ) + $base, 409, 'importe' ),
	'producto desconocido'   => array( array( 'items' => array( array( 'sku' => 'X', 'qty' => 1 ) ) ) + $base, 409, 'carrito' ),
	'producto sin precio'    => array( array( 'items' => array( array( 'sku' => 'PKE-1KG', 'qty' => 1 ) ) ) + $base, 409, 'carrito' ),
	'cantidad negativa'      => array( array( 'items' => array( array( 'sku' => 'CPKO-1L', 'qty' => -1 ) ) ) + $base, 409, 'carrito' ),
	'cantidad con decimales' => array( array( 'items' => array( array( 'sku' => 'CPKO-1L', 'qty' => 0.5 ) ) ) + $base, 409, 'carrito' ),
	'producto repetido'      => array( array( 'items' => array( array( 'sku' => 'CPKO-1L', 'qty' => 1 ), array( 'sku' => 'CPKO-1L', 'qty' => 1 ) ) ) + $base, 409, 'carrito' ),
	'carrito vacío'          => array( array( 'items' => array() ) + $base, 409, 'carrito' ),
	'sin aceptar'            => array( array( 'acceptTerms' => false ) + $base, 422, 'campos' ),
	'correo malo'            => array( con( $base, 'email', 'ana@' ), 422, 'campos' ),
	'correo con salto'       => array( con( $base, 'email', "a@b.test\nBcc: x@y.test" ), 422, 'campos' ),
	'país sin envío'         => array( con( $base, 'country', 'US' ), 422, 'campos' ),
	'código postal malo'     => array( con( $base, 'postalCode', '99999' ), 422, 'campos' ),
	'Canarias'               => array( con( $base, 'postalCode', '35001' ), 422, 'islas' ),
	'cuerpo que no es JSON'  => array( null, 400, 'datos' ),
) as $caso => $x ) {
	$r2 = pagar( $x[0] );
	ok( $x[1] === $r2->status && $x[2] === $r2->data['code'], $caso . ' → ' . $r2->status . ' ' . ( $r2->data['code'] ?? '' ) );
}
ok( 403 === pagar( $base, array( 'origin' => 'https://otra.test' ) )->status, 'otra web no puede crear pedidos' );
ok( 200 === pagar( array( 'items' => array( array( 'sku' => 'CPKO-20L', 'qty' => 1 ) ), 'total' => 13000 ) + $base )->status, 'envío gratis desde 100 €' );
ok( 200 === pagar( con( array( 'total' => 3900 ) + $base, 'country', 'PT' ) )->status, 'envío a Portugal' );
ok( 1 === count( Sim::$d['correos'] ) + 1, 'crear un pedido no manda correos' );

/* Notificaciones. */
function aviso( $op, $cambios, $clave ) {
	$json = json_encode( $cambios + array( 'Ds_Date' => '29%2F12%2F2026', 'Ds_Amount' => '3250', 'Ds_Currency' => '978', 'Ds_Order' => $op, 'Ds_MerchantCode' => '999008881', 'Ds_Terminal' => '001', 'Ds_Response' => '0000', 'Ds_TransactionType' => '0', 'Ds_AuthorisationCode' => '123456' ) );
	$par  = strtr( base64_encode( $json ), '+/', '-_' );
	$f    = strtr( mew_getnet_firma( $clave, $op, $par ), '+/', '-_' );
	return mew_pago_notificacion( new WP_REST_Request( null, array( 'Ds_SignatureVersion' => 'HMAC_SHA256_V1', 'Ds_MerchantParameters' => $par, 'Ds_Signature' => $f ) ) )->status;
}
function estado( $id ) { return get_post_meta( $id, '_mew_estado', true ); }
ok( 400 === aviso( $ref, array(), $CLAVE_T ) && 'pendiente' === estado( $id ), 'firma con otra clave: no se acepta' );
ok( 404 === aviso( '2612XXXXXXXX', array(), $CLAVE_L ), 'pedido desconocido' );
ok( 200 === aviso( $ref, array( 'Ds_Response' => '0190' ), $CLAVE_L ) && 'rechazado' === estado( $id ), 'tarjeta denegada' );

$r3 = pagar( array( 'ref' => $ref, 't' => $q['t'] ) );
$p3 = json_decode( base64_decode( $r3->data['campos']['Ds_MerchantParameters'] ), true );
ok( 200 === $r3->status && $p3['DS_MERCHANT_ORDER'] !== $ref && '3250' === $p3['DS_MERCHANT_AMOUNT'], 'reintento con otro número de operación' );
ok( 404 === pagar( array( 'ref' => $ref, 't' => 'otro' ) )->status, 'reintento sin el código del enlace' );

ok( 200 === aviso( $p3['DS_MERCHANT_ORDER'], array(), $CLAVE_L ) && 'pagado' === estado( $id ), 'pagado en el segundo intento' );
ok( 2 === count( Sim::$d['correos'] ), 'dos correos: tienda y comprador' );
ok( array( 'pedidos@ejemplo.test' ) === Sim::$d['correos'][0]['para'] && array( 'ana@ejemplo.test' ) === Sim::$d['correos'][1]['para'], 'destinatarios' );
ok( false !== strpos( Sim::$d['correos'][0]['texto'], '32,50 €' ) && false !== strpos( Sim::$d['correos'][0]['texto'], 'Calle Mayor 1' ), 'el correo lleva total y dirección' );
aviso( $p3['DS_MERCHANT_ORDER'], array(), $CLAVE_L );
ok( 2 === count( Sim::$d['correos'] ), 'aviso repetido: no manda nada' );
aviso( $ref, array( 'Ds_Response' => '0190' ), $CLAVE_L );
ok( 'pagado' === estado( $id ), 'un rechazo tardío no quita el pagado' );
aviso( $ref, array(), $CLAVE_L );
ok( 3 === count( Sim::$d['correos'] ) && 0 === strpos( Sim::$d['correos'][2]['asunto'], 'Posible cobro doble' ), 'segundo cobro: avisa a la tienda' );
ok( 409 === pagar( array( 'ref' => $ref, 't' => $q['t'] ) )->status, 'un pedido pagado no se vuelve a pagar' );
aviso( $ref, array( 'Ds_TransactionType' => '3', 'Ds_Response' => '0900' ), $CLAVE_L );
ok( 'devuelto' === estado( $id ), 'devolución completa' );

$r4 = pagar( $base );
aviso( $r4->data['ref'], array( 'Ds_Amount' => '100' ), $CLAVE_L );
$id4 = mew_pago_buscar( $r4->data['ref'] );
ok( 'revisar' === estado( $id4 ) && 4 === count( Sim::$d['correos'] ), 'importe distinto: a revisar, sin confirmar al comprador' );

/* Estado para el comprador. */
$e = mew_pago_estado( new WP_REST_Request( array( 'ref' => $ref, 't' => $q['t'] ) ) );
ok( 200 === $e->status && 3250 === $e->data['total'] && false === strpos( json_encode( $e->data ), 'Mayor' ) && false === strpos( json_encode( $e->data ), 'ejemplo.test' ), 'estado sin datos personales' );
ok( 404 === mew_pago_estado( new WP_REST_Request( array( 'ref' => $ref, 't' => '' ) ) )->status, 'estado sin código: no' );

/* Un pedido de pruebas no lo confirma la clave real, y sigue marcado como prueba. */
ajustes( array( 'modo' => 'test' ) );
Sim::$admin = true;
$r5         = pagar( $base );
ok( 'https://sis-t.redsys.es:25443/sis/realizarPago' === $r5->data['url'], 'pruebas: página de pruebas' );
ok( 400 === aviso( $r5->data['ref'], array(), $CLAVE_L ) && 200 === aviso( $r5->data['ref'], array(), $CLAVE_T ), 'pruebas: clave de pruebas' );
ok( 0 === strpos( Sim::$d['correos'][4]['asunto'], '[PRUEBA]' ), 'correo marcado como prueba' );
Sim::$admin = false;
ok( 503 === pagar( $base )->status, 'pruebas: un visitante no puede pagar' );

/* Correo que falla, límite de intentos y limpieza. */
ajustes();
Sim::$falla_correo = true;
$r6                = pagar( $base );
aviso( $r6->data['ref'], array(), $CLAVE_L );
$id6 = mew_pago_buscar( $r6->data['ref'] );
ok( 'pagado' === estado( $id6 ) && 2 === count( preg_grep( '/No se pudo enviar/', get_post_meta( $id6, '_mew_registro' ) ) ), 'si falla el correo, el pedido queda pagado y se anota' );
$viejo = pagar( $base )->data['ref'];
foreach ( array_keys( Sim::$d['posts'] ) as $x ) {
	Sim::$d['posts'][ $x ]['fecha'] = time() - 40 * 86400;
}
$nuevo = pagar( $base )->data['ref'];
mew_pago_limpiar();
ok( ! mew_pago_buscar( $viejo ) && mew_pago_buscar( $nuevo ) && mew_pago_buscar( $ref ) && mew_pago_buscar( $r6->data['ref'] ), 'limpieza: solo borra los sin pagar de más de 30 días' );
for ( $i = 0, $ultimo = 200; $i < 40 && 429 !== $ultimo; $i++ ) {
	$ultimo = pagar( $base, array(), true )->status;
}
ok( 429 === $ultimo, 'límite de intentos por visitante' );

/* Mismo redondeo que la web. */
foreach ( json_decode( getenv( 'MEW_TOTALES' ), true ) as $t ) {
	ok( mew_pago_totales( $t[0], $t[1], $t[2], $t[3] ) === array( $t[4], $t[5] ), 'total ' . json_encode( $t ) );
}
unlink( MEW_DIR . '/pages/tienda.json' );
rmdir( MEW_DIR . '/pages' );
rmdir( MEW_DIR );
echo "$n comprobaciones\n";
