<?php
/**
 * Admin screen and AJAX endpoints.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Admin {

	const SLUG = 'tf-migrar-urls';

	public static function boot() {
		add_action( 'admin_init', array( 'TFMU_Store', 'maybe_install' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_tfmu_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_tfmu_snapshot', array( __CLASS__, 'snapshot' ) );
		foreach ( array( 'scan_start', 'scan_step', 'apply_start', 'undo_start', 'job_step', 'import', 'runtime', 'history', 'shadow' ) as $action ) {
			add_action( 'wp_ajax_tfmu_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	public static function menu() {
		add_menu_page( 'Migrar URLs', '🔁 Migrar URLs', 'manage_options', self::SLUG, array( __CLASS__, 'render' ), 'dashicons-randomize', 81 );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'tfmu-admin', TFMU_URL . 'assets/admin.css', array(), TFMU_VERSION );
		wp_enqueue_script( 'tfmu-admin', TFMU_URL . 'assets/admin.js', array(), TFMU_VERSION, true );
		wp_localize_script(
			'tfmu-admin',
			'TFMU',
			array(
				'ajax'        => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'tfmu' ),
				'downloadUrl' => wp_nonce_url( admin_url( 'admin-post.php?action=tfmu_download' ), 'tfmu_download' ),
				'snapshotUrl' => wp_nonce_url( admin_url( 'admin-post.php?action=tfmu_snapshot' ), 'tfmu_snapshot' ),
			)
		);
	}

	/* =====================================================================
	 * Screen
	 * ===================================================================== */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$pairs = TFMU_Store::last_pairs();
		?>
		<div class="wrap tfmu">
			<header class="tfmu-hero">
				<div>
					<p class="tfmu-eyebrow">Herramienta de migración</p>
					<h1>🔁 Migrar URLs</h1>
					<p>Busca un dominio antiguo en todo el sitio y cámbialo por el nuevo. Solo cambia el dominio: la ruta, los parámetros y el resto de cada enlace se conservan.</p>
				</div>
			</header>

			<section class="tfmu-card">
				<h2><span class="tfmu-step">1</span> ¿Qué dominio quieres encontrar y por cuál lo cambias?</h2>
				<p class="tfmu-help">Puedes escribir la URL completa o solo el dominio. Se detectan todas sus formas: con <code>https://</code> o <code>http://</code>, sin protocolo, con barras escapadas <code>\/</code> y codificadas <code>%2F</code>.</p>
				<div id="tfmu-pairs" class="tfmu-pairs">
					<?php foreach ( $pairs as $pair ) : ?>
						<div class="tfmu-pair">
							<label><span>Buscar</span><input type="text" class="tfmu-from" value="<?php echo esc_attr( $pair['from'] ); ?>" placeholder="https://dominio-antiguo.gov.co/"></label>
							<span class="tfmu-arrow" aria-hidden="true">→</span>
							<label><span>Cambiar por</span><input type="text" class="tfmu-to" value="<?php echo esc_attr( $pair['to'] ); ?>" placeholder="https://dominio-nuevo.gov.co/"></label>
							<button type="button" class="tfmu-icon-btn tfmu-remove-pair" title="Quitar esta fila" aria-label="Quitar esta fila">✕</button>
						</div>
					<?php endforeach; ?>
				</div>
				<div class="tfmu-actions">
					<button type="button" class="button tfmu-btn-secondary" id="tfmu-add-pair">＋ Agregar otro dominio</button>
					<button type="button" class="button button-primary tfmu-btn" id="tfmu-scan">🔍 Rastrear</button>
				</div>
			</section>

			<section class="tfmu-card tfmu-progress-card" id="tfmu-progress" hidden>
				<div class="tfmu-progress-head"><strong id="tfmu-progress-label">Preparando…</strong><span id="tfmu-progress-percent">0%</span></div>
				<div class="tfmu-bar"><div class="tfmu-bar-fill" id="tfmu-bar-fill"></div></div>
				<p class="tfmu-help" id="tfmu-progress-detail"></p>
			</section>

			<section class="tfmu-card" id="tfmu-results" hidden>
				<h2><span class="tfmu-step">2</span> Resultados</h2>
				<div id="tfmu-summary" class="tfmu-summary"></div>
				<div id="tfmu-groups"></div>
				<div class="tfmu-apply-bar" id="tfmu-apply-bar">
					<p class="tfmu-help"><strong>Respaldo:</strong> al pulsar "Cambiar de forma segura" se guarda automáticamente un respaldo de cada dato y archivo, que luego puedes descargar o deshacer desde el historial. Si prefieres tener el archivo en tu equipo antes de cambiar nada, descárgalo primero.</p>
					<div class="tfmu-actions">
						<a class="button tfmu-btn-secondary" id="tfmu-snapshot" href="#">💾 Descargar respaldo (sin cambiar nada)</a>
						<button type="button" class="button button-primary tfmu-btn" id="tfmu-apply">✅ Cambiar de forma segura</button>
					</div>
				</div>
			</section>

			<section class="tfmu-card" id="tfmu-report" hidden></section>

			<section class="tfmu-card">
				<h2><span class="tfmu-step">3</span> Corrección al vuelo</h2>
				<p class="tfmu-help">Cuando un archivo de código no se puede editar porque el servidor no da permisos de escritura, el plugin cambia el dominio en lo que se envía al visitante: páginas, redirecciones, respuestas AJAX y correos. No modifica el archivo y no afecta el escritorio de WordPress. Se activa sola al aplicar un cambio.</p>
				<div id="tfmu-runtime"><?php echo self::runtime_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
			</section>

			<section class="tfmu-card">
				<h2><span class="tfmu-step">4</span> Historial y respaldos</h2>
				<div id="tfmu-history"><?php echo self::history_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
				<div class="tfmu-import">
					<h3>Restaurar desde un archivo de respaldo</h3>
					<p class="tfmu-help">Sube un respaldo descargado antes (.json). Solo se restaura lo que siga igual a como quedó después del cambio; si algo se editó después, se respeta.</p>
					<div class="tfmu-actions">
						<input type="file" id="tfmu-import-file" accept=".json,application/json">
						<button type="button" class="button tfmu-btn-secondary" id="tfmu-import">⤴ Restaurar desde archivo</button>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	public static function runtime_html() {
		$enabled = TFMU_Store::runtime_enabled();
		$pairs   = TFMU_Store::runtime_pairs();
		ob_start();
		?>
		<label class="tfmu-switch">
			<input type="checkbox" id="tfmu-runtime-enabled" <?php checked( $enabled ); ?>>
			<span><?php echo $enabled ? 'Activa' : 'Desactivada'; ?></span>
		</label>
		<?php $shadows = TFMU_Shadow::all(); ?>
		<div class="tfmu-shadow-box">
			<h3>⚡ Tema en tiempo real (functions.php)</h3>
			<?php if ( $shadows ) : ?>
				<ul class="tfmu-runtime-list">
					<?php foreach ( $shadows as $slug => $info ) : ?>
						<?php $stale = TFMU_Shadow::changed_files( $info ); ?>
						<li>
							<?php if ( ! $stale && is_dir( $info['dir'] ) ) : ?>
								<span class="tfmu-badge tfmu-badge--ok">Activo</span>
							<?php else : ?>
								<span class="tfmu-badge tfmu-badge--warn">Pausado: el tema cambió, vuelve a implementarlo</span>
							<?php endif; ?>
							Tema <code><?php echo esc_html( $slug ); ?></code> · <?php echo esc_html( sprintf( '%d archivo(s) corregido(s), %d coincidencias', count( (array) $info['changed'] ), (int) $info['count'] ) ); ?>
							(<?php echo esc_html( implode( ', ', array_slice( (array) $info['changed'], 0, 5 ) ) ); ?>)
							· <?php echo esc_html( mysql2date( 'd/m/Y H:i', $info['date'] ) ); ?>
							<button type="button" class="button-link tfmu-shadow-off" data-theme="<?php echo esc_attr( $slug ); ?>">Desactivar</button>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="tfmu-help">WordPress está usando una copia corregida del tema guardada en medios (uploads). El tema original no se modificó. Si el tema se actualiza, la copia se pausa sola.</p>
			<?php else : ?>
				<p class="tfmu-muted">No activo. Aparece como opción cuando functions.php no se puede editar.</p>
			<?php endif; ?>
		</div>
		<h3>Corrección al vuelo de la salida</h3>
		<?php if ( $pairs ) : ?>
			<ul class="tfmu-runtime-list">
				<?php foreach ( $pairs as $pair ) : ?>
					<li><code><?php echo esc_html( $pair['from'] ); ?></code> → <code><?php echo esc_html( $pair['to'] ); ?></code>
						<button type="button" class="button-link tfmu-runtime-remove" data-from="<?php echo esc_attr( $pair['from'] ); ?>">Quitar</button></li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="tfmu-muted">Todavía no hay dominios en la corrección al vuelo.</p>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	private static function status_label( $status ) {
		$labels = array(
			'en_progreso'      => array( 'En progreso', 'info' ),
			'aplicado'         => array( 'Aplicado', 'ok' ),
			'parcial'          => array( 'Aplicado con avisos', 'warn' ),
			'solo_al_vuelo'    => array( 'Solo corrección al vuelo', 'warn' ),
			'sin_cambios'      => array( 'Sin cambios', 'muted' ),
			'deshaciendo'      => array( 'Deshaciendo', 'info' ),
			'deshecho'         => array( 'Deshecho', 'muted' ),
			'deshecho_parcial' => array( 'Deshecho en parte', 'warn' ),
			'importado'        => array( 'Respaldo importado', 'info' ),
			'tiempo_real'      => array( '⚡ Tema en tiempo real', 'ok' ),
			'respaldo'         => array( 'Respaldo manual', 'info' ),
			'restaurado'       => array( 'Respaldo restaurado', 'muted' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : array( $status, 'muted' );
	}

	public static function history_html() {
		$history = TFMU_Store::history();
		if ( ! $history ) {
			return '<p class="tfmu-muted">Aún no hay cambios ni respaldos. Cuando rastrees, puedes descargar un respaldo antes de cambiar; y cada cambio aplicado crea uno automáticamente que aparecerá aquí.</p>';
		}
		ob_start();
		?>
		<table class="widefat striped tfmu-history-table">
			<thead><tr><th>Fecha</th><th>Usuario</th><th>Cambio</th><th>Resultado</th><th>Estado</th><th>Acciones</th></tr></thead>
			<tbody>
			<?php foreach ( $history as $run ) : ?>
				<?php
				$stats   = isset( $run['stats'] ) ? $run['stats'] : array();
				$status  = self::status_label( $run['status'] );
				$backups = TFMU_Store::backup_count( $run['id'] );
				$pending = $backups ? count( TFMU_Store::pending_backup_ids( $run['id'] ) ) : 0;
				?>
				<tr>
					<td><?php echo esc_html( mysql2date( 'd/m/Y H:i', $run['date'] ) ); ?></td>
					<td><?php echo esc_html( $run['user'] ); ?></td>
					<td>
						<?php if ( 'importado' === $run['type'] ) : ?><em>Importado desde archivo</em><br><?php endif; ?>
						<?php if ( 'respaldo' === $run['type'] ) : ?><em>Respaldo manual (antes de cambiar)</em><br><?php endif; ?>
						<?php if ( 'tiempo_real' === $run['type'] ) : ?><em>Implementado en tiempo real</em><br><?php endif; ?>
						<?php foreach ( (array) $run['pairs'] as $pair ) : ?>
							<code><?php echo esc_html( $pair['from'] ); ?></code> → <code><?php echo esc_html( $pair['to'] ); ?></code><br>
						<?php endforeach; ?>
					</td>
					<td class="tfmu-small">
						<?php if ( 'tiempo_real' === $run['type'] ) : ?>
							<?php echo esc_html( sprintf( 'Tema %s: %d archivo(s) corregidos en tiempo real, %d coincidencias', isset( $stats['tema'] ) ? $stats['tema'] : '', isset( $stats['files_changed'] ) ? $stats['files_changed'] : 0, isset( $stats['coincidencias'] ) ? $stats['coincidencias'] : 0 ) ); ?>
						<?php elseif ( 'respaldo' === $run['type'] ) : ?>
							<?php echo esc_html( sprintf( '%d datos y archivos respaldados', $backups ) ); ?>
						<?php elseif ( 'importado' === $run['type'] ) : ?>
							<?php echo esc_html( sprintf( '%d elementos listos para restaurar', isset( $stats['imported'] ) ? $stats['imported'] : $backups ) ); ?>
						<?php else : ?>
							<?php echo esc_html( sprintf( '%d datos · %d archivos editados · %d archivos al vuelo', isset( $stats['db_changed'] ) ? $stats['db_changed'] : 0, isset( $stats['files_changed'] ) ? $stats['files_changed'] : 0, isset( $stats['files_runtime'] ) ? $stats['files_runtime'] : 0 ) ); ?>
							<?php if ( ! empty( $stats['errors'] ) ) : ?><br><span class="tfmu-text-warn"><?php echo esc_html( $stats['errors'] . ' avisos' ); ?></span><?php endif; ?>
						<?php endif; ?>
					</td>
					<td><span class="tfmu-badge tfmu-badge--<?php echo esc_attr( $status[1] ); ?>"><?php echo esc_html( $status[0] ); ?></span></td>
					<td class="tfmu-row-actions">
						<?php if ( $backups ) : ?>
							<a class="button button-small" href="<?php echo esc_url( add_query_arg( 'run', rawurlencode( $run['id'] ), wp_nonce_url( admin_url( 'admin-post.php?action=tfmu_download' ), 'tfmu_download' ) ) ); ?>">⬇ Descargar respaldo</a>
						<?php endif; ?>
						<?php if ( $pending ) : ?>
							<button type="button" class="button button-small tfmu-undo" data-run="<?php echo esc_attr( $run['id'] ); ?>"><?php echo 'migracion' === $run['type'] ? '↺ Deshacer' : '↺ Restaurar'; ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		return (string) ob_get_clean();
	}

	/* =====================================================================
	 * AJAX
	 * ===================================================================== */

	private static function guard() {
		check_ajax_referer( 'tfmu', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Solo un administrador puede usar esta herramienta.' ), 403 );
		}
		TFMU_Store::maybe_install();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_scan_start() {
		self::guard();
		$raw   = isset( $_POST['pairs'] ) ? json_decode( wp_unslash( $_POST['pairs'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$pairs = array();
		$typed = array();
		foreach ( is_array( $raw ) ? $raw : array() as $pair ) {
			$from = isset( $pair['from'] ) ? sanitize_text_field( $pair['from'] ) : '';
			$to   = isset( $pair['to'] ) ? sanitize_text_field( $pair['to'] ) : '';
			if ( '' === $from && '' === $to ) {
				continue;
			}
			if ( ! TFMU_Replacer::normalize_host( $from ) || ! TFMU_Replacer::normalize_host( $to ) ) {
				wp_send_json_error( array( 'message' => sprintf( 'Revisa la fila "%s → %s": debe ser una URL o un dominio válido.', $from, $to ) ) );
			}
			if ( TFMU_Replacer::normalize_host( $from ) === TFMU_Replacer::normalize_host( $to ) ) {
				wp_send_json_error( array( 'message' => sprintf( 'En la fila "%s" el dominio a buscar y el nuevo son iguales.', $from ) ) );
			}
			$typed[] = array( 'from' => $from, 'to' => $to );
			$pairs[] = array( 'from' => $from, 'to' => $to );
		}
		$replacer = new TFMU_Replacer( $pairs );
		if ( ! $replacer->has_pairs() ) {
			wp_send_json_error( array( 'message' => 'Escribe al menos un dominio para buscar y su reemplazo.' ) );
		}
		update_option( 'tfmu_last_pairs', $typed, false );
		self::respond( TFMU_Scanner::start( $replacer ) );
	}

	public static function ajax_scan_step() {
		self::guard();
		self::respond( TFMU_Scanner::step() );
	}

	public static function ajax_apply_start() {
		self::guard();
		$ids = isset( $_POST['ids'] ) ? json_decode( wp_unslash( $_POST['ids'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ids = array_map( 'strval', is_array( $ids ) ? $ids : array() );
		self::respond( TFMU_Migrator::start_apply( $ids ) );
	}

	public static function ajax_undo_start() {
		self::guard();
		$run = isset( $_POST['run'] ) ? sanitize_key( wp_unslash( $_POST['run'] ) ) : '';
		self::respond( TFMU_Migrator::start_undo( $run ) );
	}

	public static function ajax_job_step() {
		self::guard();
		self::respond( TFMU_Migrator::step() );
	}

	public static function ajax_import() {
		self::guard();
		if ( empty( $_FILES['backup']['tmp_name'] ) || ! is_uploaded_file( $_FILES['backup']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			wp_send_json_error( array( 'message' => 'Selecciona el archivo de respaldo (.json).' ) );
		}
		$json = file_get_contents( $_FILES['backup']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		self::respond( TFMU_Migrator::import( $json ) );
	}

	public static function ajax_runtime() {
		self::guard();
		if ( isset( $_POST['enabled'] ) ) {
			update_option( 'tfmu_runtime_enabled', '1' === $_POST['enabled'] ? '1' : '0', true );
		}
		if ( isset( $_POST['remove'] ) ) {
			TFMU_Store::remove_runtime_pair( TFMU_Replacer::normalize_host( sanitize_text_field( wp_unslash( $_POST['remove'] ) ) ) );
		}
		wp_send_json_success( array( 'html' => self::runtime_html() ) );
	}

	public static function ajax_shadow() {
		self::guard();
		$theme = isset( $_POST['theme'] ) ? sanitize_text_field( wp_unslash( $_POST['theme'] ) ) : '';
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'on';
		if ( 'off' === $mode ) {
			TFMU_Shadow::disable( $theme );
			wp_send_json_success( array( 'message' => 'Se desactivó. WordPress vuelve a usar el tema original.', 'runtime' => self::runtime_html(), 'html' => self::history_html() ) );
		}
		$scan  = TFMU_Scanner::get_state();
		$pairs = ( $scan && ! empty( $scan['pairs'] ) ) ? $scan['pairs'] : TFMU_Store::runtime_pairs();
		$result = TFMU_Shadow::enable( $theme, $pairs );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$msg = sprintf( '⚡ Listo: %d coincidencias cambiadas en tiempo real en %s.', $result['count'], implode( ', ', $result['changed'] ) );
		if ( 'unknown' === $result['check']['status'] ) {
			$msg .= ' No se pudo comprobar el sitio automáticamente (' . $result['check']['detail'] . '): ábrelo para verificar que todo cargue bien.';
		} else {
			$msg .= ' El sitio se comprobó y responde bien.';
		}
		wp_send_json_success( array( 'message' => $msg, 'runtime' => self::runtime_html(), 'html' => self::history_html() ) );
	}

	public static function ajax_history() {
		self::guard();
		wp_send_json_success( array( 'html' => self::history_html(), 'runtime' => self::runtime_html() ) );
	}

	/* =====================================================================
	 * Backup download
	 * ===================================================================== */

	/** Saves a backup of everything found by the last scan and downloads it. Nothing is changed. */
	public static function snapshot() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No tienes permiso.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tfmu_snapshot' );
		TFMU_Store::maybe_install();
		$run_id = TFMU_Migrator::create_snapshot();
		if ( is_wp_error( $run_id ) ) {
			wp_die( esc_html( $run_id->get_error_message() ), 'Migrar URLs', array( 'back_link' => true ) );
		}
		self::send_json_file( $run_id );
	}

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No tienes permiso.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tfmu_download' );
		self::send_json_file( isset( $_GET['run'] ) ? sanitize_key( wp_unslash( $_GET['run'] ) ) : '' );
	}

	private static function send_json_file( $run_id ) {
		$data = TFMU_Migrator::export( $run_id );
		if ( ! $data ) {
			wp_die( 'No se encontró ese respaldo.' );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="migrar-urls-respaldo-' . $run_id . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
