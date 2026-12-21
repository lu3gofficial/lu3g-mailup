<?php
/**
 * Disinstallazione: cancella credenziali, token, liste, registro degli invii e operazioni programmate.
 * Le impostazioni dell'azione nei form restano dentro i form di Elementor e non danno fastidio.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'lu3g_mailup_credentials', 'lu3g_mailup_token', 'lu3g_mailup_catalog', 'lu3g_mailup_last_error', 'lu3g_mailup_last_sync', 'lu3g_mailup_failures_seen', 'lu3g_mailup_db_version' ) as $lu3g_mu_option ) {
	delete_option( $lu3g_mu_option );
}
delete_transient( 'lu3g_mu_flash' );
wp_clear_scheduled_hook( 'lu3g_mu_cleanup' );
wp_unschedule_hook( 'lu3g_mu_retry' );

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lu3g_mailup_log' ); // phpcs:ignore WordPress.DB
