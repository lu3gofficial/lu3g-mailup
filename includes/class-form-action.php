<?php
/**
 * Azione "MailUp" dei form di Elementor Pro (Azioni dopo l'invio).
 *
 * Caricata solo dall'hook elementor_pro/forms/actions/register, quando la classe base di Elementor Pro esiste già.
 * Documentazione: https://developers.elementor.com/docs/form-actions/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Repeater;
use ElementorPro\Modules\Forms\Classes\Action_Base;

class LU3G_MailUp_Form_Action extends Action_Base {

	public function get_name() {
		return 'lu3g_mailup';
	}

	public function get_label() {
		return 'MailUp';
	}

	/**
	 * Pannello "MailUp" nelle impostazioni del form.
	 *
	 * @param \ElementorPro\Modules\Forms\Widgets\Form $widget
	 */
	public function register_settings_section( $widget ) {
		$widget->start_controls_section(
			'section_lu3g_mailup',
			array(
				'label'     => 'MailUp',
				'condition' => array( 'submit_actions' => $this->get_name() ),
			)
		);

		$lists  = LU3G_MU_Settings::list_options();
		$fields = LU3G_MU_Settings::field_options();

		if ( ! $lists ) {
			$widget->add_control(
				'lu3g_mu_notice',
				array(
					'type'            => Controls_Manager::RAW_HTML,
					'raw'             => 'Nessuna lista caricata. Collega l\'account in <a href="' . esc_url( admin_url( 'options-general.php?page=lu3g-mailup' ) ) . '" target="_blank">Impostazioni → LU3G MailUp</a> e premi "Prova connessione e aggiorna liste", poi ricarica l\'editor.',
					'content_classes' => 'elementor-panel-alert elementor-panel-alert-warning',
				)
			);
		}

		$widget->add_control(
			'lu3g_mu_list',
			array(
				'label'   => 'Lista',
				'type'    => Controls_Manager::SELECT,
				'options' => array( '' => '— scegli —' ) + $lists,
				'default' => '',
			)
		);

		// Un menu Gruppo per ogni lista, visibile solo quando quella lista è scelta: così si vedono solo i suoi gruppi.
		foreach ( LU3G_MU_Settings::groups_by_list() as $list_id => $list_groups ) {
			$widget->add_control(
				'lu3g_mu_group_' . $list_id,
				array(
					'label'       => 'Gruppo',
					'type'        => Controls_Manager::SELECT,
					'options'     => array( '' => 'Nessun gruppo' ) + $list_groups,
					'default'     => '',
					'description' => 'Facoltativo. ' . count( $list_groups ) . ' gruppi in questa lista.',
					'condition'   => array( 'lu3g_mu_list' => (string) $list_id ),
				)
			);
		}

		$widget->add_control(
			'lu3g_mu_confirm',
			array(
				'label'       => 'Double opt-in',
				'type'        => Controls_Manager::SWITCHER,
				'default'     => 'yes',
				'description' => 'MailUp invia l\'email di conferma e il contatto resta "in attesa" finché non conferma.',
			)
		);

		$widget->add_control(
			'lu3g_mu_heading_fields',
			array(
				'label'     => 'Campi',
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$widget->add_control(
			'lu3g_mu_email_field',
			array(
				'label'       => 'ID campo email',
				'type'        => Controls_Manager::TEXT,
				'default'     => 'email',
				'description' => 'L\'ID del campo email del form (scheda Avanzate del campo).',
			)
		);

		$widget->add_control(
			'lu3g_mu_name_field',
			array(
				'label'       => 'ID campo nome contatto',
				'type'        => Controls_Manager::TEXT,
				'default'     => 'name',
				'description' => 'Facoltativo: va nel nome del contatto in MailUp.',
			)
		);

		$repeater = new Repeater();
		$repeater->add_control(
			'mailup_field',
			array(
				'label'   => 'Campo MailUp',
				'type'    => Controls_Manager::SELECT,
				'options' => array( '' => '— scegli —' ) + $fields,
				'default' => '',
			)
		);
		$repeater->add_control(
			'form_field',
			array(
				'label' => 'ID campo del form',
				'type'  => Controls_Manager::TEXT,
			)
		);
		$widget->add_control(
			'lu3g_mu_fields',
			array(
				'label'         => 'Altri campi',
				'type'          => Controls_Manager::REPEATER,
				'fields'        => $repeater->get_controls(),
				'title_field'   => '{{{ form_field }}}',
				'prevent_empty' => false,
				'default'       => array(),
			)
		);

		$widget->add_control(
			'lu3g_mu_heading_consent',
			array(
				'label'     => 'Consenso marketing',
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$widget->add_control(
			'lu3g_mu_require_consent',
			array(
				'label'   => 'Iscrivi solo con consenso',
				'type'    => Controls_Manager::SWITCHER,
				'default' => 'yes',
			)
		);

		$widget->add_control(
			'lu3g_mu_consent_field',
			array(
				'label'       => 'ID campo consenso',
				'type'        => Controls_Manager::TEXT,
				'default'     => '',
				'description' => 'Casella "Desidero ricevere comunicazioni commerciali" (campo Accettazione). Se non è spuntata il contatto non va a MailUp.',
				'condition'   => array( 'lu3g_mu_require_consent' => 'yes' ),
			)
		);

		$widget->end_controls_section();
	}

	/**
	 * Dopo l'invio. Un problema con MailUp non blocca mai il form: si registra l'errore e, solo agli amministratori
	 * collegati, Elementor lo mostra sotto il form.
	 *
	 * @param \ElementorPro\Modules\Forms\Classes\Form_Record  $record
	 * @param \ElementorPro\Modules\Forms\Classes\Ajax_Handler $ajax_handler
	 */
	public function run( $record, $ajax_handler ) {
		$settings = (array) $record->get( 'form_settings' );
		$values   = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
			$values[ $id ] = isset( $field['raw_value'] ) ? $field['raw_value'] : ( $field['value'] ?? '' );
		}

		$plan = LU3G_MU_Subscriber::plan( $settings, $values );
		$form = isset( $settings['form_name'] ) ? (string) $settings['form_name'] : '';

		if ( 'skip' === $plan['action'] ) {
			return;
		}
		if ( 'error' === $plan['action'] ) {
			$this->fail( $ajax_handler, $plan['message'], array( 'form' => $form ) );
			return;
		}

		$result = LU3G_MU_Api::subscribe( $plan['list'], $plan['group'], $plan['contact'], $plan['confirm'] );
		if ( is_wp_error( $result ) ) {
			$this->fail( $ajax_handler, $result->get_error_message(), array( 'form' => $form, 'email' => $plan['contact']['email'] ) );
		}
	}

	private function fail( $ajax_handler, $message, array $context ) {
		LU3G_MU_Settings::set_last_error( $message, $context );
		if ( current_user_can( 'manage_options' ) && method_exists( $ajax_handler, 'add_admin_error_message' ) ) {
			$ajax_handler->add_admin_error_message( 'MailUp: ' . $message );
		}
	}

	/** Liste e gruppi sono dell'account di questo sito: non si portano in un altro sito con l'esportazione. */
	public function on_export( $element ) {
		foreach ( array_keys( (array) ( $element['settings'] ?? array() ) ) as $key ) {
			if ( 'lu3g_mu_list' === $key || 'lu3g_mu_fields' === $key || 0 === strpos( $key, 'lu3g_mu_group_' ) ) {
				unset( $element['settings'][ $key ] );
			}
		}
		return $element;
	}
}
