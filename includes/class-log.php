<?php
/**
 * Registro degli invii: una riga per ogni form inviato con l'azione MailUp.
 *
 * Tabella {prefix}lu3g_mailup_log. Nel registro l'email è mascherata (ma***@dominio.it). I dati completi del contatto
 * servono solo per i nuovi tentativi: stanno cifrati nella colonna payload e si cancellano appena l'invio è chiuso
 * (iscritto, saltato o fallito definitivamente). Le righe più vecchie di 90 giorni si cancellano da sole.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Log {

	const DB_VERSION     = '1';
	const OPT_DB_VERSION = 'lu3g_mailup_db_version';
	const KEEP_DAYS      = 90;

	/** Esiti. */
	const QUEUED     = 'queued';     // in attesa del primo invio
	const SUBSCRIBED = 'subscribed'; // iscritto
	const PENDING    = 'pending';    // iscritto, in attesa della conferma (double opt-in)
	const SKIPPED    = 'skipped';    // non inviato: consenso non dato
	const RETRYING   = 'retrying';   // errore passeggero, nuovo tentativo programmato
	const FAILED     = 'failed';     // non riuscito

	public static function labels() {
		return array(
			self::SUBSCRIBED => 'Iscritto',
			self::PENDING    => 'In attesa di conferma',
			self::SKIPPED    => 'Saltato (senza consenso)',
			self::QUEUED     => 'In coda',
			self::RETRYING   => 'Nuovo tentativo programmato',
			self::FAILED     => 'Fallito',
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_mailup_log';
	}

	/** Crea o aggiorna la tabella. Chiamata all'attivazione e, se serve, dopo un aggiornamento del plugin. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				form varchar(190) NOT NULL DEFAULT '',
				page_url varchar(255) NOT NULL DEFAULT '',
				email_masked varchar(190) NOT NULL DEFAULT '',
				list_id bigint(20) unsigned NOT NULL DEFAULT 0,
				group_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'queued',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_try datetime NULL DEFAULT NULL,
				message text NULL,
				payload longtext NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY created (created)
			) {$charset};"
		);
		update_option( self::OPT_DB_VERSION, self::DB_VERSION, true );
	}

	/** Dopo un aggiornamento automatico l'attivazione non riparte: la tabella si crea al primo caricamento. */
	public static function maybe_install() {
		if ( get_option( self::OPT_DB_VERSION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function drop() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB
		delete_option( self::OPT_DB_VERSION );
	}

	/* ------------------------------------------------------------------ scrittura */

	/**
	 * Nuova riga. $plan è il risultato di LU3G_MU_Subscriber::plan(), $meta form e page_url.
	 * Restituisce l'id della riga (0 se la tabella non c'è).
	 */
	public static function add( $status, array $plan, array $meta, $message = '' ) {
		global $wpdb;
		$now   = current_time( 'mysql', true );
		$email = isset( $plan['contact']['email'] ) ? (string) $plan['contact']['email'] : '';
		$ok    = $wpdb->insert( // phpcs:ignore WordPress.DB
			self::table(),
			array(
				'created'      => $now,
				'updated'      => $now,
				'form'         => substr( (string) ( $meta['form'] ?? '' ), 0, 190 ),
				'page_url'     => substr( (string) ( $meta['page_url'] ?? '' ), 0, 255 ),
				'email_masked' => '' !== $email ? LU3G_MU_Settings::mask_email( $email ) : '',
				'list_id'      => (int) ( $plan['list'] ?? 0 ),
				'group_id'     => (int) ( $plan['group'] ?? 0 ),
				'status'       => $status,
				'attempts'     => 0,
				'message'      => (string) $message,
				'payload'      => self::QUEUED === $status ? LU3G_MU_Settings::encrypt( wp_json_encode( $plan ) ) : null,
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	/* ------------------------------------------------------------------ lettura */

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	/** Il piano salvato per i nuovi tentativi, null se non c'è più. */
	public static function plan_of( array $row ) {
		if ( empty( $row['payload'] ) ) {
			return null;
		}
		$plan = json_decode( LU3G_MU_Settings::decrypt( (string) $row['payload'] ), true );
		return is_array( $plan ) && isset( $plan['contact']['email'] ) ? $plan : null;
	}

	/** Righe per la pagina Registro, più recenti prima. */
	public static function rows( $status, $page, $per_page ) {
		global $wpdb;
		$where = $status ? $wpdb->prepare( ' WHERE status = %s', $status ) : '';
		$sql   = 'SELECT id, created, form, page_url, email_masked, list_id, group_id, status, attempts, next_try, message, (payload IS NOT NULL AND payload <> \'\') AS can_retry FROM '
			. self::table() . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		return $wpdb->get_results( $wpdb->prepare( $sql, (int) $per_page, max( 0, ( (int) $page - 1 ) * (int) $per_page ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/** Esito => numero di righe. */
	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** Falliti dopo il momento indicato (timestamp), per l'avviso in bacheca. */
	public static function failed_since( $since ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s AND updated > %s', self::FAILED, gmdate( 'Y-m-d H:i:s', (int) $since ) ) ); // phpcs:ignore WordPress.DB
	}

	/** Pulizia giornaliera: via le righe vecchie e i dati personali rimasti in righe chiuse. */
	public static function cleanup() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		// I falliti tengono il payload 7 giorni per il pulsante Riprova, poi lo perdono.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET payload = NULL WHERE status = %s AND updated < %s", self::FAILED, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}
}
