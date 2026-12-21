<?php
/**
 * Dall'invio di un form alla richiesta per MailUp: legge le impostazioni dell'azione, controlla consenso ed email e
 * prepara il contatto. Non dipende da Elementor, così si può provare anche da solo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Subscriber {

	/**
	 * Decide cosa fare con un invio.
	 *
	 * @param array $settings impostazioni dell'azione (chiavi lu3g_mu_*)
	 * @param array $values   id campo del form => valore inviato
	 * @return array array( 'action' => 'subscribe'|'skip'|'error', 'message' => ..., e per subscribe: list, group, confirm, contact )
	 */
	public static function plan( array $settings, array $values ) {
		$get = function ( $key, $default = '' ) use ( $settings ) {
			return isset( $settings[ $key ] ) && '' !== $settings[ $key ] ? $settings[ $key ] : $default;
		};
		// Interruttori di Elementor: "yes" se acceso, "" se spento. Il valore predefinito vale solo se manca la chiave.
		$on = function ( $key, $default ) use ( $settings ) {
			return array_key_exists( $key, $settings ) ? 'yes' === $settings[ $key ] : $default;
		};

		// 1. consenso
		$require_consent = $on( 'lu3g_mu_require_consent', true );
		$consent_field   = trim( (string) $get( 'lu3g_mu_consent_field' ) );
		if ( $require_consent ) {
			if ( '' === $consent_field ) {
				return array( 'action' => 'error', 'message' => 'Manca il campo consenso nelle impostazioni dell\'azione MailUp: nessuna iscrizione.' );
			}
			if ( ! self::is_consent( $values[ $consent_field ] ?? '' ) ) {
				return array( 'action' => 'skip', 'message' => 'Consenso marketing non dato: contatto non inviato a MailUp.' );
			}
		}

		// 2. email
		$email_field = trim( (string) $get( 'lu3g_mu_email_field', 'email' ) );
		$email       = trim( (string) ( $values[ $email_field ] ?? '' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array( 'action' => 'error', 'message' => 'Email mancante o non valida nel campo "' . $email_field . '": nessuna iscrizione.' );
		}

		// 3. lista e gruppo
		$list  = (int) $get( 'lu3g_mu_list', 0 );
		$group = (int) $get( 'lu3g_mu_group_' . $list, 0 ); // il menu Gruppo della lista scelta
		if ( ! $list ) {
			return array( 'action' => 'error', 'message' => 'Nessuna lista MailUp scelta nell\'azione del form.' );
		}
		if ( $group && $list ) {
			$owner = LU3G_MU_Settings::list_of_group( $group );
			if ( $owner && $owner !== $list ) {
				return array( 'action' => 'error', 'message' => 'Il gruppo #' . $group . ' non appartiene alla lista #' . $list . ': scegli un gruppo della lista.' );
			}
		}

		// 4. campi
		$name_field = trim( (string) $get( 'lu3g_mu_name_field' ) );
		$fields     = array();
		$map        = isset( $settings['lu3g_mu_fields'] ) && is_array( $settings['lu3g_mu_fields'] ) ? $settings['lu3g_mu_fields'] : array();
		foreach ( $map as $row ) {
			$mailup_id  = isset( $row['mailup_field'] ) ? (int) $row['mailup_field'] : 0;
			$form_field = isset( $row['form_field'] ) ? trim( (string) $row['form_field'] ) : '';
			if ( $mailup_id && '' !== $form_field && isset( $values[ $form_field ] ) ) {
				$fields[ $mailup_id ] = self::flatten( $values[ $form_field ] );
			}
		}

		return array(
			'action'  => 'subscribe',
			'message' => '',
			'list'    => $list,
			'group'   => $group,
			'confirm' => $on( 'lu3g_mu_confirm', true ),
			'contact' => array(
				'email'  => $email,
				'name'   => '' !== $name_field ? self::flatten( $values[ $name_field ] ?? '' ) : '',
				'fields' => $fields,
			),
		);
	}

	/** Casella di accettazione spuntata: Elementor invia "on"; una casella di spunta invia la sua etichetta. */
	public static function is_consent( $value ) {
		$value = strtolower( trim( self::flatten( $value ) ) );
		return '' !== $value && ! in_array( $value, array( '0', 'no', 'off', 'false' ), true );
	}

	private static function flatten( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		return sanitize_text_field( (string) $value );
	}
}
