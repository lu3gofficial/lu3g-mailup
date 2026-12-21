<?php
/**
 * Bacheca: pagina LU3G → MailUp (sotto il menu di LU3G Hub; senza Hub, voce propria "LU3G MailUp"), con le schede
 * Impostazioni e Registro invii, e gli avvisi in bacheca.
 *
 * Grafica come gli altri plugin LU3G (LU3G Transfer, LU3G Manutenzione): intestazione scura con il logo, card bianche,
 * Manrope, barra di salvataggio in basso. Regole in assets/css/admin.css con il prefisso lm-.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_MU_Admin {

	const PAGE = 'lu3g-mailup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 ); // dopo LU3G Hub (priorità 10)
		add_action( 'admin_post_lu3g_mu_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_lu3g_mu_sync', array( __CLASS__, 'handle_sync' ) );
		add_action( 'admin_post_lu3g_mu_forget', array( __CLASS__, 'handle_forget' ) );
		add_action( 'admin_post_lu3g_mu_retry', array( __CLASS__, 'handle_retry' ) );
		add_action( 'wp_ajax_lu3g_mu_sync_groups', array( __CLASS__, 'ajax_sync_groups' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LU3G_MU_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** Sotto il menu "LU3G" di LU3G Hub, come gli altri plugin LU3G; senza Hub, voce propria "LU3G MailUp". */
	public static function menu() {
		global $admin_page_hooks, $pagenow;
		if ( isset( $admin_page_hooks['lu3g-hub'] ) ) {
			$hook = add_submenu_page( 'lu3g-hub', 'LU3G MailUp', 'MailUp', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
		} else {
			$svg  = (string) file_get_contents( LU3G_MU_PATH . 'assets/lu3g-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$hook = add_menu_page( 'LU3G MailUp', 'LU3G MailUp', 'manage_options', self::PAGE, array( __CLASS__, 'render' ), 'data:image/svg+xml;base64,' . base64_encode( $svg ), 84 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		add_action( 'load-' . $hook, array( __CLASS__, 'load' ) );

		// Fino alla 0.2.0 la pagina stava in Impostazioni → LU3G MailUp: chi ha il vecchio indirizzo arriva qui.
		if ( 'options-general.php' === $pagenow && isset( $_GET['page'] ) && self::PAGE === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- solo un rinvio
			$args = array_intersect_key( wp_unslash( $_GET ), array_flip( array( 'tab', 'status', 'paged' ) ) ); // phpcs:ignore WordPress.Security
			wp_safe_redirect( self::url( array_map( 'sanitize_key', $args ) ) );
			exit;
		}
	}

	public static function load() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter(
			'admin_body_class',
			function ( $c ) {
				return $c . ' lu3g-mailup-page';
			}
		);
	}

	public static function assets() {
		$url = plugin_dir_url( LU3G_MU_FILE );
		wp_enqueue_style( 'lu3g-mailup', $url . 'assets/css/admin.css', array(), LU3G_MU_VERSION );
		wp_add_inline_style( 'lu3g-mailup', '@font-face{font-family:"LU3G Manrope";src:url(' . esc_url( $url . 'assets/fonts/manrope-latin-wght.woff2' ) . ') format("woff2");font-weight:200 800;font-display:swap}' );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Apri</a>' );
		return $links;
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), array_filter( $args, 'strlen' ) ), admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------------ avvisi in bacheca */

	/** Elementor Pro non attivo; invii falliti non ancora visti nel registro. */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE ) ) {
			return; // nella pagina del plugin gli stessi avvisi stanno dentro la grafica LU3G
		}
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			echo '<div class="notice notice-warning"><p><strong>LU3G MailUp</strong> funziona solo con <strong>Elementor Pro</strong> attivo: senza, l\'azione MailUp non compare nei form.</p></div>';
		}
		$failed = self::unseen_failures();
		if ( $failed ) {
			printf(
				'<div class="notice notice-error"><p><strong>LU3G MailUp:</strong> %s a MailUp. <a href="%s">Apri il registro</a></p></div>',
				esc_html( 1 === $failed ? '1 iscrizione non è arrivata' : $failed . ' iscrizioni non sono arrivate' ),
				esc_url( self::url( array( 'tab' => 'registro', 'status' => LU3G_MU_Log::FAILED ) ) )
			);
		}
	}

	private static function unseen_failures() {
		return LU3G_MU_Log::failed_since( (int) get_option( 'lu3g_mailup_failures_seen', 0 ) );
	}

	/* ------------------------------------------------------------------ azioni */

	private static function check( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Permesso negato.' );
		}
		check_admin_referer( $action );
	}

	private static function flash( $type, $message ) {
		set_transient( 'lu3g_mu_flash', array( $type, $message ), 60 );
	}

	public static function handle_save() {
		self::check( 'lu3g_mu_save' );
		$input = isset( $_POST['lu3g_mu'] ) && is_array( $_POST['lu3g_mu'] ) ? wp_unslash( $_POST['lu3g_mu'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		LU3G_MU_Settings::save_credentials( $input );
		if ( ! empty( $_POST['sync'] ) ) {
			self::sync_and_redirect();
		}
		self::flash( 'success', 'Impostazioni salvate.' );
		wp_safe_redirect( self::url() );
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
		self::flash( $type, $message );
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
		self::flash( 'success', 'Account scollegato: credenziali, token e liste cancellati da questo sito.' );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_retry() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		self::check( 'lu3g_mu_retry_' . $id );
		$row = LU3G_MU_Queue::retry_now( $id );
		if ( ! $row ) {
			self::flash( 'error', 'Questo invio non si può riprovare.' );
		} elseif ( LU3G_MU_Log::FAILED === $row['status'] ) {
			self::flash( 'error', 'Ancora non riuscito: ' . $row['message'] );
		} elseif ( LU3G_MU_Log::RETRYING === $row['status'] ) {
			self::flash( 'error', 'MailUp non risponde: nuovo tentativo programmato.' );
		} else {
			self::flash( 'success', 'Iscrizione riuscita.' );
		}
		$back = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : self::url( array( 'tab' => 'registro' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( $back );
		exit;
	}

	/* ------------------------------------------------------------------ pagina */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Permessi insufficienti.' );
		}
		$tab     = isset( $_GET['tab'] ) && 'registro' === $_GET['tab'] ? 'registro' : 'impostazioni'; // phpcs:ignore WordPress.Security.NonceVerification
		$catalog = LU3G_MU_Settings::catalog();
		$groups  = 0;
		foreach ( $catalog['lists'] as $list ) {
			$groups += count( (array) $list['groups'] );
		}
		$last = get_option( 'lu3g_mailup_last_sync', array() );
		if ( ! LU3G_MU_Settings::has_credentials() ) {
			$state = array( 'is-off', 'Non collegato' );
		} elseif ( is_array( $last ) && isset( $last['type'] ) && 'error' === $last['type'] ) {
			$state = array( 'is-warn', 'Da controllare' );
		} elseif ( $catalog['lists'] ) {
			$state = array( 'is-ok', 'Collegato' );
		} else {
			$state = array( 'is-warn', 'Da provare' );
		}
		$failed = self::unseen_failures();
		$flash  = get_transient( 'lu3g_mu_flash' );
		delete_transient( 'lu3g_mu_flash' );
		$logo = (string) file_get_contents( LU3G_MU_PATH . 'assets/lu3g-logo.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		?>
		<div class="wrap lu3g-mailup"><h1 class="screen-reader-text">LU3G MailUp</h1>
			<header class="lm-hero"><div class="lm-hero__glow" aria-hidden="true"></div>
				<div class="lm-hero__brand"><div class="lm-hero__logo"><?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG del plugin ?></div><div>
					<p class="lm-hero__eyebrow">LU3G MailUp</p>
					<h2 class="lm-hero__title">Form Elementor → MailUp</h2>
					<p class="lm-hero__lead">Collega l'account MailUp del cliente. Poi, in ogni form di Elementor, aggiungi <strong>MailUp</strong> in <em>Azioni dopo l'invio</em>: il contatto va nella lista e nel gruppo scelti, solo con il consenso.</p>
				</div></div>
				<dl class="lm-stats lm-stats--3">
					<div><dt>Account MailUp</dt><dd class="lm-stats__small lm-state <?php echo esc_attr( $state[0] ); ?>"><?php echo esc_html( $state[1] ); ?></dd></div>
					<div><dt>Liste / gruppi</dt><dd><?php echo (int) count( $catalog['lists'] ); ?> / <?php echo (int) $groups; ?></dd></div>
					<div><dt>Iscrizioni non arrivate</dt><dd><?php echo (int) $failed; ?></dd></div>
				</dl>
			</header>

			<?php if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) : ?>
				<div class="lm-alert lm-alert--warn" role="status"><strong>Elementor Pro non è attivo:</strong> senza, l'azione MailUp non compare nei form.</div>
			<?php endif; ?>

			<nav class="lm-tabs" aria-label="Sezioni">
				<a href="<?php echo esc_url( self::url() ); ?>" class="<?php echo 'impostazioni' === $tab ? 'is-active' : ''; ?>">Impostazioni</a>
				<a href="<?php echo esc_url( self::url( array( 'tab' => 'registro' ) ) ); ?>" class="<?php echo 'registro' === $tab ? 'is-active' : ''; ?>">Registro invii<?php echo $failed && 'registro' !== $tab ? ' <span class="lm-tabs__count">' . (int) $failed . '</span>' : ''; ?></a>
			</nav>

			<div class="lm-body">
				<?php if ( is_array( $flash ) ) : ?>
					<p class="lm-msg <?php echo 'error' === $flash[0] ? 'is-error' : 'is-ok'; ?>" role="status"><?php echo esc_html( $flash[1] ); ?></p>
				<?php endif; ?>
				<?php
				if ( 'registro' === $tab ) {
					self::render_log();
				} else {
					self::render_settings( $catalog, $last );
				}
				?>
			</div>
			<p class="lm-foot">LU3G MailUp <?php echo esc_html( LU3G_MU_VERSION ); ?></p>
		</div>
		<?php
	}

	/** Titolo di una card, con il numero del passo (0 = senza numero). */
	private static function head( $n, $title, $desc = '' ) {
		return '<h3>' . ( $n ? '<span class="lm-step">' . (int) $n . '</span>' : '' ) . esc_html( $title ) . '</h3>' . ( $desc ? '<p>' . esc_html( $desc ) . '</p>' : '' );
	}

	/* ------------------------------------------------------------------ scheda Impostazioni */

	private static function render_settings( array $catalog, $last ) {
		$c     = LU3G_MU_Settings::credentials();
		$error = LU3G_MU_Settings::last_error();
		$post  = admin_url( 'admin-post.php' );
		$has   = LU3G_MU_Settings::has_credentials();
		?>
		<form method="post" action="<?php echo esc_url( $post ); ?>" autocomplete="off">
			<input type="hidden" name="action" value="lu3g_mu_save">
			<?php wp_nonce_field( 'lu3g_mu_save' ); ?>
			<section class="lm-card">
				<div class="lm-card__head"><?php echo self::head( 1, 'Account MailUp', 'Client ID e Client Secret si creano nella console MailUp in Impostazioni → Impostazioni account → Developer\'s corner → API Keys. Utente e password sono quelli con cui si entra in MailUp: meglio un utente dedicato all\'API.' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<div class="lm-grid">
					<label class="lm-field"><span>Client ID</span>
						<input type="text" class="lm-input" name="lu3g_mu[client_id]" value="<?php echo esc_attr( $c['client_id'] ); ?>" autocomplete="off"></label>
					<label class="lm-field"><span>Client Secret</span>
						<input type="password" class="lm-input" name="lu3g_mu[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo '' !== $c['client_secret'] ? esc_attr( '•••••••• salvato' ) : ''; ?>">
						<?php if ( '' !== $c['client_secret'] ) : ?><small>Lascia vuoto per non cambiarlo.</small><?php endif; ?></label>
					<label class="lm-field"><span>Utente MailUp</span>
						<input type="text" class="lm-input" name="lu3g_mu[username]" value="<?php echo esc_attr( $c['username'] ); ?>" autocomplete="off"></label>
					<label class="lm-field"><span>Password</span>
						<input type="password" class="lm-input" name="lu3g_mu[password]" value="" autocomplete="new-password" placeholder="<?php echo '' !== $c['password'] ? esc_attr( '•••••••• salvata' ) : ''; ?>">
						<?php if ( '' !== $c['password'] ) : ?><small>Lascia vuoto per non cambiarla.</small><?php endif; ?></label>
				</div>
				<p class="lm-note">Le credenziali restano solo nel database di questo sito; Client Secret e password sono cifrati con le chiavi di <code>wp-config.php</code>.</p>
			</section>
			<div class="lm-savebar"><span class="lm-savebar__text">La prova di connessione legge liste, gruppi e campi dell'account.</span><span class="lm-savebar__actions">
				<button type="submit" class="lm-btn">Salva soltanto</button>
				<button type="submit" class="lm-btn lm-btn--primary" name="sync" value="1">Salva e prova connessione</button>
			</span></div>
		</form>

		<section class="lm-card" style="margin-top:16px">
			<div class="lm-card__head lm-card__head--actions">
				<div><?php echo self::head( 2, 'Liste e gruppi', 'Compaiono nei menu dell\'azione MailUp dei form. Dopo aver creato liste, gruppi o campi in MailUp premi "Aggiorna liste" e ricarica l\'editor di Elementor.' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<div class="lm-head-actions">
					<form method="post" action="<?php echo esc_url( $post ); ?>">
						<input type="hidden" name="action" value="lu3g_mu_sync">
						<?php wp_nonce_field( 'lu3g_mu_sync' ); ?>
						<button type="submit" class="lm-btn lm-btn--small" <?php disabled( ! $has ); ?>>Aggiorna liste</button>
					</form>
					<form method="post" action="<?php echo esc_url( $post ); ?>" onsubmit="return confirm('Scollegare l\'account MailUp da questo sito?');">
						<input type="hidden" name="action" value="lu3g_mu_forget">
						<?php wp_nonce_field( 'lu3g_mu_forget' ); ?>
						<button type="submit" class="lm-btn lm-btn--small lm-btn--danger" <?php disabled( ! $has ); ?>>Scollega account</button>
					</form>
				</div>
			</div>

			<?php if ( is_array( $last ) && ! empty( $last['time'] ) ) : ?>
				<p class="lm-sync <?php echo 'error' === $last['type'] ? 'is-error' : 'is-ok'; ?>">Ultima prova: <?php echo esc_html( wp_date( 'j F Y, H:i', (int) $last['time'] ) ); ?> — <strong><?php echo esc_html( $last['message'] ); ?></strong></p>
			<?php endif; ?>

			<?php if ( $catalog['lists'] ) : ?>
				<table class="lm-table">
					<colgroup><col style="width:38%"><col style="width:62%"></colgroup>
					<thead><tr><th>Lista</th><th>Gruppi</th></tr></thead>
					<tbody>
					<?php foreach ( $catalog['lists'] as $list ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $list['name'] ); ?></strong> <code>#<?php echo (int) $list['id']; ?></code></td>
							<td>
								<?php if ( ! is_array( $list['groups'] ) ) : ?>
									<em class="lu3g-mu-pending" data-list="<?php echo (int) $list['id']; ?>">da leggere…</em>
								<?php elseif ( ! $list['groups'] ) : ?>
									<small>Nessun gruppo</small>
								<?php else : ?>
									<details class="lm-groups"><summary><?php echo (int) count( $list['groups'] ); ?> gruppi</summary><ul>
										<?php foreach ( $list['groups'] as $group ) : ?>
											<li><?php echo esc_html( $group['name'] ); ?> <code>#<?php echo (int) $group['id']; ?></code></li>
										<?php endforeach; ?>
									</ul></details>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="lm-help"><?php echo (int) count( $catalog['fields'] ); ?> campi del contatto disponibili per la mappatura.</p>
				<?php self::groups_script(); ?>
			<?php else : ?>
				<p class="lm-help">Nessuna lista caricata: inserisci le credenziali e premi "Salva e prova connessione".</p>
			<?php endif; ?>
		</section>

		<section class="lm-card">
			<div class="lm-card__head"><?php echo self::head( 3, 'Ultimo errore' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<?php if ( $error ) : ?>
				<p class="lm-help" style="margin-top:0 !important"><?php echo esc_html( wp_date( 'j F Y, H:i', (int) $error['time'] ) ); ?><?php echo $error['form'] ? ' · form <strong>' . esc_html( $error['form'] ) . '</strong>' : ''; ?><?php echo $error['email'] ? ' · ' . esc_html( $error['email'] ) : ''; ?></p>
				<p class="lm-alert lm-alert--error" style="margin-top:10px"><?php echo esc_html( $error['message'] ); ?></p>
			<?php else : ?>
				<p class="lm-help" style="margin-top:0 !important">Nessun errore.</p>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Lettura dei gruppi una lista alla volta, con l'avanzamento. */
	private static function groups_script() {
		$missing = LU3G_MU_Settings::lists_missing_groups();
		if ( ! $missing ) {
			return;
		}
		?>
		<p class="lm-msg" id="lu3g-mu-progress" style="margin-top:16px !important">Lettura dei gruppi: 0 di <?php echo (int) count( $missing ); ?> liste… Lascia aperta la pagina.</p>
		<script>
		( function () {
			var ids = <?php echo wp_json_encode( array_values( $missing ) ); ?>;
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'lu3g_mu_groups' ) ); ?>;
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var progress = document.getElementById( 'lu3g-mu-progress' );
			var done = 0;
			function show( text, error ) {
				progress.textContent = text;
				progress.className = 'lm-msg' + ( error ? ' is-error' : '' );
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
		<?php
	}

	/* ------------------------------------------------------------------ scheda Registro invii */

	private static function render_log() {
		update_option( 'lu3g_mailup_failures_seen', time(), false );
		$labels   = LU3G_MU_Log::labels();
		$status   = isset( $_GET['status'] ) && isset( $labels[ $_GET['status'] ] ) ? sanitize_key( $_GET['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$per_page = 50;
		$counts   = LU3G_MU_Log::counts();
		$total    = $status ? ( $counts[ $status ] ?? 0 ) : array_sum( $counts );
		$rows     = LU3G_MU_Log::rows( $status, $paged, $per_page );
		$lists    = LU3G_MU_Settings::list_options();
		$back     = self::url( array( 'tab' => 'registro', 'status' => $status, 'paged' => $paged > 1 ? (string) $paged : '' ) );
		?>
		<section class="lm-card">
			<div class="lm-card__head"><?php echo self::head( 0, 'Registro invii', 'Ogni invio di un form con l\'azione MailUp. L\'email è mascherata: i dati completi restano negli Invii di Elementor e in MailUp. Le righe si cancellano dopo ' . LU3G_MU_Log::KEEP_DAYS . ' giorni.' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<nav class="lm-filters" aria-label="Filtra per esito">
				<a href="<?php echo esc_url( self::url( array( 'tab' => 'registro' ) ) ); ?>" class="<?php echo $status ? '' : 'is-active'; ?>">Tutti <span><?php echo (int) array_sum( $counts ); ?></span></a>
				<?php foreach ( $labels as $key => $label ) : ?>
					<?php
					if ( empty( $counts[ $key ] ) ) {
						continue;
					}
					?>
					<a href="<?php echo esc_url( self::url( array( 'tab' => 'registro', 'status' => $key ) ) ); ?>" class="<?php echo $status === $key ? 'is-active' : ''; ?>"><?php echo esc_html( $label ); ?> <span><?php echo (int) $counts[ $key ]; ?></span></a>
				<?php endforeach; ?>
			</nav>
			<table class="lm-table lm-table--log">
				<colgroup><col style="width:105px"><col style="width:15%"><col style="width:15%"><col style="width:16%"><col style="width:165px"><col><col style="width:96px"></colgroup>
				<thead><tr><th>Data</th><th>Form</th><th>Email</th><th>Lista / gruppo</th><th>Esito</th><th>Dettagli</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="7" class="lm-empty">Nessun invio<?php echo $status ? ' con questo esito' : ' ancora'; ?>.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'j M Y', strtotime( $r['created'] . ' UTC' ) ) ); ?><br><small><?php echo esc_html( wp_date( 'H:i', strtotime( $r['created'] . ' UTC' ) ) ); ?></small></td>
						<td>
							<strong><?php echo esc_html( $r['form'] ? $r['form'] : '—' ); ?></strong>
							<?php if ( $r['page_url'] ) : ?><br><small><a href="<?php echo esc_url( $r['page_url'] ); ?>" target="_blank" rel="noopener">Apri la pagina</a></small><?php endif; ?>
						</td>
						<td><?php echo esc_html( $r['email_masked'] ? $r['email_masked'] : '—' ); ?></td>
						<td>
							<?php
							if ( $r['list_id'] ) {
								echo esc_html( $lists[ (string) $r['list_id'] ] ?? '#' . $r['list_id'] );
								echo $r['group_id'] ? '<br><small>gruppo #' . (int) $r['group_id'] . '</small>' : '';
							} else {
								echo '—';
							}
							?>
						</td>
						<td><span class="lm-badge is-<?php echo esc_attr( $r['status'] ); ?>"><?php echo esc_html( $labels[ $r['status'] ] ?? $r['status'] ); ?></span>
							<?php if ( (int) $r['attempts'] > 1 ) : ?><br><small><?php echo (int) $r['attempts']; ?> tentativi</small><?php endif; ?>
						</td>
						<td>
							<?php echo esc_html( (string) $r['message'] ); ?>
							<?php if ( LU3G_MU_Log::RETRYING === $r['status'] && $r['next_try'] ) : ?>
								<br><small>Prossimo tentativo: <?php echo esc_html( wp_date( 'j M, H:i', strtotime( $r['next_try'] . ' UTC' ) ) ); ?></small>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( in_array( $r['status'], array( LU3G_MU_Log::FAILED, LU3G_MU_Log::RETRYING ), true ) && (int) $r['can_retry'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="lu3g_mu_retry">
									<input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>">
									<input type="hidden" name="back" value="<?php echo esc_url( $back ); ?>">
									<?php wp_nonce_field( 'lu3g_mu_retry_' . (int) $r['id'] ); ?>
									<button type="submit" class="lm-btn lm-btn--small">Riprova</button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			$pages = (int) ceil( $total / $per_page );
			if ( $pages > 1 ) {
				echo '<div class="lm-pages">';
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput
					array(
						'base'      => add_query_arg( 'paged', '%#%', $back ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $pages,
						'prev_text' => '‹',
						'next_text' => '›',
					)
				);
				echo '</div>';
			}
			?>
		</section>
		<?php
	}
}
