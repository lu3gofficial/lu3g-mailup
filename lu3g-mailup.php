<?php
/**
 * Plugin Name:       LU3G MailUp
 * Description:       Collega i form di Elementor Pro a MailUp: nuova azione "MailUp" dopo l'invio, che iscrive il contatto a una lista e a un gruppo dell'account del cliente, solo se ha dato il consenso.
 * Version:           0.2.1
 * Plugin URI:        https://github.com/lu3gofficial/lu3g-mailup
 * Update URI:        https://github.com/lu3gofficial/lu3g-mailup
 * Author:            LU3G Agenzia Web
 * Author URI:        https://lu3g.it
 * Text Domain:       lu3g-mailup
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  elementor
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LU3G_MU_VERSION', '0.2.1' );
define( 'LU3G_MU_FILE', __FILE__ );
define( 'LU3G_MU_PATH', plugin_dir_path( __FILE__ ) );

require_once LU3G_MU_PATH . 'includes/class-settings.php';
require_once LU3G_MU_PATH . 'includes/class-api.php';
require_once LU3G_MU_PATH . 'includes/class-subscriber.php';
require_once LU3G_MU_PATH . 'includes/class-log.php';
require_once LU3G_MU_PATH . 'includes/class-queue.php';

// Registro degli invii: tabella creata all'attivazione o, dopo un aggiornamento, al primo caricamento.
register_activation_hook( __FILE__, array( 'LU3G_MU_Log', 'install' ) );
register_deactivation_hook( __FILE__, array( 'LU3G_MU_Queue', 'unschedule_all' ) );
add_action( 'plugins_loaded', array( 'LU3G_MU_Log', 'maybe_install' ) );

// Nuovi tentativi e pulizia del registro con il cron di WordPress.
LU3G_MU_Queue::init();

// Azione "MailUp" nei form: esiste solo con Elementor Pro, che chiama questo hook quando carica i form.
add_action(
	'elementor_pro/forms/actions/register',
	function ( $registrar ) {
		require_once LU3G_MU_PATH . 'includes/class-form-action.php';
		$registrar->register( new LU3G_MailUp_Form_Action() );
	}
);

// Bacheca: Impostazioni → LU3G MailUp e avviso se manca Elementor Pro.
if ( is_admin() ) {
	require_once LU3G_MU_PATH . 'includes/class-admin.php';
	LU3G_MU_Admin::init();
}

/**
 * Aggiornamenti automatici dalle release GitHub di https://github.com/lu3gofficial/lu3g-mailup (vedi includes/class-updater.php).
 */
require_once __DIR__ . '/includes/class-updater.php';
LU3G_MailUp_Updater::init( __FILE__ );
