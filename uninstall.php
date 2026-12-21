<?php
/**
 * Disinstallazione: cancella credenziali, token, liste ed errori salvati. Le impostazioni dell'azione nei form restano
 * dentro i form di Elementor e non danno fastidio.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'lu3g_mailup_credentials', 'lu3g_mailup_token', 'lu3g_mailup_catalog', 'lu3g_mailup_last_error', 'lu3g_mailup_last_sync' ) as $lu3g_mu_option ) {
	delete_option( $lu3g_mu_option );
}
delete_transient( 'lu3g_mu_flash' );
