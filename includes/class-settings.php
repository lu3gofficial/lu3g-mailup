<?php
/**
 * Dati salvati nel sito: credenziali dell'account MailUp, token di accesso ed elenco di liste, gruppi e campi.
 *
 * Il repository del plugin è pubblico, quindi nel codice non c'è nessuna chiave: tutto sta nel database del sito.
 * Client Secret e password sono cifrati con le chiavi di wp-config.php (AUTH_KEY, AUTH_SALT), così un dump del
 * database da solo non basta a leggerli.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Settings {

	const OPT_CREDENTIALS = 'lu3g_mailup_credentials';
	const OPT_TOKEN       = 'lu3g_mailup_token';
	const OPT_CATALOG     = 'lu3g_mailup_catalog';
	const OPT_LAST_ERROR  = 'lu3g_mailup_last_error';

	/** Campi cifrati. */
	const SECRET_KEYS = array( 'client_secret', 'password' );

	/* ------------------------------------------------------------------ credenziali */

	/** Credenziali in chiaro: client_id, client_secret, username, password. */
	public static function credentials() {
		$saved = get_option( self::OPT_CREDENTIALS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array( 'client_id', 'client_secret', 'username', 'password' ) as $key ) {
			$value       = isset( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
			$out[ $key ] = in_array( $key, self::SECRET_KEYS, true ) ? self::decrypt( $value ) : $value;
		}
		return $out;
	}

	public static function has_credentials() {
		$c = self::credentials();
		return '' !== $c['client_id'] && '' !== $c['client_secret'] && '' !== $c['username'] && '' !== $c['password'];
	}

	/** Salva le credenziali. Un segreto lasciato vuoto nel modulo resta quello già salvato. */
	public static function save_credentials( array $input ) {
		$current = self::credentials();
		$out     = array();
		foreach ( array( 'client_id', 'client_secret', 'username', 'password' ) as $key ) {
			$value = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			if ( in_array( $key, self::SECRET_KEYS, true ) ) {
				$value       = '' === $value ? $current[ $key ] : $value;
				$out[ $key ] = self::encrypt( $value );
			} else {
				$out[ $key ] = sanitize_text_field( $value );
			}
		}
		$changed = $out['client_id'] !== $current['client_id'] || $out['username'] !== $current['username']
			|| self::decrypt( $out['client_secret'] ) !== $current['client_secret'] || self::decrypt( $out['password'] ) !== $current['password'];
		update_option( self::OPT_CREDENTIALS, $out, false );
		if ( $changed ) {
			// Account diverso: i token e l'elenco di prima non valgono più.
			delete_option( self::OPT_TOKEN );
			delete_option( self::OPT_CATALOG );
		}
	}

	public static function forget_all() {
		foreach ( array( self::OPT_CREDENTIALS, self::OPT_TOKEN, self::OPT_CATALOG, self::OPT_LAST_ERROR, 'lu3g_mailup_last_sync' ) as $opt ) {
			delete_option( $opt );
		}
	}

	/* ------------------------------------------------------------------ token */

	/** array( access, refresh, expires ) oppure array vuoto. */
	public static function token() {
		$t = get_option( self::OPT_TOKEN, array() );
		if ( ! is_array( $t ) || empty( $t['access'] ) ) {
			return array();
		}
		return array(
			'access'  => self::decrypt( (string) $t['access'] ),
			'refresh' => self::decrypt( isset( $t['refresh'] ) ? (string) $t['refresh'] : '' ),
			'expires' => isset( $t['expires'] ) ? (int) $t['expires'] : 0,
		);
	}

	public static function save_token( $access, $refresh, $expires_in ) {
		update_option(
			self::OPT_TOKEN,
			array(
				'access'  => self::encrypt( (string) $access ),
				'refresh' => self::encrypt( (string) $refresh ),
				// un minuto di margine, così non si usa mai un token che scade durante la chiamata
				'expires' => time() + max( 60, (int) $expires_in ) - 60,
			),
			false
		);
	}

	public static function clear_token() {
		delete_option( self::OPT_TOKEN );
	}

	/* ------------------------------------------------------------------ liste, gruppi e campi */

	/**
	 * array(
	 *   'lists'  => array( array( 'id' => 1, 'name' => 'Newsletter', 'groups' => array( array( 'id' => 6, 'name' => 'Lead' ) ) ) ), // groups null = non ancora letti
	 *   'fields' => array( array( 'id' => 1, 'name' => 'nome' ) ),
	 *   'synced' => timestamp,
	 * )
	 */
	public static function catalog() {
		$c = get_option( self::OPT_CATALOG, array() );
		return is_array( $c ) ? wp_parse_args( $c, array( 'lists' => array(), 'fields' => array(), 'synced' => 0 ) ) : array( 'lists' => array(), 'fields' => array(), 'synced' => 0 );
	}

	public static function save_catalog( array $lists, array $fields ) {
		update_option( self::OPT_CATALOG, array( 'lists' => $lists, 'fields' => $fields, 'synced' => time() ), false );
	}

	/** Salva i gruppi di una lista già nell'elenco. False se la lista non c'è. */
	public static function set_groups( $list_id, array $groups ) {
		$catalog = self::catalog();
		foreach ( $catalog['lists'] as $i => $list ) {
			if ( (int) $list['id'] === (int) $list_id ) {
				$catalog['lists'][ $i ]['groups'] = $groups;
				update_option( self::OPT_CATALOG, $catalog, false );
				return true;
			}
		}
		return false;
	}

	/** Id delle liste di cui non sono ancora stati letti i gruppi. */
	public static function lists_missing_groups() {
		$out = array();
		foreach ( self::catalog()['lists'] as $list ) {
			if ( ! is_array( $list['groups'] ) ) {
				$out[] = (int) $list['id'];
			}
		}
		return $out;
	}

	/** id lista => nome. */
	public static function list_options() {
		$out = array();
		foreach ( self::catalog()['lists'] as $list ) {
			$out[ (string) $list['id'] ] = $list['name'] . ' (#' . $list['id'] . ')';
		}
		return $out;
	}

	/** id lista => ( id gruppo => nome ), in ordine alfabetico. */
	public static function groups_by_list() {
		$out = array();
		foreach ( self::catalog()['lists'] as $list ) {
			$groups = array();
			foreach ( (array) $list['groups'] as $group ) {
				$groups[ (string) $group['id'] ] = $group['name'] . ' (#' . $group['id'] . ')';
			}
			natcasesort( $groups );
			$out[ (string) $list['id'] ] = $groups;
		}
		return $out;
	}

	/** id lista a cui appartiene il gruppo, 0 se non si sa. */
	public static function list_of_group( $group_id ) {
		foreach ( self::catalog()['lists'] as $list ) {
			foreach ( (array) $list['groups'] as $group ) {
				if ( (int) $group['id'] === (int) $group_id ) {
					return (int) $list['id'];
				}
			}
		}
		return 0;
	}

	/** id campo => nome. */
	public static function field_options() {
		$out = array();
		foreach ( self::catalog()['fields'] as $field ) {
			$out[ (string) $field['id'] ] = $field['name'] . ' (#' . $field['id'] . ')';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ ultimo errore */

	public static function set_last_error( $message, array $context = array() ) {
		update_option(
			self::OPT_LAST_ERROR,
			array(
				'time'    => time(),
				'message' => (string) $message,
				'form'    => isset( $context['form'] ) ? (string) $context['form'] : '',
				'email'   => isset( $context['email'] ) ? self::mask_email( (string) $context['email'] ) : '',
			),
			false
		);
	}

	public static function last_error() {
		$e = get_option( self::OPT_LAST_ERROR, array() );
		return is_array( $e ) ? $e : array();
	}

	/** mario.rossi@dominio.it → ma***@dominio.it */
	public static function mask_email( $email ) {
		$at = strpos( $email, '@' );
		if ( false === $at ) {
			return '***';
		}
		return substr( $email, 0, min( 2, $at ) ) . '***' . substr( $email, $at );
	}

	/* ------------------------------------------------------------------ cifratura */

	private static function key() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
		if ( '' === $material ) {
			$material = wp_salt( 'auth' );
		}
		return hash( 'sha256', 'lu3g-mailup|' . $material, true );
	}

	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $plain;
		}
		$mac = hash_hmac( 'sha256', $iv . $cipher, self::key(), true );
		return 'enc1:' . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc1:' ) ) {
			return $stored; // vuoto, o salvato senza openssl
		}
		$raw = base64_decode( substr( $stored, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) < 49 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, self::key(), true ), $mac ) ) {
			return ''; // chiavi di wp-config cambiate: le credenziali vanno reinserite
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
