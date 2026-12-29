<?php
/**
 * Servidor local con el plugin ya empaquetado (npm run wp):
 *   MEW_SIM_DATOS=/ruta/datos.bin php -S 127.0.0.1:5632 tests/wordpress/router.php
 * /sim/admin entra como administrador; /sim/salir sale; /sim/ajustes y
 * /sim/pedidos muestran las pantallas del plugin; /sim/correos, los correos.
 */
require __DIR__ . '/simulador.php';
$plugin = dirname( __DIR__, 2 ) . '/dist-wp/morano-europe-web';
$ruta   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( 0 === strpos( $ruta, '/wp-content/plugins/morano-europe-web/site/' ) ) {
	$f    = $plugin . substr( $ruta, strlen( '/wp-content/plugins/morano-europe-web' ) );
	$tipo = array( 'css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'avif' => 'image/avif', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'woff2' => 'font/woff2', 'webmanifest' => 'application/manifest+json' );
	if ( strpos( $f, '..' ) || ! is_file( $f ) ) { http_response_code( 404 ); exit; }
	header( 'Content-Type: ' . ( $tipo[ pathinfo( $f, PATHINFO_EXTENSION ) ] ?? 'application/octet-stream' ) );
	readfile( $f );
	exit;
}
Sim::cargar();
Sim::$web   = 'http://' . $_SERVER['HTTP_HOST'];
Sim::$admin = isset( $_COOKIE['sim_admin'] );
register_shutdown_function( array( 'Sim', 'guardar' ) );
require $plugin . '/morano-europe-web.php';
Sim::$d['opciones']['mew_live'] = true;
do_action( 'admin_init' );

if ( 0 === strpos( $ruta, '/wp-json/' ) ) {
	do_action( 'rest_api_init' );
	$f = Sim::$rutas[ substr( $ruta, 8 ) ] ?? null;
	if ( ! $f || 'POST' !== $_SERVER['REQUEST_METHOD'] ) { http_response_code( 404 ); exit; }
	// Como WordPress: sin el código de seguridad, la petición no cuenta como de un usuario conectado.
	Sim::$admin = Sim::$admin && 'nonce-sim' === ( $_SERVER['HTTP_X_WP_NONCE'] ?? '' );
	$r = $f( new WP_REST_Request( json_decode( file_get_contents( 'php://input' ), true ), $_POST, array( 'origin' => $_SERVER['HTTP_ORIGIN'] ?? null ) ) );
	http_response_code( $r->status );
	header( 'Content-Type: application/json' );
	foreach ( $r->headers as $k => $v ) { header( "$k: $v" ); }
	echo json_encode( $r->data );
	exit;
}
if ( 0 === strpos( $ruta, '/sim/' ) ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	if ( '/sim/admin' === $ruta ) { setcookie( 'sim_admin', '1', 0, '/' ); echo 'administrador'; exit; }
	if ( '/sim/salir' === $ruta ) { setcookie( 'sim_admin', '', 1, '/' ); echo 'visitante'; exit; }
	echo '<!doctype html><meta charset="utf-8"><title>Simulador</title><style>body{font:14px/1.5 system-ui;margin:24px;max-width:960px}table{border-collapse:collapse}th{text-align:left;vertical-align:top;padding:10px 16px 10px 0}td{padding:8px 8px 8px 0}.widefat td,.widefat th{border:1px solid #ccc;padding:8px}.notice{border-left:4px solid #dba617;padding:1px 12px;background:#fff8e5}.regular-text{width:25em}.small-text{width:6em}</style>';
	if ( '/sim/ajustes' === $ruta ) {
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			foreach ( array( 'mew_pago', 'mew_pago_claves' ) as $o ) { update_option( $o, $_POST[ $o ] ?? null ); }
			foreach ( Sim::$avisos as $a ) { echo '<p class="notice">' . esc_html( $a ) . '</p>'; }
		}
		ob_start(); mew_pago_formulario_ajustes(); echo str_replace( 'action="options.php"', 'action="/sim/ajustes"', ob_get_clean() );
	} elseif ( '/sim/pedidos' === $ruta ) {
		foreach ( array_reverse( Sim::$d['posts'], true ) as $id => $p ) { echo '<h2>' . esc_html( $p['post_title'] ) . '</h2>'; mew_pago_detalle( (object) array( 'ID' => $id ) ); }
	} elseif ( '/sim/correos' === $ruta ) {
		foreach ( Sim::$d['correos'] as $c ) { echo '<h3>' . esc_html( $c['asunto'] ) . '</h3><p>Para: ' . esc_html( implode( ', ', $c['para'] ) ) . ' · ' . esc_html( implode( ' ', $c['cab'] ) ) . '</p><pre>' . esc_html( $c['texto'] ) . '</pre>'; }
	}
	exit;
}
do_action( 'init' );
http_response_code( 404 );
echo 'WordPress (simulado): ' . esc_html( $ruta );
