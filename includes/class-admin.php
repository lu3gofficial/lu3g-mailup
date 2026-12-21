<?php
/**
 * Bacheca: Impostazioni → LU3G MailUp (credenziali, prova connessione, liste e gruppi) e avviso se manca Elementor Pro.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Admin {

	const PAGE = 'lu3g-mailup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_lu3g_mu_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_lu3g_mu_sync', array( __CLASS__, 'handle_sync' ) );
		add_action( 'admin_post_lu3g_mu_forget', array( __CLASS__, 'handle_forget' ) );
		add_action( 'wp_ajax_lu3g_mu_sync_groups', array( __CLASS__, 'ajax_sync_groups' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LU3G_MU_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_options_page( 'LU3G MailUp', 'LU3G MailUp', 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Impostazioni</a>' );
		return $links;
	}

	private static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'options-general.php?page=' . self::PAGE ) );
	}

	/** Avviso in bacheca se Elementor Pro non è attivo. */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			echo '<div class="notice notice-warning"><p><strong>LU3G MailUp</strong> funziona solo con <strong>Elementor Pro</strong> attivo: senza, l\'azione MailUp non compare nei form.</p></div>';
		}
	}

	/* ------------------------------------------------------------------ azioni */

	private static function check( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Permesso negato.' );
		}
		check_admin_referer( $action );
	}

	public static function handle_save() {
		self::check( 'lu3g_mu_save' );
		$input = isset( $_POST['lu3g_mu'] ) && is_array( $_POST['lu3g_mu'] ) ? wp_unslash( $_POST['lu3g_mu'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		LU3G_MU_Settings::save_credentials( $input );
		if ( ! empty( $_POST['sync'] ) ) {
			self::sync_and_redirect();
		}
		wp_safe_redirect( self::url( array( 'lu3g_mu' => 'saved' ) ) );
		exit;
	}

	public static function handle_sync() {
		self::check( 'lu3g_mu_sync' );
		self::sync_and_redirect();
	}

	/**
	 * Primo passo: liste e campi, in una richiesta breve. I gruppi li legge poi la pagina, una lista alla volta
	 * (ajax_sync_groups), così nessuna richiesta supera il limite di tempo del server.
	 */
	private static function sync_and_redirect() {
		LU3G_MU_Settings::clear_token(); // la prova parte sempre da un login nuovo
		$result = LU3G_MU_Api::sync_lists_and_fields();
		if ( is_wp_error( $result ) ) {
			self::record_sync( 'error', $result->get_error_message() );
		} else {
			list( $lists, $fields ) = $result;
			if ( 0 === $lists ) {
				self::record_sync( 'error', 'Connessione riuscita, ma MailUp non ha restituito nessuna lista. Di solito l\'utente usato per l\'API non ha accesso alle liste: in MailUp dagli i permessi sulle liste (o usa l\'utente amministratore) e riprova.' );
			} else {
				self::record_sync( 'success', sprintf( 'Connessione riuscita: %d liste e %d campi letti.', $lists, $fields ) );
			}
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function record_sync( $type, $message ) {
		set_transient( 'lu3g_mu_flash', array( $type, $message ), 60 );
		update_option( 'lu3g_mailup_last_sync', array( 'time' => time(), 'type' => $type, 'message' => $message ), false );
	}

	/** Secondo passo, chiamato dalla pagina: i gruppi di una lista. */
	public static function ajax_sync_groups() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'lu3g_mu_groups', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Permesso negato: ricarica la pagina.' ), 403 );
		}
		$list_id = isset( $_POST['list'] ) ? absint( $_POST['list'] ) : 0;
		$count   = LU3G_MU_Api::sync_groups( $list_id );
		if ( is_wp_error( $count ) ) {
			$message = 'Gruppi della lista #' . $list_id . ': ' . $count->get_error_message();
			update_option( 'lu3g_mailup_last_sync', array( 'time' => time(), 'type' => 'error', 'message' => $message ), false );
			wp_send_json_error( array( 'message' => $message ) );
		}
		if ( ! LU3G_MU_Settings::lists_missing_groups() ) {
			$catalog = LU3G_MU_Settings::catalog();
			$groups  = 0;
			foreach ( $catalog['lists'] as $list ) {
				$groups += count( (array) $list['groups'] );
			}
			update_option( 'lu3g_mailup_last_sync', array( 'time' => time(), 'type' => 'success', 'message' => sprintf( 'Connessione riuscita: %d liste, %d gruppi e %d campi caricati.', count( $catalog['lists'] ), $groups, count( $catalog['fields'] ) ) ), false );
		}
		wp_send_json_success( array( 'groups' => $count ) );
	}

	public static function handle_forget() {
		self::check( 'lu3g_mu_forget' );
		LU3G_MU_Settings::forget_all();
		set_transient( 'lu3g_mu_flash', array( 'success', 'Account scollegato: credenziali, token e liste cancellati da questo sito.' ), 60 );
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ------------------------------------------------------------------ pagina */

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c       = LU3G_MU_Settings::credentials();
		$catalog = LU3G_MU_Settings::catalog();
		$error   = LU3G_MU_Settings::last_error();
		$flash   = get_transient( 'lu3g_mu_flash' );
		delete_transient( 'lu3g_mu_flash' );
		$post    = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1>LU3G MailUp</h1>
			<p>Collega l'account MailUp del cliente. Poi, in ogni form di Elementor, aggiungi <strong>MailUp</strong> in <em>Azioni dopo l'invio</em>.</p>

			<?php if ( is_array( $flash ) ) : ?>
				<div class="notice notice-<?php echo 'error' === $flash[0] ? 'error' : 'success'; ?>"><p><?php echo esc_html( $flash[1] ); ?></p></div>
			<?php elseif ( isset( $_GET['lu3g_mu'] ) && 'saved' === $_GET['lu3g_mu'] ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success"><p>Impostazioni salvate.</p></div>
			<?php endif; ?>

			<h2>Account</h2>
			<p>Client ID e Client Secret si creano nella console MailUp in <em>Impostazioni → Impostazioni account → Developer's corner → API Keys</em>. Utente e password sono quelli con cui si entra in MailUp: meglio un utente dedicato all'API.</p>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="lu3g_mu_save">
				<?php wp_nonce_field( 'lu3g_mu_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="lu3g-mu-client-id">Client ID</label></th>
						<td><input type="text" class="regular-text" id="lu3g-mu-client-id" name="lu3g_mu[client_id]" value="<?php echo esc_attr( $c['client_id'] ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="lu3g-mu-client-secret">Client Secret</label></th>
						<td><input type="password" class="regular-text" id="lu3g-mu-client-secret" name="lu3g_mu[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo '' !== $c['client_secret'] ? esc_attr( 'salvato: lascia vuoto per non cambiarlo' ) : ''; ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="lu3g-mu-username">Utente MailUp</label></th>
						<td><input type="text" class="regular-text" id="lu3g-mu-username" name="lu3g_mu[username]" value="<?php echo esc_attr( $c['username'] ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="lu3g-mu-password">Password</label></th>
						<td><input type="password" class="regular-text" id="lu3g-mu-password" name="lu3g_mu[password]" value="" autocomplete="new-password" placeholder="<?php echo '' !== $c['password'] ? esc_attr( 'salvata: lascia vuoto per non cambiarla' ) : ''; ?>"></td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary" name="sync" value="1">Salva e prova connessione</button>
					<button type="submit" class="button">Salva soltanto</button>
				</p>
			</form>

			<h2>Liste e gruppi</h2>
			<?php
			$last_sync = get_option( 'lu3g_mailup_last_sync', array() );
			if ( is_array( $last_sync ) && ! empty( $last_sync['time'] ) ) :
				?>
				<p><strong>Ultima prova di connessione:</strong> <?php echo esc_html( wp_date( 'j F Y, H:i', (int) $last_sync['time'] ) ); ?> —
					<span style="color:<?php echo 'error' === $last_sync['type'] ? '#b32d2e' : '#00a32a'; ?>"><?php echo esc_html( $last_sync['message'] ); ?></span></p>
			<?php else : ?>
				<p><strong>Ultima prova di connessione:</strong> mai eseguita su questo sito.</p>
			<?php endif; ?>
			<?php if ( $catalog['lists'] ) : ?>
				<p>Aggiornati il <?php echo esc_html( wp_date( 'j F Y, H:i', (int) $catalog['synced'] ) ); ?>. Dopo aver creato liste, gruppi o campi in MailUp premi "Aggiorna liste" e ricarica l'editor di Elementor.</p>
				<style>
					.lu3g-mu-lists { width: 100%; max-width: 900px; table-layout: fixed; }
					.lu3g-mu-lists col.lu3g-mu-col-list { width: 40%; }
					.lu3g-mu-lists col.lu3g-mu-col-groups { width: 60%; }
					.lu3g-mu-lists td { vertical-align: top; overflow-wrap: anywhere; }
					.lu3g-mu-lists details summary { display: block; cursor: pointer; font-weight: 600; padding: 2px 0; }
					.lu3g-mu-lists details summary::-webkit-details-marker { display: none; }
					.lu3g-mu-lists details summary::before { content: "\25B8"; display: inline-block; width: 1.2em; }
					.lu3g-mu-lists details[open] summary::before { content: "\25BE"; }
					.lu3g-mu-lists details p { margin: 6px 0 0 1.2em; }
				</style>
				<table class="widefat striped lu3g-mu-lists">
					<colgroup><col class="lu3g-mu-col-list"><col class="lu3g-mu-col-groups"></colgroup>
					<thead><tr><th>Lista</th><th>Gruppi</th></tr></thead>
					<tbody>
					<?php foreach ( $catalog['lists'] as $list ) : ?>
						<tr>
							<td><?php echo esc_html( $list['name'] ); ?> <code>#<?php echo (int) $list['id']; ?></code></td>
							<td>
								<?php
								if ( ! is_array( $list['groups'] ) ) {
									echo '<em class="lu3g-mu-pending" data-list="' . (int) $list['id'] . '">da leggere…</em>';
								} else {
									$names = array();
									foreach ( $list['groups'] as $group ) {
										$names[] = esc_html( $group['name'] ) . ' <code>#' . (int) $group['id'] . '</code>';
									}
									if ( $names ) {
										echo '<details><summary>' . count( $names ) . ' gruppi</summary><p>' . implode( '<br>', $names ) . '</p></details>'; // phpcs:ignore WordPress.Security.EscapeOutput
									} else {
										echo '—';
									}
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><?php echo (int) count( $catalog['fields'] ); ?> campi del contatto disponibili per la mappatura.</p>
				<?php $missing = LU3G_MU_Settings::lists_missing_groups(); ?>
				<?php if ( $missing ) : ?>
					<p id="lu3g-mu-progress"><strong>Lettura dei gruppi: 0 di <?php echo (int) count( $missing ); ?> liste…</strong> Lascia aperta la pagina.</p>
					<script>
					( function () {
						var ids = <?php echo wp_json_encode( array_values( $missing ) ); ?>;
						var nonce = <?php echo wp_json_encode( wp_create_nonce( 'lu3g_mu_groups' ) ); ?>;
						var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
						var progress = document.getElementById( 'lu3g-mu-progress' );
						var done = 0;
						function show( text, error ) {
							progress.textContent = text;
							progress.style.color = error ? '#b32d2e' : '';
							progress.style.fontWeight = '600';
						}
						function next() {
							if ( done >= ids.length ) {
								show( 'Gruppi letti per tutte le ' + ids.length + ' liste. Ricarico la pagina…' );
								window.location.reload();
								return;
							}
							var body = new FormData();
							body.append( 'action', 'lu3g_mu_sync_groups' );
							body.append( 'nonce', nonce );
							body.append( 'list', ids[ done ] );
							fetch( ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
								.then( function ( r ) {
									return r.json().catch( function () { throw new Error( 'risposta non valida dal server (HTTP ' + r.status + ')' ); } );
								} )
								.then( function ( json ) {
									if ( ! json || ! json.success ) {
										throw new Error( json && json.data && json.data.message ? json.data.message : 'errore sconosciuto' );
									}
									var cell = document.querySelector( '.lu3g-mu-pending[data-list="' + ids[ done ] + '"]' );
									if ( cell ) { cell.textContent = json.data.groups + ' gruppi'; }
									done++;
									show( 'Lettura dei gruppi: ' + done + ' di ' + ids.length + ' liste… Lascia aperta la pagina.' );
									next();
								} )
								.catch( function ( e ) {
									show( 'Lettura dei gruppi interrotta: ' + e.message + ' Ricarica la pagina per riprendere da dove si è fermata.', true );
								} );
						}
						next();
					} )();
					</script>
				<?php endif; ?>
			<?php else : ?>
				<p>Nessuna lista caricata: salva le credenziali e prova la connessione.</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="lu3g_mu_sync">
				<?php wp_nonce_field( 'lu3g_mu_sync' ); ?>
				<button type="submit" class="button" <?php disabled( ! LU3G_MU_Settings::has_credentials() ); ?>>Aggiorna liste</button>
			</form>
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline-block" onsubmit="return confirm('Scollegare l\'account MailUp da questo sito?');">
				<input type="hidden" name="action" value="lu3g_mu_forget">
				<?php wp_nonce_field( 'lu3g_mu_forget' ); ?>
				<button type="submit" class="button-link-delete button-link">Scollega account</button>
			</form>

			<h2>Ultimo errore</h2>
			<?php if ( $error ) : ?>
				<p>
					<?php echo esc_html( wp_date( 'j F Y, H:i', (int) $error['time'] ) ); ?>
					<?php echo $error['form'] ? ' · form <strong>' . esc_html( $error['form'] ) . '</strong>' : ''; ?>
					<?php echo $error['email'] ? ' · ' . esc_html( $error['email'] ) : ''; ?>
				</p>
				<p><code><?php echo esc_html( $error['message'] ); ?></code></p>
			<?php else : ?>
				<p>Nessun errore.</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
