<?php
// Al borrar el plugin desde WordPress se eliminan sus ajustes y las claves de
// Getnet. Los pedidos se conservan: hacen falta para la contabilidad.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'mew_live', 'mew_version', 'mew_pago', 'mew_pago_claves', 'mew_pago_aviso' ) as $mew_opcion ) {
	delete_option( $mew_opcion );
}
