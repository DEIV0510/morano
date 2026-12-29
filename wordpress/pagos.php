<?php
/**
 * Cobro con tarjeta en la web (Getnet Europe) y pedidos.
 *
 * El comprador rellena sus datos en /es/finalizar-compra/, el servidor calcula
 * el importe con los precios publicados (pages/tienda.json), guarda el pedido y
 * lo manda a la página segura de Getnet. La tarjeta nunca pasa por esta web.
 * El pedido solo pasa a «pagado» con la notificación firmada que Getnet envía
 * al servidor, nunca por la vuelta del navegador.
 *
 * Se configura en Ajustes → Web Morano Europe → Pago con tarjeta:
 * - Apagado: la web solo ofrece el pedido por WhatsApp.
 * - Pruebas: el botón de pagar solo lo ven los administradores conectados.
 * - Real: lo ve todo el mundo.
 */

defined( 'ABSPATH' ) || exit;

define( 'MEW_PAGO', 'mew_pago' );
define( 'MEW_PAGO_CLAVES', 'mew_pago_claves' );
define( 'MEW_PEDIDO', 'mew_pedido' );
define( 'MEW_PAGO_ZONAS', 6 );
define( 'MEW_PAGO_DIAS_SIN_PAGAR', 30 );

add_action( 'init', 'mew_pago_registrar_pedidos' );
add_action( 'rest_api_init', 'mew_pago_rutas' );
add_action( 'admin_init', 'mew_pago_admin_init' );
add_action( 'add_option_' . MEW_PAGO, 'mew_purge_cache' );
add_action( 'update_option_' . MEW_PAGO, 'mew_purge_cache' );
add_action( 'add_option_' . MEW_PAGO_CLAVES, 'mew_purge_cache' );
add_action( 'update_option_' . MEW_PAGO_CLAVES, 'mew_purge_cache' );
add_action( 'mew_pago_limpieza', 'mew_pago_limpiar' );

/* ── Configuración ── */

function mew_pago_ajustes() {
	$a = get_option( MEW_PAGO, array() );
	return array_merge(
		array(
			'modo'     => 'off',
			'fuc'      => '',
			'terminal' => '1',
			'correo'   => '',
			'zonas'    => array(),
			'islas'    => false,
		),
		is_array( $a ) ? $a : array()
	);
}

function mew_pago_clave( $entorno ) {
	$claves = get_option( MEW_PAGO_CLAVES, array() );
	return is_array( $claves ) && isset( $claves[ $entorno ] ) ? (string) $claves[ $entorno ] : '';
}

