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

	private static function sync_and_redirect() {
		LU3G_MU_Settings::clear_token(); // la prova parte sempre da un login nuovo
		$result = LU3G_MU_Api::sync_catalog();
		if ( is_wp_error( $result ) ) {
			set_transient( 'lu3g_mu_flash', array( 'error', $result->get_error_message() ), 60 );
			update_option( 'lu3g_mailup_last_sync', array( 'time' => time(), 'type' => 'error', 'message' => $result->get_error_message() ), false );
		} else {
			list( $lists, $groups, $fields ) = $result;
			if ( 0 === $lists ) {
				set_transient( 'lu3g_mu_flash', array( 'error', 'Connessione riuscita, ma MailUp non ha restituito nessuna lista. Di solito l\'utente usato per l\'API non ha accesso alle liste: in MailUp dagli i permessi sulle liste (o usa l\'utente amministratore) e riprova.' ), 60 );
			} else {
				set_transient( 'lu3g_mu_flash', array( 'success', sprintf( 'Connessione riuscita: %d liste, %d gruppi e %d campi caricati.', $lists, $groups, $fields ) ), 60 );
			}
			$flash = get_transient( 'lu3g_mu_flash' );
			update_option( 'lu3g_mailup_last_sync', array( 'time' => time(), 'type' => $flash ? $flash[0] : 'success', 'message' => $flash ? $flash[1] : '' ), false );
		}
		wp_safe_redirect( self::url() );
		exit;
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
				<table class="widefat striped" style="max-width:720px">
					<thead><tr><th>Lista</th><th>Gruppi</th></tr></thead>
					<tbody>
					<?php foreach ( $catalog['lists'] as $list ) : ?>
						<tr>
							<td><?php echo esc_html( $list['name'] ); ?> <code>#<?php echo (int) $list['id']; ?></code></td>
							<td>
								<?php
								$names = array();
								foreach ( $list['groups'] as $group ) {
									$names[] = esc_html( $group['name'] ) . ' <code>#' . (int) $group['id'] . '</code>';
								}
								echo $names ? implode( ', ', $names ) : '—'; // phpcs:ignore WordPress.Security.EscapeOutput
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><?php echo (int) count( $catalog['fields'] ); ?> campi del contatto disponibili per la mappatura.</p>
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
