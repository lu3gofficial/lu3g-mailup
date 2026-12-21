<?php
/**
 * Client dell'API REST di MailUp.
 *
 * Autenticazione OAuth 2, flusso "password": Client ID e Client Secret (Impostazioni account → Developer's corner →
 * API Keys) più utente e password dell'account. Il token dura circa un'ora; si rinnova con il refresh token e, se anche
 * quello non vale più, si richiede con utente e password.
 *
 * Documentazione: https://help.mailup.com/wiki/spaces/mailupapi/pages/36341777/Authenticating+with+OAuth+v2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Api {

	const TOKEN_URL = 'https://services.mailup.com/Authorization/OAuth/Token';
	const BASE_URL  = 'https://services.mailup.com/API/v1.1/Rest/ConsoleService.svc';
	const PAGE_SIZE = 100;
	const MAX_PAGES = 50;

	/* ------------------------------------------------------------------ token */

	/** Token valido, rinnovato se serve. */
	private static function access_token( $force_new = false ) {
		$t = LU3G_MU_Settings::token();
		if ( ! $force_new && $t && $t['expires'] > time() ) {
			return $t['access'];
		}
		if ( ! LU3G_MU_Settings::has_credentials() ) {
			return new WP_Error( 'lu3g_mu_no_credentials', 'Credenziali MailUp mancanti: inseriscile in Impostazioni → LU3G MailUp.' );
		}
		if ( $t && '' !== $t['refresh'] ) {
			$new = self::request_token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh'] ) );
			if ( ! is_wp_error( $new ) ) {
				return $new;
			}
		}
		$c = LU3G_MU_Settings::credentials();
		return self::request_token( array( 'grant_type' => 'password', 'username' => $c['username'], 'password' => $c['password'] ) );
	}

	private static function request_token( array $body ) {
		$c = LU3G_MU_Settings::credentials();
		$body['client_id']     = $c['client_id'];
		$body['client_secret'] = $c['client_secret'];

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $c['client_id'] . ':' . $c['client_secret'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					'Accept'        => 'application/json',
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'lu3g_mu_http', 'MailUp non raggiungibile: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code >= 500 || 429 === $code ) {
			return new WP_Error( 'lu3g_mu_api', 'MailUp temporaneamente non disponibile (HTTP ' . $code . ') durante l\'accesso.', array( 'status' => $code ) );
		}
		if ( 200 !== $code || empty( $data['access_token'] ) ) {
			LU3G_MU_Settings::clear_token();
			$detail = is_array( $data ) ? ( $data['error_description'] ?? ( $data['error'] ?? '' ) ) : '';
			return new WP_Error( 'lu3g_mu_auth', 'MailUp ha rifiutato le credenziali (HTTP ' . $code . ( $detail ? ': ' . $detail : '' ) . '). Controlla Client ID, Client Secret, utente e password.' );
		}
		LU3G_MU_Settings::save_token( $data['access_token'], $data['refresh_token'] ?? '', $data['expires_in'] ?? 3600 );
		return (string) $data['access_token'];
	}

	/* ------------------------------------------------------------------ chiamate */

	/**
	 * Chiamata all'API Console. $path comincia con "/Console/...". Restituisce il JSON decodificato o WP_Error.
	 * Se il token è scaduto prima del previsto (401) lo rinnova e riprova una volta.
	 */
	public static function call( $method, $path, $body = null, array $query = array(), $retry = true ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$url  = self::BASE_URL . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$args = array(
			'method'  => $method,
			'timeout' => 10,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'lu3g_mu_http', 'MailUp non raggiungibile: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code && $retry ) {
			LU3G_MU_Settings::clear_token();
			return self::call( $method, $path, $body, $query, false );
		}
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( $code < 200 || $code >= 300 ) {
			$detail = is_array( $data ) ? ( $data['ErrorDescription'] ?? ( $data['Message'] ?? '' ) ) : wp_strip_all_tags( (string) $raw );
			return new WP_Error( 'lu3g_mu_api', 'MailUp ha risposto con un errore (HTTP ' . $code . ( $detail ? ': ' . substr( $detail, 0, 300 ) : '' ) . ').', array( 'status' => $code ) );
		}
		return null === $data ? $raw : $data;
	}

	/** Tutte le voci di un elenco a pagine di MailUp ("Items"). */
	private static function all_items( $path ) {
		$items = array();
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$data = self::call( 'GET', $path, null, array( 'pageNumber' => $page, 'pageSize' => self::PAGE_SIZE ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! is_array( $data ) || ! array_key_exists( 'Items', $data ) || ! is_array( $data['Items'] ) ) {
				// Risposta inattesa (non JSON, o senza "Items"): meglio un errore chiaro che un elenco vuoto.
				$snippet = is_array( $data ) ? wp_json_encode( $data ) : (string) $data;
				return new WP_Error( 'lu3g_mu_format', 'Risposta inattesa da MailUp per ' . $path . ': ' . substr( wp_strip_all_tags( $snippet ), 0, 300 ) );
			}
			$chunk = $data['Items'];
			$items = array_merge( $items, $chunk );
			$total = isset( $data['TotalElementsCount'] ) ? (int) $data['TotalElementsCount'] : 0;
			if ( count( $chunk ) < self::PAGE_SIZE || ( $total && count( $items ) >= $total ) ) {
				break;
			}
		}
		return $items;
	}

	/** Valore di una chiave senza badare a maiuscole e minuscole (MailUp usa sia "IdList" sia "idList"). */
	private static function pick( array $item, array $keys ) {
		$lower = array_change_key_case( $item, CASE_LOWER );
		foreach ( $keys as $key ) {
			if ( isset( $lower[ strtolower( $key ) ] ) && '' !== $lower[ strtolower( $key ) ] ) {
				return $lower[ strtolower( $key ) ];
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ elenco dell'account */

	/**
	 * Primo passo della lettura dell'account: liste e campi (poche chiamate). I gruppi si leggono dopo, una lista per
	 * richiesta (sync_groups), così su account con tante liste nessuna richiesta dura abbastanza da far scattare il
	 * limite di tempo del server. Restituisce array( liste, campi ) contati, oppure WP_Error.
	 */
	public static function sync_lists_and_fields() {
		$raw_lists = self::all_items( '/Console/User/Lists' );
		if ( is_wp_error( $raw_lists ) ) {
			return $raw_lists;
		}
		$lists = array();
		foreach ( $raw_lists as $item ) {
			$id = (int) self::pick( $item, array( 'IdList', 'idList', 'Id' ) );
			if ( $id ) {
				$lists[] = array(
					'id'     => $id,
					'name'   => sanitize_text_field( (string) self::pick( $item, array( 'Name' ) ) ),
					'groups' => null, // da leggere con sync_groups()
				);
			}
		}

		$raw_fields = self::all_items( '/Console/Recipient/DynamicFields' );
		if ( is_wp_error( $raw_fields ) ) {
			return $raw_fields;
		}
		$fields = array();
		foreach ( $raw_fields as $f ) {
			$fid = (int) self::pick( $f, array( 'Id' ) );
			if ( $fid ) {
				$fields[] = array( 'id' => $fid, 'name' => sanitize_text_field( (string) self::pick( $f, array( 'Description', 'Name' ) ) ) );
			}
		}

		LU3G_MU_Settings::save_catalog( $lists, $fields );
		return array( count( $lists ), count( $fields ) );
	}

	/** Secondo passo: i gruppi di una lista. Restituisce il numero di gruppi oppure WP_Error. */
	public static function sync_groups( $list_id ) {
		$raw = self::all_items( '/Console/List/' . (int) $list_id . '/Groups' );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$groups = array();
		foreach ( $raw as $g ) {
			$gid = (int) self::pick( $g, array( 'idGroup', 'IdGroup', 'Id' ) );
			if ( $gid ) {
				$groups[] = array( 'id' => $gid, 'name' => sanitize_text_field( (string) self::pick( $g, array( 'Name' ) ) ) );
			}
		}
		if ( ! LU3G_MU_Settings::set_groups( $list_id, $groups ) ) {
			return new WP_Error( 'lu3g_mu_no_list', 'La lista #' . (int) $list_id . ' non è più nell\'elenco: premi di nuovo "Aggiorna liste".' );
		}
		return count( $groups );
	}

	/**
	 * Errore passeggero, che vale la pena riprovare più tardi: rete, MailUp lento o non disponibile (5xx),
	 * troppe richieste (429). Credenziali sbagliate, lista inesistente o dati rifiutati (4xx) non si risolvono da soli.
	 */
	public static function is_temporary( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		if ( 'lu3g_mu_http' === $error->get_error_code() ) {
			return true;
		}
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		return $status >= 500 || 429 === $status || 408 === $status;
	}

	/* ------------------------------------------------------------------ iscrizione */

	/**
	 * Iscrive (o aggiorna) un contatto. Con un gruppo usa la chiamata del gruppo, che iscrive anche alla sua lista.
	 *
	 * @param int   $list_id  lista (usata se non c'è un gruppo)
	 * @param int   $group_id gruppo, 0 per nessuno
	 * @param array $contact  array( 'email' => ..., 'name' => ..., 'fields' => array( id campo => valore ) )
	 * @param bool  $confirm  double opt-in: MailUp manda l'email di conferma e il contatto resta "in attesa"
	 * @return int|WP_Error   id del contatto in MailUp
	 */
	public static function subscribe( $list_id, $group_id, array $contact, $confirm ) {
		$fields = array();
		foreach ( (array) ( $contact['fields'] ?? array() ) as $id => $value ) {
			$fields[] = array( 'Id' => (int) $id, 'Value' => (string) $value );
		}
		$body = array(
			'Email'  => (string) $contact['email'],
			'Name'   => (string) ( $contact['name'] ?? '' ),
			'Fields' => $fields,
		);
		$path = $group_id ? '/Console/Group/' . (int) $group_id . '/Recipient' : '/Console/List/' . (int) $list_id . '/Recipient';
		$data = self::call( 'POST', $path, $body, array( 'ConfirmEmail' => $confirm ? 'true' : 'false' ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return is_numeric( $data ) ? (int) $data : 0;
	}
}
