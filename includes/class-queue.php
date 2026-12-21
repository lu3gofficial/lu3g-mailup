<?php
/**
 * Invio a MailUp con nuovi tentativi.
 *
 * Il primo tentativo parte subito, durante l'invio del form. Se MailUp non risponde o dà un errore passeggero
 * (rete, 5xx, 429) si riprova con il cron di WordPress dopo 5 minuti, 30 minuti e 2 ore; dopo il quarto tentativo
 * l'invio è "fallito" e compare l'avviso in bacheca. Gli errori che non si risolvono da soli (credenziali, lista
 * inesistente, dati rifiutati) diventano subito "falliti". Ogni passaggio finisce nel registro (LU3G_MU_Log).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Queue {

	const RETRY_HOOK   = 'lu3g_mu_retry';
	const CLEANUP_HOOK = 'lu3g_mu_cleanup';

	/** Attesa prima del 2°, 3° e 4° tentativo. */
	const DELAYS = array( 300, 1800, 7200 );

	public static function init() {
		add_action( self::RETRY_HOOK, array( __CLASS__, 'process' ) );
		add_action( self::CLEANUP_HOOK, array( 'LU3G_MU_Log', 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'schedule_cleanup' ) );
	}

	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	public static function unschedule_all() {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_unschedule_hook( self::RETRY_HOOK );
	}

	/**
	 * Dall'azione del form. $plan da LU3G_MU_Subscriber::plan(), $meta con form e page_url.
	 * Restituisce '' se tutto bene (o se si riproverà), altrimenti il messaggio d'errore da mostrare all'admin.
	 */
	public static function handle( array $plan, array $meta ) {
		if ( 'skip' === $plan['action'] ) {
			LU3G_MU_Log::add( LU3G_MU_Log::SKIPPED, $plan, $meta, $plan['message'] );
			return '';
		}
		if ( 'error' === $plan['action'] ) {
			LU3G_MU_Log::add( LU3G_MU_Log::FAILED, $plan, $meta, $plan['message'] );
			LU3G_MU_Settings::set_last_error( $plan['message'], $meta );
			return $plan['message'];
		}

		$id = LU3G_MU_Log::add( LU3G_MU_Log::QUEUED, $plan, $meta );
		if ( ! $id ) {
			// Senza tabella (non dovrebbe succedere) si invia lo stesso, senza registro né nuovi tentativi.
			$result = LU3G_MU_Api::subscribe( $plan['list'], $plan['group'], $plan['contact'], $plan['confirm'] );
			if ( is_wp_error( $result ) ) {
				LU3G_MU_Settings::set_last_error( $result->get_error_message(), $meta + array( 'email' => $plan['contact']['email'] ) );
				return $result->get_error_message();
			}
			return '';
		}
		$row = self::process( $id );
		return $row && LU3G_MU_Log::FAILED === $row['status'] ? (string) $row['message'] : '';
	}

	/** "Riprova" dalla pagina Registro: si riparte da capo con i tentativi. */
	public static function retry_now( $id ) {
		$row = LU3G_MU_Log::get( $id );
		if ( ! $row || ! in_array( $row['status'], array( LU3G_MU_Log::FAILED, LU3G_MU_Log::RETRYING ), true ) ) {
			return null;
		}
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( (int) $id ) );
		LU3G_MU_Log::update( $id, array( 'attempts' => 0 ) );
		return self::process( $id );
	}

	/** Un tentativo per la riga $id. Restituisce la riga aggiornata. */
	public static function process( $id ) {
		$row = LU3G_MU_Log::get( $id );
		if ( ! $row || ! in_array( $row['status'], array( LU3G_MU_Log::QUEUED, LU3G_MU_Log::RETRYING, LU3G_MU_Log::FAILED ), true ) ) {
			return $row;
		}
		$plan = LU3G_MU_Log::plan_of( $row );
		if ( ! $plan ) {
			LU3G_MU_Log::update( $id, array( 'status' => LU3G_MU_Log::FAILED, 'next_try' => null, 'message' => 'Dati del contatto non più disponibili: non si può riprovare.' ) );
			return LU3G_MU_Log::get( $id );
		}

		$attempts = (int) $row['attempts'] + 1;
		$result   = LU3G_MU_Api::subscribe( $plan['list'], $plan['group'], $plan['contact'], $plan['confirm'] );

		if ( ! is_wp_error( $result ) ) {
			LU3G_MU_Log::update(
				$id,
				array(
					'status'   => $plan['confirm'] ? LU3G_MU_Log::PENDING : LU3G_MU_Log::SUBSCRIBED,
					'attempts' => $attempts,
					'next_try' => null,
					'message'  => $result ? 'Contatto MailUp #' . (int) $result : '',
					'payload'  => null, // chiuso: i dati personali non servono più
				)
			);
			return LU3G_MU_Log::get( $id );
		}

		$message = $result->get_error_message();
		if ( LU3G_MU_Api::is_temporary( $result ) && $attempts <= count( self::DELAYS ) ) {
			$delay = self::DELAYS[ $attempts - 1 ];
			LU3G_MU_Log::update(
				$id,
				array(
					'status'   => LU3G_MU_Log::RETRYING,
					'attempts' => $attempts,
					'next_try' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
					'message'  => $message,
				)
			);
			wp_schedule_single_event( time() + $delay, self::RETRY_HOOK, array( (int) $id ) );
			return LU3G_MU_Log::get( $id );
		}

		LU3G_MU_Log::update( $id, array( 'status' => LU3G_MU_Log::FAILED, 'attempts' => $attempts, 'next_try' => null, 'message' => $message ) );
		LU3G_MU_Settings::set_last_error( $message, array( 'form' => $row['form'], 'email' => $plan['contact']['email'] ) );
		return LU3G_MU_Log::get( $id );
	}
}