/** Precios, IVA, países y rutas que genera la compilación de la web. */
function mew_pago_tienda() {
	static $tienda = null;
	if ( null === $tienda ) {
		$json   = is_file( MEW_DIR . '/pages/tienda.json' ) ? file_get_contents( MEW_DIR . '/pages/tienda.json' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$tienda = json_decode( (string) $json, true );
		$tienda = is_array( $tienda ) ? $tienda : array();
	}
	return $tienda;
}

/** Países con envío: código => [ coste, gratis desde ] en céntimos. Manda la primera zona que lo incluya. */
function mew_pago_envios() {
	$ajustes = mew_pago_ajustes();
	$envios  = array();
	foreach ( (array) $ajustes['zonas'] as $z ) {
		foreach ( (array) $z['paises'] as $pais ) {
			if ( ! isset( $envios[ $pais ] ) ) {
				$envios[ $pais ] = array( (int) $z['coste'], null === $z['gratis'] ? null : (int) $z['gratis'] );
			}
		}
	}
	return $envios;
}

/** Lo que falta por rellenar para poder cobrar en un entorno. */
function mew_pago_faltan( $entorno ) {
	$a      = mew_pago_ajustes();
	$tienda = mew_pago_tienda();
	$faltan = array();
	if ( ! preg_match( '/^\d{7,9}$/', $a['fuc'] ) ) {
		$faltan[] = 'número de comercio (FUC)';
	}
	if ( ! preg_match( '/^\d{1,3}$/', $a['terminal'] ) ) {
		$faltan[] = 'terminal';
	}
	if ( ! mew_getnet_clave_valida( mew_pago_clave( $entorno ) ) ) {
		$faltan[] = 'live' === $entorno ? 'clave secreta real' : 'clave secreta de pruebas';
	}
	if ( '' === $a['correo'] ) {
		$faltan[] = 'correo que recibe los pedidos';
	}
	if ( ! mew_pago_envios() ) {
		$faltan[] = 'al menos una zona de envío con su coste';
	}
	if ( empty( $tienda['items'] ) ) {
		$faltan[] = 'productos con precio';
	}
	return $faltan;
}

/** ¿Este visitante puede pagar con tarjeta ahora mismo? Devuelve el entorno o ''. */
function mew_pago_activo() {
	$modo = mew_pago_ajustes()['modo'];
	if ( 'live' !== $modo && 'test' !== $modo ) {
		return '';
	}
	if ( mew_pago_faltan( $modo ) ) {
		return '';
	}
	if ( 'test' === $modo && ! current_user_can( 'manage_options' ) ) {
		return '';
	}
	return $modo;
}

/** Pone en la página los datos que necesita el carrito para ofrecer el pago. */
function mew_pago_en_pagina( $html ) {
	$modo = mew_pago_activo();
	if ( '' === $modo ) {
		return $html;
	}
	$config = array(
		'test'   => 'test' === $modo,
		'pagar'  => wp_make_link_relative( rest_url( 'mew/v1/pagar' ) ),
		'estado' => wp_make_link_relative( rest_url( 'mew/v1/estado' ) ),
		'envios' => mew_pago_envios(),
		'islas'  => (bool) mew_pago_ajustes()['islas'],
	);
	if ( is_user_logged_in() ) {
		$config['nonce'] = wp_create_nonce( 'wp_rest' );
	}
	$json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
	return str_replace( '"pay":null', '"pay":' . $json, $html );
}

/** Origen de la página de pago para la directiva form-action de la CSP. */
function mew_pago_form_action() {
	$modo = mew_pago_activo();
	return '' === $modo ? '' : ' ' . mew_getnet_origen( $modo );
}

/* ── Importes ── */

/** Total de un pedido, con el mismo redondeo que la web (src/lib/pricing.ts). */
function mew_pago_totales( $subtotal, $envio, $iva_bp, $incluido ) {
	$base = $subtotal + $envio;
	if ( $incluido ) {
		return array( (int) round( ( $base * $iva_bp ) / ( 10000 + $iva_bp ) ), $base );
	}
	$iva = (int) round( ( $base * $iva_bp ) / 10000 );
	return array( $iva, $base + $iva );
}

function mew_pago_dinero( $centimos, $idioma ) {
	return 'en' === $idioma
		? '€' . number_format( $centimos / 100, 2, '.', ',' )
		: number_format( $centimos / 100, 2, ',', '.' ) . ' €';
}

/* ── Servicio web ── */

function mew_pago_rutas() {
	foreach ( array(
		'/pagar'  => 'mew_pago_pagar',
		'/estado' => 'mew_pago_estado',
		'/getnet' => 'mew_pago_notificacion',
	) as $ruta => $funcion ) {
		register_rest_route(
			'mew/v1',
			$ruta,
			array(
				'methods'             => 'POST',
				'callback'            => $funcion,
				'permission_callback' => '__return_true', // Público: cada función comprueba lo suyo.
			)
		);
	}
}

function mew_pago_respuesta( $datos, $estado = 200 ) {
	$res = new WP_REST_Response( $datos, $estado );
	$res->header( 'Cache-Control', 'no-store' );
	$res->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
	return $res;
}

function mew_pago_error( $codigo, $estado, $campos = array() ) {
	return mew_pago_respuesta( array( 'ok' => false, 'code' => $codigo, 'campos' => $campos ), $estado );
}

/** Solo se aceptan peticiones hechas desde la propia web. */
function mew_pago_mismo_origen( $req ) {
	$origen = (string) $req->get_header( 'origin' );
	if ( '' === $origen ) {
		return true;
	}
	$sin_www = static function ( $url ) {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	};
	return $sin_www( $origen ) === $sin_www( home_url( '/' ) );
}

/** Cuenta una petición en una ventana de una hora. false si pasa del límite. */
function mew_pago_limite( $clave, $maximo ) {
	$n = (int) get_transient( $clave );
	if ( $n >= $maximo ) {
		return false;
	}
	set_transient( $clave, $n + 1, HOUR_IN_SECONDS );
	return true;
}

function mew_pago_visitante() {
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	$fwd = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? trim( explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'] )[0] ) : '';
	return md5( $ip . '|' . $fwd );
}

/** Texto de una línea, sin etiquetas ni caracteres de control. */
function mew_pago_linea( $valor, $maximo ) {
	$valor = is_scalar( $valor ) ? sanitize_text_field( (string) $valor ) : '';
	$valor = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $valor );
	return trim( mb_substr( $valor, 0, $maximo ) );
}

/** Comprueba los datos del comprador. Devuelve [ datos, campos con error ]. */
function mew_pago_cliente( $c ) {
	$c = is_array( $c ) ? $c : array();
	// campo => [ mínimo, máximo ] (los mismos límites que src/lib/limits.ts).
	$campos = array(
		'fullName'   => array( 2, 120 ),
		'company'    => array( 0, 160 ),
		'email'      => array( 5, 254 ),
		'phone'      => array( 6, 32 ),
		'taxId'      => array( 0, 32 ),
		'address1'   => array( 3, 160 ),
		'address2'   => array( 0, 160 ),
		'postalCode' => array( 2, 16 ),
		'city'       => array( 2, 80 ),
		'region'     => array( 0, 80 ),
		'country'    => array( 2, 2 ),
	);
	$datos  = array();
	$mal    = array();
	foreach ( $campos as $campo => $limite ) {
		$datos[ $campo ] = mew_pago_linea( isset( $c[ $campo ] ) ? $c[ $campo ] : '', $limite[1] );
		if ( mb_strlen( $datos[ $campo ] ) < $limite[0] ) {
			$mal[] = $campo;
		}
	}
	$notas          = isset( $c['notes'] ) && is_scalar( $c['notes'] ) ? sanitize_textarea_field( (string) $c['notes'] ) : '';
	$datos['notes'] = trim( mb_substr( $notas, 0, 1000 ) );
	if ( ! is_email( $datos['email'] ) ) {
		$mal[] = 'email';
	}
	if ( ! preg_match( '/^[+0-9 ()\-.]{6,32}$/', $datos['phone'] ) ) {
		$mal[] = 'phone';
	}
	if ( 'ES' === $datos['country'] && ! preg_match( '/^(0[1-9]|[1-4]\d|5[0-2])\d{3}$/', $datos['postalCode'] ) ) {
		$mal[] = 'postalCode';
	}
	return array( $datos, array_values( array_unique( $mal ) ) );
}

/** Canarias, Ceuta y Melilla: sin IVA peninsular y con aduana. */
function mew_pago_es_isla( $pais, $cp ) {
	return 'ES' === $pais && 1 === preg_match( '/^(35|38|51|52)/', $cp );
}

/** Líneas del pedido con el precio publicado. null si algo no cuadra. */
function mew_pago_lineas( $items ) {
	$tienda = mew_pago_tienda();
	if ( ! is_array( $items ) || ! $items || count( $items ) > 20 ) {
		return null;
	}
	$lineas = array();
	foreach ( $items as $i ) {
		$sku = is_array( $i ) && isset( $i['sku'] ) && is_string( $i['sku'] ) ? $i['sku'] : '';
		$qty = is_array( $i ) && isset( $i['qty'] ) && is_int( $i['qty'] ) ? $i['qty'] : 0;
		if ( ! isset( $tienda['items'][ $sku ] ) || isset( $lineas[ $sku ] ) || $qty < 1 || $qty > 999 ) {
			return null;
		}
		$p              = $tienda['items'][ $sku ];
		$lineas[ $sku ] = array(
			'sku'      => $sku,
			'es'       => $p['es'],
			'en'       => $p['en'],
			'etiqueta' => $p['etiqueta'],
			'qty'      => $qty,
			'unidad'   => (int) $p['cent'],
			'importe'  => (int) $p['cent'] * $qty,
		);
	}
	return array_values( $lineas );
}

/** POST /pagar: crea el pedido (o reintenta uno sin pagar) y devuelve el formulario firmado. */
function mew_pago_pagar( WP_REST_Request $req ) {
	if ( ! mew_pago_mismo_origen( $req ) ) {
		return mew_pago_error( 'origen', 403 );
	}
	$modo = mew_pago_activo();
	if ( '' === $modo ) {
		return mew_pago_error( 'apagado', 503 );
	}
	if ( ! mew_pago_limite( 'mew_pago_todos', 300 ) || ! mew_pago_limite( 'mew_pago_' . mew_pago_visitante(), 20 ) ) {
		return mew_pago_error( 'limite', 429 );
	}
	$d = $req->get_json_params();
	if ( ! is_array( $d ) ) {
		return mew_pago_error( 'datos', 400 );
	}

	// Reintento de un pedido que se quedó sin pagar.
	if ( isset( $d['ref'] ) ) {
		$id = mew_pago_pedido_del_cliente( $d );
		if ( ! $id ) {
			return mew_pago_error( 'pedido', 404 );
		}
		if ( ! in_array( get_post_meta( $id, '_mew_estado', true ), array( 'pendiente', 'rechazado' ), true ) || get_post_meta( $id, '_mew_entorno', true ) !== $modo ) {
			return mew_pago_error( 'pedido', 409 );
		}
		return mew_pago_a_getnet( $id, (string) $d['t'], true );
	}

	if ( empty( $d['acceptTerms'] ) ) {
		return mew_pago_error( 'campos', 422, array( 'acceptTerms' ) );
	}
	$lineas = mew_pago_lineas( isset( $d['items'] ) ? $d['items'] : null );
	if ( ! $lineas ) {
		return mew_pago_error( 'carrito', 409 );
	}
	list( $cliente, $mal ) = mew_pago_cliente( isset( $d['customer'] ) ? $d['customer'] : null );
	$envios                = mew_pago_envios();
	if ( ! isset( $envios[ $cliente['country'] ] ) ) {
		$mal[] = 'country';
	}
	if ( $mal ) {
		return mew_pago_error( 'campos', 422, array_values( array_unique( $mal ) ) );
	}
	if ( mew_pago_es_isla( $cliente['country'], $cliente['postalCode'] ) && ! mew_pago_ajustes()['islas'] ) {
		return mew_pago_error( 'islas', 422, array( 'postalCode' ) );
	}

	$tienda   = mew_pago_tienda();
	$subtotal = array_sum( array_column( $lineas, 'importe' ) );
	$zona     = $envios[ $cliente['country'] ];
	$envio    = null !== $zona[1] && $subtotal >= $zona[1] ? 0 : $zona[0];

	list( $iva, $total ) = mew_pago_totales( $subtotal, $envio, (int) $tienda['ivaBp'], ! empty( $tienda['ivaIncluido'] ) );
	// El comprador ve el importe antes de pulsar: si no es el mismo, no se cobra.
	if ( ! isset( $d['total'] ) || (int) $d['total'] !== $total || $total < 1 ) {
		return mew_pago_error( 'importe', 409 );
	}

	$token = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
	$id    = mew_pago_crear_pedido(
		array(
			'idioma'      => isset( $d['locale'] ) && 'en' === $d['locale'] ? 'en' : 'es',
			'cliente'     => $cliente,
			'lineas'      => $lineas,
			'subtotal'    => $subtotal,
			'envio'       => $envio,
			'ivaBp'       => (int) $tienda['ivaBp'],
			'ivaIncluido' => ! empty( $tienda['ivaIncluido'] ),
			'iva'         => $iva,
			'total'       => $total,
		),
		$modo,
		$token
	);
	if ( ! $id ) {
		return mew_pago_error( 'servidor', 500 );
	}
	return mew_pago_a_getnet( $id, $token, false );
}

/** Referencia de 12 caracteres: AAMM + 8 al azar (Getnet pide que empiece por 4 cifras). */
function mew_pago_referencia() {
	$letras = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	do {
		$ref = gmdate( 'ym' );
		for ( $i = 0; $i < 8; $i++ ) {
			$ref .= $letras[ random_int( 0, 31 ) ];
		}
	} while ( mew_pago_buscar( $ref ) );
	return $ref;
}

/** Pedido que tiene ese número de operación de Getnet (0 si no hay). */
function mew_pago_buscar( $operacion ) {
	if ( ! preg_match( '/^\d{4}[0-9A-Z]{8}$/', (string) $operacion ) ) {
		return 0;
	}
	$ids = get_posts(
		array(
			'post_type'      => MEW_PEDIDO,
			'post_status'    => 'private',
			'meta_key'       => '_mew_operacion', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $operacion, // phpcs:ignore WordPress.DB.SlowDBQuery
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/** Pedido al que da acceso el enlace del comprador (referencia + código secreto). */
function mew_pago_pedido_del_cliente( $d ) {
	$ref   = isset( $d['ref'] ) && is_string( $d['ref'] ) ? $d['ref'] : '';
	$token = isset( $d['t'] ) && is_string( $d['t'] ) ? $d['t'] : '';
	$id    = mew_pago_buscar( $ref );
	if ( ! $id || '' === $token || ! hash_equals( (string) get_post_meta( $id, '_mew_token', true ), hash( 'sha256', $token ) ) ) {
		return 0;
	}
	return $id;
}

function mew_pago_crear_pedido( array $datos, $entorno, $token ) {
	$ref = mew_pago_referencia();
	$id  = wp_insert_post(
		array(
			'post_type'   => MEW_PEDIDO,
			'post_status' => 'private',
			'post_title'  => $ref,
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	$datos['ref'] = $ref;
	update_post_meta( $id, '_mew_datos', wp_slash( $datos ) );
	update_post_meta( $id, '_mew_estado', 'pendiente' );
	update_post_meta( $id, '_mew_entorno', $entorno );
	update_post_meta( $id, '_mew_token', hash( 'sha256', $token ) );
	add_post_meta( $id, '_mew_operacion', $ref );
	mew_pago_anotar( $id, 'Pedido creado; el comprador va a la página de pago.' );
	// Si la base de datos no guardó algo, no se manda a nadie a pagar.
	return mew_pago_buscar( $ref ) === (int) $id && get_post_meta( $id, '_mew_datos', true ) ? (int) $id : 0;
}

function mew_pago_anotar( $id, $texto ) {
	add_post_meta( $id, '_mew_registro', wp_slash( wp_date( 'd/m/Y H:i:s' ) . ' · ' . $texto ) );
}

/** Formulario firmado para ir a Getnet. Cada intento necesita un número de operación nuevo. */
function mew_pago_a_getnet( $id, $token, $reintento ) {
	$datos     = get_post_meta( $id, '_mew_datos', true );
	$entorno   = get_post_meta( $id, '_mew_entorno', true );
	$ajustes   = mew_pago_ajustes();
	$tienda    = mew_pago_tienda();
	$operacion = $datos['ref'];
	if ( $reintento ) {
		$operacion = mew_pago_referencia();
		add_post_meta( $id, '_mew_operacion', $operacion );
		mew_pago_anotar( $id, 'Nuevo intento de pago (operación ' . $operacion . ').' );
	}
	$vuelta = home_url( $tienda['pedido'][ $datos['idioma'] ] ) . '?ref=' . $datos['ref'] . '&t=' . $token;
	$campos = mew_getnet_formulario(
		mew_pago_clave( $entorno ),
		array(
			'DS_MERCHANT_AMOUNT'             => (string) $datos['total'],
			'DS_MERCHANT_CURRENCY'           => '978',
			'DS_MERCHANT_MERCHANTCODE'       => $ajustes['fuc'],
			'DS_MERCHANT_TERMINAL'           => $ajustes['terminal'],
			'DS_MERCHANT_TRANSACTIONTYPE'    => '0',
			'DS_MERCHANT_ORDER'              => $operacion,
			'DS_MERCHANT_MERCHANTURL'        => rest_url( 'mew/v1/getnet' ),
			'DS_MERCHANT_URLOK'              => $vuelta . '&r=ok',
			'DS_MERCHANT_URLKO'              => $vuelta . '&r=ko',
			'DS_MERCHANT_MERCHANTNAME'       => 'Morano Europe',
			'DS_MERCHANT_PRODUCTDESCRIPTION' => ( 'en' === $datos['idioma'] ? 'Order ' : 'Pedido ' ) . $datos['ref'],
			'DS_MERCHANT_CONSUMERLANGUAGE'   => 'en' === $datos['idioma'] ? '002' : '001',
		)
	);
	return mew_pago_respuesta(
		array(
			'ok'     => true,
			'ref'    => $datos['ref'],
			'url'    => mew_getnet_url( $entorno ),
			'campos' => $campos,
		)
	);
}

/** POST /estado: cómo va el pedido, para la página de vuelta. Sin datos personales. */
function mew_pago_estado( WP_REST_Request $req ) {
	if ( ! mew_pago_mismo_origen( $req ) ) {
		return mew_pago_error( 'origen', 403 );
	}
	if ( ! mew_pago_limite( 'mew_estado_' . mew_pago_visitante(), 300 ) ) {
		return mew_pago_error( 'limite', 429 );
	}
	$d  = $req->get_json_params();
	$id = mew_pago_pedido_del_cliente( is_array( $d ) ? $d : array() );
	if ( ! $id ) {
		return mew_pago_error( 'pedido', 404 );
	}
	$datos  = get_post_meta( $id, '_mew_datos', true );
	$idioma = $datos['idioma'];
	$lineas = array();
	foreach ( $datos['lineas'] as $l ) {
		$lineas[] = array(
			'nombre'   => $l[ $idioma ],
			'etiqueta' => $l['etiqueta'],
			'qty'      => $l['qty'],
			'importe'  => $l['importe'],
		);
	}
	return mew_pago_respuesta(
		array(
			'ok'          => true,
			'ref'         => $datos['ref'],
			'estado'      => get_post_meta( $id, '_mew_estado', true ),
			'prueba'      => 'live' !== get_post_meta( $id, '_mew_entorno', true ),
			'lineas'      => $lineas,
			'subtotal'    => $datos['subtotal'],
			'envio'       => $datos['envio'],
			'iva'         => $datos['iva'],
			'ivaIncluido' => $datos['ivaIncluido'],
			'total'       => $datos['total'],
		)
	);
}

/** POST /getnet: notificación en línea de Getnet. Única vía para dar un pedido por pagado. */
function mew_pago_notificacion( WP_REST_Request $req ) {
	$p          = $req->get_body_params();
	$parametros = isset( $p['Ds_MerchantParameters'] ) ? (string) $p['Ds_MerchantParameters'] : '';
	$firma      = isset( $p['Ds_Signature'] ) ? (string) $p['Ds_Signature'] : '';
	$version    = isset( $p['Ds_SignatureVersion'] ) ? (string) $p['Ds_SignatureVersion'] : '';
	$n          = mew_getnet_leer( $parametros );
	$operacion  = is_array( $n ) && isset( $n['DS_ORDER'] ) ? $n['DS_ORDER'] : '';
	$id         = mew_pago_buscar( $operacion );
	if ( ! $id ) {
		return mew_pago_error( 'pedido', 404 );
	}
	$entorno = get_post_meta( $id, '_mew_entorno', true );
	if ( ! mew_getnet_firma_valida( mew_pago_clave( $entorno ), $operacion, $parametros, $firma, $version ) ) {
		return mew_pago_error( 'firma', 400 );
	}
	update_option( 'mew_pago_aviso', time(), false );

	$n       += array( 'DS_AMOUNT' => '', 'DS_CURRENCY' => '', 'DS_MERCHANTCODE' => '', 'DS_RESPONSE' => '', 'DS_TRANSACTIONTYPE' => '', 'DS_AUTHORISATIONCODE' => '' );
	$datos    = get_post_meta( $id, '_mew_datos', true );
	$estado   = get_post_meta( $id, '_mew_estado', true );
	$importe  = (int) $n['DS_AMOUNT'];
	$respuesta = $n['DS_RESPONSE'];

	// Devolución hecha desde el panel de Getnet.
	if ( '3' === $n['DS_TRANSACTIONTYPE'] ) {
		if ( '0900' === str_pad( $respuesta, 4, '0', STR_PAD_LEFT ) ) {
			mew_pago_anotar( $id, 'Getnet confirma una devolución de ' . mew_pago_dinero( $importe, 'es' ) . '.' );
			if ( $importe >= $datos['total'] ) {
				update_post_meta( $id, '_mew_estado', 'devuelto', 'pagado' );
			}
		}
		return mew_pago_respuesta( array( 'ok' => true ) );
	}

	if ( ! mew_getnet_autorizada( $respuesta ) ) {
		mew_pago_anotar( $id, 'Pago no autorizado (respuesta ' . mew_pago_linea( $respuesta, 8 ) . ', operación ' . $operacion . ').' );
		update_post_meta( $id, '_mew_estado', 'rechazado', 'pendiente' );
		return mew_pago_respuesta( array( 'ok' => true ) );
	}

	$codigo = mew_pago_linea( $n['DS_AUTHORISATIONCODE'], 12 );
	$cuadra = $importe === (int) $datos['total'] && '978' === $n['DS_CURRENCY'] && '0' === $n['DS_TRANSACTIONTYPE']
		&& ltrim( $n['DS_MERCHANTCODE'], '0' ) === ltrim( mew_pago_ajustes()['fuc'], '0' );
	if ( ! $cuadra ) {
		update_post_meta( $id, '_mew_estado', 'revisar' );
		mew_pago_anotar( $id, 'Getnet autorizó ' . mew_pago_dinero( $importe, 'es' ) . ', pero no coincide con el pedido (operación ' . $operacion . '). Revisar en Getnet.' );
		mew_pago_correo_tienda( $id, 'revisar' );
		return mew_pago_respuesta( array( 'ok' => true ) );
	}

	// La misma operación avisada dos veces no hace nada; otra operación pagada es un cobro doble.
	$pagada = (string) get_post_meta( $id, '_mew_operacion_pagada', true );
	if ( '' !== $pagada ) {
		if ( $pagada !== $operacion ) {
			mew_pago_anotar( $id, 'Segundo cobro del mismo pedido (operación ' . $operacion . '). Devolver uno en Getnet.' );
			mew_pago_correo_tienda( $id, 'doble' );
		}
		return mew_pago_respuesta( array( 'ok' => true ) );
	}
	// Cambio condicionado al estado anterior: dos avisos a la vez no mandan dos correos.
	if ( ! update_post_meta( $id, '_mew_estado', 'pagado', $estado ) ) {
		return mew_pago_respuesta( array( 'ok' => true ) );
	}
	update_post_meta( $id, '_mew_operacion_pagada', $operacion );
	mew_pago_anotar( $id, 'Pagado: ' . mew_pago_dinero( $importe, 'es' ) . ' (operación ' . $operacion . ', autorización ' . $codigo . ').' );
	mew_pago_correo_tienda( $id, 'pagado' );
	mew_pago_correo_cliente( $id );
	return mew_pago_respuesta( array( 'ok' => true ) );
}

/* ── Correos ── */

function mew_pago_pais( $codigo, $idioma ) {
	$tienda = mew_pago_tienda();
	return isset( $tienda['paises'][ $codigo ][ $idioma ] ) ? $tienda['paises'][ $codigo ][ $idioma ] : $codigo;
}

function mew_pago_resumen( array $d, $idioma ) {
	$en     = 'en' === $idioma;
	$lineas = array();
	foreach ( $d['lineas'] as $l ) {
		$lineas[] = $l['qty'] . ' × ' . $l[ $idioma ] . ' (' . $l['etiqueta'] . '): ' . mew_pago_dinero( $l['importe'], $idioma );
	}
	$tasa     = rtrim( rtrim( number_format( $d['ivaBp'] / 100, 2, $en ? '.' : ',', '' ), '0' ), '.,' );
	$lineas[] = '';
	$lineas[] = 'Subtotal: ' . mew_pago_dinero( $d['subtotal'], $idioma );
	$lineas[] = ( $en ? 'Shipping: ' : 'Envío: ' ) . ( 0 === $d['envio'] ? ( $en ? 'free' : 'gratis' ) : mew_pago_dinero( $d['envio'], $idioma ) );
	$lineas[] = ( $en ? 'VAT ' : 'IVA ' ) . $tasa . ' %' . ( $d['ivaIncluido'] ? ( $en ? ' (included)' : ' (incluido)' ) : '' ) . ': ' . mew_pago_dinero( $d['iva'], $idioma );
	$lineas[] = 'Total: ' . mew_pago_dinero( $d['total'], $idioma );
	return implode( "\n", $lineas );
}

function mew_pago_direccion( array $c, $idioma ) {
	return implode( "\n", array_filter( array( $c['fullName'], $c['company'], $c['address1'], $c['address2'], trim( $c['postalCode'] . ' ' . $c['city'] ), $c['region'], mew_pago_pais( $c['country'], $idioma ) ) ) );
}

function mew_pago_enviar( $para, $asunto, $texto, $responder = '' ) {
	$nombre = static function () {
		return 'Morano Europe';
	};
	add_filter( 'wp_mail_from_name', $nombre );
	$ok = wp_mail( $para, $asunto, $texto, '' === $responder ? array() : array( 'Reply-To: ' . $responder ) );
	remove_filter( 'wp_mail_from_name', $nombre );
	return $ok;
}

function mew_pago_correos() {
	return array_values( array_filter( array_map( 'trim', explode( ',', mew_pago_ajustes()['correo'] ) ), 'is_email' ) );
}

function mew_pago_correo_tienda( $id, $motivo ) {
	$d      = get_post_meta( $id, '_mew_datos', true );
	$c      = $d['cliente'];
	$prueba = 'live' !== get_post_meta( $id, '_mew_entorno', true ) ? '[PRUEBA] ' : '';
	$frases = array(
		'pagado'  => array( 'Pedido pagado', 'Getnet confirmó el pago con tarjeta. Preparar el envío.' ),
		'revisar' => array( 'REVISAR pedido', 'Getnet cobró un importe que no coincide con el pedido. Compruébelo en el panel de Getnet antes de enviar nada.' ),
		'doble'   => array( 'Posible cobro doble', 'Este pedido ya estaba pagado y Getnet avisa de otro cobro. Devuelva uno desde el panel de Getnet.' ),
	);
	$texto  = $frases[ $motivo ][1] . "\n\nPedido " . $d['ref'] . "\n\n" . mew_pago_resumen( $d, 'es' )
		. "\n\nENTREGA\n" . mew_pago_direccion( $c, 'es' )
		. "\n\nCONTACTO\n" . $c['email'] . "\n" . $c['phone']
		. ( '' !== $c['taxId'] ? "\nNIF / VAT: " . $c['taxId'] : '' )
		. ( '' !== $c['notes'] ? "\n\nINDICACIONES\n" . $c['notes'] : '' )
		. "\n\nIdioma del comprador: " . strtoupper( $d['idioma'] );
	if ( ! mew_pago_enviar( mew_pago_correos(), $prueba . $frases[ $motivo ][0] . ' ' . $d['ref'] . ': ' . mew_pago_dinero( $d['total'], 'es' ), $texto, $c['email'] ) ) {
		mew_pago_anotar( $id, 'No se pudo enviar el correo a la tienda.' );
	}
}

function mew_pago_correo_cliente( $id ) {
	$d      = get_post_meta( $id, '_mew_datos', true );
	$c      = $d['cliente'];
	$en     = 'en' === $d['idioma'];
	$tienda = mew_pago_tienda();
	$prueba = 'live' !== get_post_meta( $id, '_mew_entorno', true ) ? ( $en ? '[TEST] ' : '[PRUEBA] ' ) : '';
	$texto  = $en
		? 'Thank you for your order. We have received your payment and will write to you when it ships.'
		: 'Gracias por su pedido. Hemos recibido el pago y le escribiremos cuando salga.';
	$texto .= "\n\n" . ( $en ? 'Order ' : 'Pedido ' ) . $d['ref'] . "\n\n" . mew_pago_resumen( $d, $d['idioma'] )
		. "\n\n" . ( $en ? 'DELIVERY' : 'ENTREGA' ) . "\n" . mew_pago_direccion( $c, $d['idioma'] )
		. "\n\n" . ( $en ? 'Terms of sale and right of withdrawal: ' : 'Condiciones de compra y derecho de desistimiento: ' ) . home_url( $tienda['condiciones'][ $d['idioma'] ] )
		. "\n\n" . $tienda['vendedor']['nombre'] . ' · ' . $tienda['vendedor']['nif'] . "\nWhatsApp " . $tienda['vendedor']['whatsapp'];
	$correos = mew_pago_correos();
	if ( ! mew_pago_enviar( $c['email'], $prueba . ( $en ? 'Payment confirmed, order ' : 'Pago confirmado, pedido ' ) . $d['ref'], $texto, $correos ? $correos[0] : '' ) ) {
		mew_pago_anotar( $id, 'No se pudo enviar el correo al comprador.' );
	}
}

/* ── Pedidos en el panel de WordPress ── */

function mew_pago_registrar_pedidos() {
	$cap = 'manage_options';
	register_post_type(
		MEW_PEDIDO,
		array(
			'labels'              => array(
				'name'          => 'Pedidos web',
				'singular_name' => 'Pedido',
				'edit_item'     => 'Pedido',
				'search_items'  => 'Buscar por referencia',
				'not_found'     => 'Todavía no hay pedidos.',
			),
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_admin_bar'   => false,
			'show_in_rest'        => false,
			'exclude_from_search' => true,
			'menu_icon'           => 'dashicons-cart',
			'menu_position'       => 26,
			'supports'            => false,
			'map_meta_cap'        => false,
			'capabilities'        => array(
				'edit_post'              => $cap,
				'read_post'              => $cap,
				'delete_post'            => $cap,
				'edit_posts'             => $cap,
				'edit_others_posts'      => $cap,
				'edit_private_posts'     => $cap,
				'edit_published_posts'   => $cap,
				'publish_posts'          => $cap,
				'read_private_posts'     => $cap,
				'delete_posts'           => $cap,
				'delete_private_posts'   => $cap,
				'delete_published_posts' => $cap,
				'delete_others_posts'    => $cap,
				'create_posts'           => 'do_not_allow',
			),
		)
	);
	if ( ! wp_next_scheduled( 'mew_pago_limpieza' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mew_pago_limpieza' );
	}
}

/** Los pedidos que nadie pagó se borran a los 30 días (lo dice la política de privacidad). */
function mew_pago_limpiar() {
	$ids = get_posts(
		array(
			'post_type'      => MEW_PEDIDO,
			'post_status'    => 'private',
			'date_query'     => array( array( 'before' => MEW_PAGO_DIAS_SIN_PAGAR . ' days ago' ) ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'     => '_mew_estado',
					'value'   => array( 'pendiente', 'rechazado' ),
					'compare' => 'IN',
				),
			),
			'posts_per_page' => 100,
			'fields'         => 'ids',
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}

function mew_pago_estados() {
	return array(
		'pendiente' => 'Sin pagar',
		'pagado'    => 'Pagado',
		'rechazado' => 'Pago rechazado',
		'revisar'   => 'Revisar en Getnet',
		'devuelto'  => 'Devuelto',
	);
}

function mew_pago_estado_texto( $id ) {
	$estados = mew_pago_estados();
	$estado  = (string) get_post_meta( $id, '_mew_estado', true );
	return ( isset( $estados[ $estado ] ) ? $estados[ $estado ] : $estado )
		. ( 'live' === get_post_meta( $id, '_mew_entorno', true ) ? '' : ' (prueba)' );
}

function mew_pago_admin_init() {
	register_setting( 'mew_pago', MEW_PAGO, array( 'type' => 'array', 'sanitize_callback' => 'mew_pago_limpiar_ajustes' ) );
	register_setting( 'mew_pago', MEW_PAGO_CLAVES, array( 'type' => 'array', 'sanitize_callback' => 'mew_pago_limpiar_claves' ) );

	add_filter( 'manage_' . MEW_PEDIDO . '_posts_columns', 'mew_pago_columnas' );
	add_action( 'manage_' . MEW_PEDIDO . '_posts_custom_column', 'mew_pago_columna', 10, 2 );
	add_filter( 'bulk_actions-edit-' . MEW_PEDIDO, 'mew_pago_sin_edicion' );
	add_filter( 'post_row_actions', 'mew_pago_acciones', 10, 2 );
	add_filter( 'display_post_states', 'mew_pago_sin_estado_wp', 10, 2 );
	add_action( 'add_meta_boxes_' . MEW_PEDIDO, 'mew_pago_cajas' );
}

function mew_pago_columnas() {
	return array(
		'cb'          => '<input type="checkbox" />',
		'title'       => 'Referencia',
		'mew_estado'  => 'Estado',
		'mew_cliente' => 'Comprador',
		'mew_total'   => 'Total',
		'date'        => 'Fecha',
	);
}

function mew_pago_columna( $columna, $id ) {
	$d = get_post_meta( $id, '_mew_datos', true );
	if ( ! is_array( $d ) ) {
		return;
	}
	if ( 'mew_estado' === $columna ) {
		echo '<strong>' . esc_html( mew_pago_estado_texto( $id ) ) . '</strong>';
	} elseif ( 'mew_cliente' === $columna ) {
		echo esc_html( $d['cliente']['fullName'] . ( '' !== $d['cliente']['company'] ? ' · ' . $d['cliente']['company'] : '' ) );
	} elseif ( 'mew_total' === $columna ) {
		echo esc_html( mew_pago_dinero( $d['total'], 'es' ) );
	}
}

function mew_pago_sin_edicion( $acciones ) {
	unset( $acciones['edit'] );
	return $acciones;
}

function mew_pago_acciones( $acciones, $post ) {
	if ( MEW_PEDIDO === $post->post_type ) {
		unset( $acciones['inline hide-if-no-js'], $acciones['edit'] );
	}
	return $acciones;
}

function mew_pago_sin_estado_wp( $estados, $post ) {
	return MEW_PEDIDO === $post->post_type ? array() : $estados;
}

function mew_pago_cajas() {
	remove_meta_box( 'submitdiv', MEW_PEDIDO, 'side' );
	remove_meta_box( 'slugdiv', MEW_PEDIDO, 'normal' );
	add_meta_box( 'mew_pedido_detalle', 'Pedido', 'mew_pago_detalle', MEW_PEDIDO, 'normal', 'high' );
}

function mew_pago_detalle( $post ) {
	$d = get_post_meta( $post->ID, '_mew_datos', true );
	if ( ! is_array( $d ) ) {
		echo '<p>Este pedido no tiene datos.</p>';
		return;
	}
	$c       = $d['cliente'];
	$bloques = array(
		'Referencia'   => $d['ref'],
		'Estado'       => mew_pago_estado_texto( $post->ID ),
		'Productos'    => mew_pago_resumen( $d, 'es' ),
		'Entrega'      => mew_pago_direccion( $c, 'es' ),
		'Contacto'     => $c['email'] . "\n" . $c['phone'],
		'NIF / VAT'    => $c['taxId'],
		'Indicaciones' => $c['notes'],
		'Idioma'       => strtoupper( $d['idioma'] ),
		'Historial'    => implode( "\n", (array) get_post_meta( $post->ID, '_mew_registro' ) ),
	);
	echo '<table class="form-table" role="presentation">';
	foreach ( $bloques as $titulo => $texto ) {
		if ( '' !== $texto ) {
			echo '<tr><th scope="row">' . esc_html( $titulo ) . '</th><td>' . nl2br( esc_html( $texto ) ) . '</td></tr>';
		}
	}
	echo '</table>';
}

/* ── Ajustes ── */

/** «8,50» o «8.50» → céntimos. null si está vacío o no es un importe. */
function mew_pago_a_centimos( $valor ) {
	$valor = str_replace( array( ' ', '€' ), '', is_scalar( $valor ) ? (string) $valor : '' );
	$valor = str_replace( ',', '.', $valor );
	return preg_match( '/^\d{1,5}(\.\d{1,2})?$/', $valor ) ? (int) round( (float) $valor * 100 ) : null;
}

function mew_pago_limpiar_ajustes( $v ) {
	$v = is_array( $v ) ? $v : array();
	// WordPress vuelve a llamar a esta función al crear la opción: lo ya limpio se deja igual.
	if ( ! empty( $v['limpio'] ) ) {
		return $v;
	}
	$tienda = mew_pago_tienda();
	$zonas  = array();
	foreach ( isset( $v['zonas'] ) && is_array( $v['zonas'] ) ? array_slice( $v['zonas'], 0, MEW_PAGO_ZONAS ) : array() as $z ) {
		$texto  = strtoupper( isset( $z['paises'] ) ? (string) $z['paises'] : '' );
		$paises = array_values( array_unique( array_filter( preg_split( '/[^A-Z]+/', $texto ) ) ) );
		if ( ! $paises ) {
			continue;
		}
		$malos = array_diff( $paises, array_keys( isset( $tienda['paises'] ) ? $tienda['paises'] : array() ) );
		$coste = mew_pago_a_centimos( isset( $z['coste'] ) ? $z['coste'] : '' );
		if ( $malos || null === $coste ) {
			add_settings_error( MEW_PAGO, 'zona', 'Zona de envío «' . implode( ', ', $paises ) . '» no guardada: ' . ( $malos ? 'código de país desconocido (' . implode( ', ', $malos ) . ').' : 'falta el coste (ponga 0 si es gratis).' ) );
			continue;
		}
		$zonas[] = array(
			'paises' => $paises,
			'coste'  => $coste,
			'gratis' => mew_pago_a_centimos( isset( $z['gratis'] ) ? $z['gratis'] : '' ),
		);
	}
	$correos = array_filter( array_map( 'sanitize_email', explode( ',', isset( $v['correo'] ) ? (string) $v['correo'] : '' ) ) );
	$modo    = isset( $v['modo'] ) ? (string) $v['modo'] : 'off';
	return array(
		'modo'     => in_array( $modo, array( 'off', 'test', 'live' ), true ) ? $modo : 'off',
		'fuc'      => (string) preg_replace( '/\D/', '', isset( $v['fuc'] ) ? (string) $v['fuc'] : '' ),
		'terminal' => (string) preg_replace( '/\D/', '', isset( $v['terminal'] ) ? (string) $v['terminal'] : '' ),
		'correo'   => implode( ', ', $correos ),
		'zonas'    => $zonas,
		'islas'    => ! empty( $v['islas'] ),
		'limpio'   => true,
	);
}

/** Las claves no se vuelven a mostrar: dejar el campo vacío conserva la guardada. */
function mew_pago_limpiar_claves( $v ) {
	$v      = is_array( $v ) ? $v : array();
	$claves = array(
		'test' => mew_pago_clave( 'test' ),
		'live' => mew_pago_clave( 'live' ),
	);
	foreach ( $claves as $entorno => $actual ) {
		$nueva = isset( $v[ $entorno ] ) ? trim( (string) $v[ $entorno ] ) : '';
		if ( '' === $nueva || $nueva === $actual ) {
			continue;
		}
		if ( mew_getnet_clave_valida( $nueva ) ) {
			$claves[ $entorno ] = $nueva;
		} else {
			add_settings_error( MEW_PAGO_CLAVES, 'clave', 'La clave ' . ( 'live' === $entorno ? 'real' : 'de pruebas' ) . ' no se guardó: debe tener 32 caracteres, tal como la muestra Getnet.' );
		}
	}
	return $claves;
}

function mew_pago_formulario_ajustes() {
	$a     = mew_pago_ajustes();
	$n     = MEW_PAGO;
	$aviso = (int) get_option( 'mew_pago_aviso', 0 );
	$euros = static function ( $c ) {
		return null === $c ? '' : number_format( $c / 100, 2, ',', '' );
	};
	?>
	<h2>Pago con tarjeta (Getnet)</h2>
	<?php if ( 'off' !== $a['modo'] ) : ?>
		<?php $faltan = mew_pago_faltan( $a['modo'] ); ?>
		<?php if ( $faltan ) : ?>
			<div class="notice notice-warning inline"><p><strong>Todavía no se puede cobrar.</strong> Falta: <?php echo esc_html( implode( ', ', $faltan ) ); ?>.</p></div>
		<?php elseif ( 'test' === $a['modo'] ) : ?>
			<div class="notice notice-info inline"><p><strong>Modo de pruebas.</strong> Solo usted, conectado como administrador, ve el botón «Pagar con tarjeta». No se cobra dinero.</p></div>
		<?php else : ?>
			<div class="notice notice-success inline"><p><strong>Cobrando de verdad.</strong> Todos los visitantes pueden pagar con tarjeta.</p></div>
		<?php endif; ?>
	<?php endif; ?>
	<form method="post" action="options.php" autocomplete="off">
		<?php settings_fields( 'mew_pago' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">Estado</th>
				<td>
					<?php
					foreach ( array(
						'off'  => 'Apagado: solo pedidos por WhatsApp',
						'test' => 'Pruebas: solo lo ven los administradores, no cobra',
						'live' => 'Real: lo ve todo el mundo y cobra',
					) as $valor => $texto ) :
						?>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[modo]" value="<?php echo esc_attr( $valor ); ?>" <?php checked( $a['modo'], $valor ); ?> /> <?php echo esc_html( $texto ); ?></label><br />
					<?php endforeach; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mew-fuc">Número de comercio (FUC)</label></th>
				<td><input id="mew-fuc" class="regular-text" name="<?php echo esc_attr( $n ); ?>[fuc]" value="<?php echo esc_attr( $a['fuc'] ); ?>" inputmode="numeric" maxlength="9" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="mew-terminal">Terminal</label></th>
				<td><input id="mew-terminal" class="small-text" name="<?php echo esc_attr( $n ); ?>[terminal]" value="<?php echo esc_attr( $a['terminal'] ); ?>" inputmode="numeric" maxlength="3" /></td>
			</tr>
			<?php
			foreach ( array(
				'test' => 'Clave secreta de pruebas',
				'live' => 'Clave secreta real',
			) as $entorno => $texto ) :
				?>
				<tr>
					<th scope="row"><label for="mew-clave-<?php echo esc_attr( $entorno ); ?>"><?php echo esc_html( $texto ); ?></label></th>
					<td>
						<input id="mew-clave-<?php echo esc_attr( $entorno ); ?>" class="regular-text" type="password" name="<?php echo esc_attr( MEW_PAGO_CLAVES ); ?>[<?php echo esc_attr( $entorno ); ?>]" value="" autocomplete="new-password" />
						<p class="description"><?php echo '' === mew_pago_clave( $entorno ) ? 'Sin guardar.' : 'Guardada. Déjelo vacío para conservarla.'; ?></p>
					</td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><label for="mew-correo">Correo que recibe los pedidos</label></th>
				<td>
					<input id="mew-correo" class="regular-text" name="<?php echo esc_attr( $n ); ?>[correo]" value="<?php echo esc_attr( $a['correo'] ); ?>" />
					<p class="description">Varios, separados por comas.</p>
				</td>
			</tr>
			<tr>
				<th scope="row">Envíos</th>
				<td>
					<table class="widefat striped" style="max-width:640px">
						<thead><tr><th>Países (códigos: ES, PT, FR…)</th><th>Coste por pedido (€)</th><th>Gratis desde (€, opcional)</th></tr></thead>
						<tbody>
						<?php for ( $i = 0; $i < MEW_PAGO_ZONAS; $i++ ) : ?>
							<?php $z = isset( $a['zonas'][ $i ] ) ? $a['zonas'][ $i ] : null; ?>
							<tr>
								<td><input style="width:100%" aria-label="Países" name="<?php echo esc_attr( $n . '[zonas][' . $i . '][paises]' ); ?>" value="<?php echo esc_attr( $z ? implode( ', ', $z['paises'] ) : '' ); ?>" /></td>
								<td><input class="small-text" aria-label="Coste" name="<?php echo esc_attr( $n . '[zonas][' . $i . '][coste]' ); ?>" value="<?php echo esc_attr( $z ? $euros( $z['coste'] ) : '' ); ?>" inputmode="decimal" /></td>
								<td><input class="small-text" aria-label="Gratis desde" name="<?php echo esc_attr( $n . '[zonas][' . $i . '][gratis]' ); ?>" value="<?php echo esc_attr( $z ? $euros( $z['gratis'] ) : '' ); ?>" inputmode="decimal" /></td>
							</tr>
						<?php endfor; ?>
						</tbody>
					</table>
					<p class="description">Solo se puede pagar con tarjeta a los países de esta lista. A los demás se les ofrece WhatsApp.</p>
					<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[islas]" value="1" <?php checked( $a['islas'] ); ?> /> Enviar también a Canarias, Ceuta y Melilla con la tarifa de España (llevan otro impuesto y aduana)</label>
				</td>
			</tr>
		</table>
		<?php submit_button( 'Guardar pago con tarjeta' ); ?>
	</form>
	<p class="description">
		En el panel de Getnet (Módulo de Administración) la notificación en línea debe estar en «HTTP»: sin ella los pedidos no pasan a «Pagado».
		Última notificación recibida: <?php echo $aviso ? esc_html( wp_date( 'd/m/Y H:i', $aviso ) ) : 'ninguna todavía'; ?>.
		Los pedidos están en <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . MEW_PEDIDO ) ); ?>">Pedidos web</a>.
	</p>
	<?php
}
