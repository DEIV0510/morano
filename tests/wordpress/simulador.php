<?php
/**
 * WordPress mínimo para probar el plugin sin instalar WordPress: solo las
 * funciones que usa, con el mismo comportamiento en lo que importa (p. ej.
 * update_post_meta con valor anterior solo escribe si coincide). Los datos se
 * guardan en el archivo JSON que indique MEW_SIM_DATOS. Nunca va al plugin.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
error_reporting( E_ALL );
set_error_handler(
	static function ( $n, $m, $f, $l ) {
		throw new ErrorException( $m, 0, $n, $f, $l );
	}
);

class Sim {
	public static $d      = array( 'opciones' => array(), 'temporales' => array(), 'posts' => array(), 'meta' => array(), 'correos' => array(), 'n' => 100 );
	public static $hooks  = array();
	public static $rutas  = array();
	public static $avisos = array();
	public static $admin  = false;
	public static $web    = 'https://moranoeurope.com';
	public static $falla_correo = false;
	public static function cargar() {
		$f = getenv( 'MEW_SIM_DATOS' );
		if ( $f && is_file( $f ) ) {
			self::$d = unserialize( file_get_contents( $f ) );
		}
	}
	public static function guardar() {
		$f = getenv( 'MEW_SIM_DATOS' );
		if ( $f ) {
			file_put_contents( $f, serialize( self::$d ) );
		}
	}
}

class WP_REST_Request {
	public $cabeceras; public $cuerpo; public $json;
	public function __construct( $json = null, $cuerpo = array(), $cabeceras = array() ) {
		$this->json = $json; $this->cuerpo = $cuerpo; $this->cabeceras = $cabeceras;
	}
	public function get_header( $k ) { return $this->cabeceras[ strtolower( $k ) ] ?? null; }
	public function get_json_params() { return $this->json; }
	public function get_body_params() { return $this->cuerpo; }
}
class WP_REST_Response {
	public $data; public $status; public $headers = array();
	public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
	public function header( $k, $v ) { $this->headers[ $k ] = $v; }
}

function add_action( $h, $f, $p = 10, $n = 1 ) { Sim::$hooks[ $h ][ $p ][] = $f; }
function add_filter( $h, $f, $p = 10, $n = 1 ) { add_action( $h, $f, $p, $n ); }
function remove_filter( $h, $f, $p = 10 ) { Sim::$hooks[ $h ][ $p ] = array_filter( Sim::$hooks[ $h ][ $p ] ?? array(), static function ( $x ) use ( $f ) { return $x !== $f; } ); }
function do_action( $h, ...$a ) { $t = Sim::$hooks[ $h ] ?? array(); ksort( $t ); foreach ( $t as $l ) { foreach ( $l as $f ) { $f( ...$a ); } } }
function apply_filters( $h, $v, ...$a ) { $t = Sim::$hooks[ $h ] ?? array(); ksort( $t ); foreach ( $t as $l ) { foreach ( $l as $f ) { $v = $f( $v, ...$a ); } } return $v; }
function register_activation_hook() {}
function register_deactivation_hook() {}
function plugin_basename( $f ) { return basename( $f ); }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return false; }
function is_multisite() { return false; }
function current_user_can( $c ) { return Sim::$admin; }
function is_user_logged_in() { return Sim::$admin; }
function wp_create_nonce( $a ) { return 'nonce-sim'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function home_url( $p = '' ) { return Sim::$web . $p; }
function admin_url( $p = '' ) { return Sim::$web . '/wp-admin/' . $p; }
function rest_url( $p = '' ) { return Sim::$web . '/wp-json/' . $p; }
function wp_make_link_relative( $u ) { return preg_replace( '#^https?://[^/]+#', '', $u ); }
function wp_json_encode( $d, $o = 0 ) { return json_encode( $d, $o ); }
function status_header( $s ) { http_response_code( $s ); }
function nocache_headers() { header( 'Cache-Control: no-cache, no-store, private' ); }
function wp_redirect( $u, $s ) { header( 'Location: ' . $u, true, $s ); }
function get_option( $k, $def = false ) { return array_key_exists( $k, Sim::$d['opciones'] ) ? Sim::$d['opciones'][ $k ] : $def; }
function update_option( $k, $v, $auto = null ) {
	$v = apply_filters( 'sanitize_option_' . $k, $v );
	if ( ! array_key_exists( $k, Sim::$d['opciones'] ) ) { // WordPress limpia otra vez al crear la opción.
		$v = apply_filters( 'sanitize_option_' . $k, $v );
	}
	Sim::$d['opciones'][ $k ] = $v;
	do_action( 'update_option_' . $k );
	return true;
}
function register_setting( $g, $k, $a ) { add_filter( 'sanitize_option_' . $k, $a['sanitize_callback'] ); }
function add_settings_error( $s, $c, $m ) { Sim::$avisos[] = $m; }
function get_transient( $k ) { $t = Sim::$d['temporales'][ $k ] ?? null; return $t && $t[1] > time() ? $t[0] : false; }
function set_transient( $k, $v, $s ) { Sim::$d['temporales'][ $k ] = array( $v, time() + $s ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_insert_post( $p ) { $id = ++Sim::$d['n']; Sim::$d['posts'][ $id ] = $p + array( 'fecha' => time() ); Sim::$d['meta'][ $id ] = array(); return $id; }
function wp_delete_post( $id ) { unset( Sim::$d['posts'][ $id ], Sim::$d['meta'][ $id ] ); }
function is_wp_error( $x ) { return false; }
function add_post_meta( $id, $k, $v ) { Sim::$d['meta'][ $id ][ $k ][] = wp_unslash( $v ); return true; }
function get_post_meta( $id, $k, $uno = false ) { $v = Sim::$d['meta'][ $id ][ $k ] ?? array(); return $uno ? ( $v[0] ?? '' ) : $v; }
function update_post_meta( $id, $k, $v, $antes = '' ) {
	$v = wp_unslash( $v );
	$l = Sim::$d['meta'][ $id ][ $k ] ?? array();
	if ( ! $l ) { return add_post_meta( $id, $k, wp_slash( $v ) ); }
	if ( '' === $antes && 1 === count( $l ) && $l[0] === $v ) { return false; }
	$n = 0;
	foreach ( $l as $i => $x ) {
		if ( ( '' === $antes || $x === $antes ) && $x !== $v ) { $l[ $i ] = $v; $n++; }
	}
	Sim::$d['meta'][ $id ][ $k ] = $l;
	return $n > 0;
}
function get_posts( $q ) {
	$r = array();
	foreach ( Sim::$d['posts'] as $id => $p ) {
		if ( $p['post_type'] !== $q['post_type'] || $p['post_status'] !== $q['post_status'] ) { continue; }
		if ( isset( $q['meta_key'] ) && ! in_array( $q['meta_value'], Sim::$d['meta'][ $id ][ $q['meta_key'] ] ?? array(), true ) ) { continue; }
		if ( isset( $q['meta_query'] ) && ! in_array( get_post_meta( $id, $q['meta_query'][0]['key'], true ), $q['meta_query'][0]['value'], true ) ) { continue; }
		if ( isset( $q['date_query'] ) && $p['fecha'] >= strtotime( $q['date_query'][0]['before'] ) ) { continue; }
		$r[] = $id;
	}
	return array_slice( $r, 0, $q['posts_per_page'] );
}
function register_post_type( $n, $a ) {}
function wp_next_scheduled( $h ) { return true; }
function wp_schedule_event() {}
function wp_clear_scheduled_hook() {}
function register_rest_route( $ns, $r, $a ) { Sim::$rutas[ '/' . $ns . $r ] = $a['callback']; }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $s ) ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( $s ) ); }
function sanitize_email( $e ) { $e = trim( $e ); return is_email( $e ) ? $e : ''; }
function is_email( $e ) { return filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; }
function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
function wp_mail( $para, $asunto, $texto, $cab = array() ) {
	if ( Sim::$falla_correo ) { return false; }
	Sim::$d['correos'][] = array( 'para' => (array) $para, 'asunto' => $asunto, 'texto' => $texto, 'cab' => $cab );
	return true;
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function checked( $a, $b = true ) { if ( (string) $a === (string) $b ) { echo "checked='checked'"; } }
function settings_fields( $g ) { echo '<input type="hidden" name="option_page" value="' . esc_attr( $g ) . '">'; }
function submit_button( $t ) { echo '<p><button class="button button-primary">' . esc_html( $t ) . '</button></p>'; }
function add_options_page() {}
function add_meta_box() {}
function remove_meta_box() {}
