<?php
/**
 * Getnet Europe (TPV «Get Checkout», plataforma Redsys): firma de la petición
 * de pago y lectura de la notificación. Sin funciones de WordPress, para
 * poder probarlo suelto (tests/pagos.php).
 *
 * Documentación: https://desarrolladores.getnet.eu → Conexión por redirección.
 * Firma HMAC_SHA256_V1: la clave del comercio (Base64) cifra en 3DES el número
 * de pedido y el resultado firma Ds_MerchantParameters con HMAC-SHA256.
 */

defined( 'ABSPATH' ) || exit;

define( 'MEW_GETNET_VERSION', 'HMAC_SHA256_V1' );

/** Origen y dirección de la página de pago según el entorno. */
function mew_getnet_origen( $entorno ) {
	return 'live' === $entorno ? 'https://sis.redsys.es' : 'https://sis-t.redsys.es:25443';
}

function mew_getnet_url( $entorno ) {
	return mew_getnet_origen( $entorno ) . '/sis/realizarPago';
}

/** La clave del comercio son 24 bytes en Base64 (32 caracteres). */
function mew_getnet_clave_valida( $clave ) {
	$bin = base64_decode( (string) $clave, true );
	return false !== $bin && 24 === strlen( $bin );
}

/** Firma de unos parámetros (ya en Base64) para un número de pedido. */
function mew_getnet_firma( $clave, $pedido, $parametros ) {
	$largo  = (int) ( ceil( strlen( $pedido ) / 8 ) * 8 );
	$propia = openssl_encrypt(
		str_pad( $pedido, $largo, "\0" ),
		'des-ede3-cbc',
		(string) base64_decode( $clave, true ),
		OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
		str_repeat( "\0", 8 )
	);
	if ( false === $propia || '' === $propia ) {
		return '';
	}
	return base64_encode( hash_hmac( 'sha256', $parametros, $propia, true ) );
}

/** Campos del formulario que lleva al comprador a la página de pago. */
function mew_getnet_formulario( $clave, array $datos ) {
	$parametros = base64_encode( (string) json_encode( $datos ) );
	return array(
		'Ds_SignatureVersion'   => MEW_GETNET_VERSION,
		'Ds_MerchantParameters' => $parametros,
		'Ds_Signature'          => mew_getnet_firma( $clave, (string) $datos['DS_MERCHANT_ORDER'], $parametros ),
	);
}

/**
 * Parámetros de una notificación, con las claves en mayúsculas. NO comprueba la
 * firma: solo sirve para saber de qué pedido habla. Devuelve null si no se lee.
 */
function mew_getnet_leer( $parametros ) {
	$json  = base64_decode( strtr( (string) $parametros, '-_', '+/' ), true );
	$datos = false === $json ? null : json_decode( $json, true );
	if ( ! is_array( $datos ) ) {
		return null;
	}
	$limpio = array();
	foreach ( $datos as $k => $v ) {
		if ( is_scalar( $v ) ) {
			$limpio[ strtoupper( (string) $k ) ] = urldecode( (string) $v );
		}
	}
	return $limpio;
}

/** ¿La firma recibida corresponde a esos parámetros y a esa clave? */
function mew_getnet_firma_valida( $clave, $pedido, $parametros, $firma, $version ) {
	if ( MEW_GETNET_VERSION !== $version || ! mew_getnet_clave_valida( $clave ) || '' === (string) $firma ) {
		return false;
	}
	$buena = mew_getnet_firma( $clave, (string) $pedido, (string) $parametros );
	return '' !== $buena && hash_equals( $buena, strtr( (string) $firma, '-_', '+/' ) );
}

/** Ds_Response de 0000 a 0099 = operación autorizada. */
function mew_getnet_autorizada( $respuesta ) {
	return 1 === preg_match( '/^\d{1,4}$/', (string) $respuesta ) && (int) $respuesta <= 99;
}
