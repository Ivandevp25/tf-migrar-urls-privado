<?php
/**
 * Applies the changes found by the scanner, keeps a backup of every value it
 * touches, and restores those backups (from history or from a downloaded file).
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Migrator {

	const TIME_BUDGET = 2.0;
	const MAX_LOG     = 150;

	private static function job_key() {
		return 'tfmu_job_' . get_current_user_id();
	}

	private static function get_job() {
		$job = get_option( self::job_key() );
		return is_array( $job ) ? $job : null;
	}

	private static function save_job( array $job ) {
		update_option( self::job_key(), $job, false );
	}

	private static function clear_job() {
		delete_option( self::job_key() );
	}

	private static function empty_stats() {
		return array(
			'db_changed'    => 0,
			'files_changed' => 0,
			'files_runtime' => 0,
			'restored'      => 0,
			'skipped'       => 0,
			'errors'        => 0,
		);
	}

	/* =====================================================================
	 * Apply
	 * ===================================================================== */

	/**
	 * @param string[] $ids Item ids chosen in the results list.
	 */
	public static function start_apply( array $ids ) {
		$scan = TFMU_Scanner::get_state();
		if ( ! $scan || empty( $scan['done'] ) ) {
			return new WP_Error( 'tfmu_no_scan', 'Primero rastrea el sitio.' );
		}
		$queue = array();
		foreach ( $ids as $id ) {
			if ( isset( $scan['items'][ $id ] ) && ! empty( $scan['items'][ $id ]['editable'] ) ) {
				$queue[] = $scan['items'][ $id ];
			}
		}
		if ( ! $queue ) {
			return new WP_Error( 'tfmu_empty', 'No hay elementos seleccionados para cambiar.' );
		}
		// Database first, code last.
		usort(
			$queue,
			function ( $a, $b ) {
				return ( 'db' === $a['kind'] ? 0 : 1 ) - ( 'db' === $b['kind'] ? 0 : 1 );
			}
		);

		$user = wp_get_current_user();
		$run  = array(
			'id'     => TFMU_Store::new_run_id( 'm' ),
			'type'   => 'migracion',
			'date'   => current_time( 'mysql' ),
			'user'   => $user->user_login,
			'pairs'  => $scan['pairs'],
			'stats'  => self::empty_stats(),
			'log'    => array(),
			'status' => 'en_progreso',
		);
		TFMU_Store::save_run( $run );
		// Code files that cannot be written are fixed when the page is served.
		TFMU_Store::add_runtime_pairs( $scan['pairs'] );

		self::save_job(
			array(
				'mode'  => 'apply',
				'run'   => $run['id'],
				'pairs' => $scan['pairs'],
				'queue' => $queue,
				'index' => 0,
				'total' => count( $queue ),
				'stats' => self::empty_stats(),
				'log'   => array(),
			)
		);
		return self::job_progress( self::get_job() );
	}

	/* =====================================================================
	 * Undo (from history or from an imported file)
	 * ===================================================================== */

	public static function start_undo( $run_id ) {
		$run = TFMU_Store::get_run( $run_id );
		if ( ! $run ) {
			return new WP_Error( 'tfmu_no_run', 'No se encontró ese cambio en el historial.' );
		}
		$ids = TFMU_Store::pending_backup_ids( $run_id );
		if ( ! $ids ) {
			return new WP_Error( 'tfmu_nothing', 'Ese cambio ya estaba deshecho o no tiene respaldo.' );
		}
		$run['status'] = 'deshaciendo';
		TFMU_Store::save_run( $run );
		self::save_job(
			array(
				'mode'  => 'undo',
				'run'   => $run_id,
				'queue' => $ids,
				'index' => 0,
				'total' => count( $ids ),
				'stats' => self::empty_stats(),
				'log'   => array(),
			)
		);
		return self::job_progress( self::get_job() );
	}

	/* =====================================================================
	 * Step (shared by apply and undo)
	 * ===================================================================== */

	public static function step() {
		$job = self::get_job();
		if ( ! $job ) {
			return new WP_Error( 'tfmu_no_job', 'No hay ningún proceso en curso.' );
		}
		$deadline = microtime( true ) + self::TIME_BUDGET;
		$replacer = 'apply' === $job['mode'] ? new TFMU_Replacer( $job['pairs'] ) : null;

		while ( $job['index'] < $job['total'] && microtime( true ) < $deadline ) {
			$entry = $job['queue'][ $job['index'] ];
			$job['index']++;
			if ( 'apply' === $job['mode'] ) {
				$result = 'db' === $entry['kind']
					? self::apply_db( $entry, $replacer, $job['run'] )
					: self::apply_file( $entry, $replacer, $job['run'] );
				$label  = $entry['label'] . ' — ' . $entry['where'];
			} else {
				$row    = TFMU_Store::backup_row( (int) $entry );
				$result = $row ? self::restore_row( $row ) : array( 'stat' => 'skipped', 'msg' => 'El respaldo ya no existe.' );
				$label  = $row ? self::row_label( $row ) : '#' . $entry;
			}
			$job['stats'][ $result['stat'] ]++;
			if ( ! empty( $result['theme'] ) ) {
				$job['themes'][ $result['theme'] ] = true;
			}
			// Every database row changed is counted; only notable events are listed.
			if ( ! in_array( $result['stat'], array( 'db_changed', 'restored' ), true ) && count( $job['log'] ) < self::MAX_LOG ) {
				$job['log'][] = array( 'type' => $result['stat'], 'text' => $label . ': ' . $result['msg'] );
			}
		}

		if ( $job['index'] >= $job['total'] ) {
			return self::finish( $job );
		}
		self::save_job( $job );
		return self::job_progress( $job );
	}

	private static function finish( array $job ) {
		TFMU_Store::clear_site_caches();
		$run = TFMU_Store::get_run( $job['run'] );
		if ( $run ) {
			if ( 'apply' === $job['mode'] ) {
				$run['stats']  = $job['stats'];
				$run['log']    = $job['log'];
				$run['status'] = $job['stats']['errors'] ? 'parcial' : 'aplicado';
				if ( ! TFMU_Store::backup_count( $run['id'] ) ) {
					$run['status'] = $job['stats']['files_runtime'] ? 'solo_al_vuelo' : 'sin_cambios';
				}
			} else {
				$run['undo_stats'] = $job['stats'];
				$run['undo_date']  = current_time( 'mysql' );
				if ( 'respaldo' === $run['type'] ) {
					$run['status'] = $job['stats']['restored'] ? 'restaurado' : 'respaldo';
				} else {
					$pending       = TFMU_Store::pending_backup_ids( $run['id'] );
					$run['status'] = $pending ? 'deshecho_parcial' : 'deshecho';
				}
			}
			TFMU_Store::save_run( $run );
		}
		self::clear_job();
		$progress          = self::job_progress( $job );
		$progress['done']  = true;
		$progress['label'] = 'apply' === $job['mode'] ? 'Cambios aplicados' : 'Restauración terminada';
		$progress['run']   = $run;
		return $progress;
	}

	private static function job_progress( array $job ) {
		$percent = $job['total'] ? (int) floor( $job['index'] / $job['total'] * 100 ) : 100;
		return array(
			'done'    => false,
			'mode'    => $job['mode'],
			'run_id'  => $job['run'],
			'percent' => $percent,
			'themes'  => array_keys( isset( $job['themes'] ) ? $job['themes'] : array() ),
			'label'   => sprintf( '%s (%d de %d)', 'apply' === $job['mode'] ? 'Aplicando cambios' : 'Restaurando', $job['index'], $job['total'] ),
			'stats'   => $job['stats'],
			'log'     => $job['log'],
		);
	}

	/* =====================================================================
	 * Database
	 * ===================================================================== */

	private static function apply_db( array $item, TFMU_Replacer $replacer, $run_id ) {
		global $wpdb;
		if ( ! TFMU_Store::valid_source( $item['table'], $item['column'] ) ) {
			return array( 'stat' => 'errors', 'msg' => 'Ubicación no permitida.' );
		}
		$sources = TFMU_Store::sources();
		$table   = TFMU_Store::table_name( $item['table'] );
		$pk      = $sources[ $item['table'] ]['pk'];
		$col     = $item['column'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$table} WHERE {$pk} = %d", $item['pk'] ) );
		if ( null === $raw ) {
			return array( 'stat' => 'skipped', 'msg' => 'Ya no existe.' );
		}
		$new = $replacer->replace_value( $raw );
		if ( null === $new ) {
			return array( 'stat' => 'errors', 'msg' => 'No se cambió: el formato de este dato no se puede editar con seguridad.' );
		}
		if ( $new === $raw ) {
			return array( 'stat' => 'skipped', 'msg' => 'Ya estaba actualizado.' );
		}
		$backup = TFMU_Store::add_backup(
			array(
				'run_id'      => $run_id,
				'item_type'   => 'db',
				'item_table'  => $item['table'],
				'item_column' => $col,
				'item_pk'     => $item['pk'],
				'old_value'   => $raw,
				'new_hash'    => sha1( $new ),
			)
		);
		if ( ! $backup ) {
			return array( 'stat' => 'errors', 'msg' => 'No se pudo guardar el respaldo; no se cambió nada.' );
		}
		$updated = $wpdb->update( $table, array( $col => $new ), array( $pk => $item['pk'] ), array( '%s' ), array( '%d' ) );
		if ( false === $updated ) {
			TFMU_Store::delete_backup_row( $backup );
			return array( 'stat' => 'errors', 'msg' => 'La base de datos rechazó el cambio.' );
		}
		TFMU_Store::flush_db_item_cache( $item['table'], self::cache_ref( $item['table'], $item['pk'] ) );
		return array( 'stat' => 'db_changed', 'msg' => 'Cambiado.' );
	}

	/** Id used to clear WordPress caches after a raw database write. */
	private static function cache_ref( $logical, $pk ) {
		global $wpdb;
		$table = TFMU_Store::table_name( $logical );
		switch ( $logical ) {
			case 'postmeta':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE meta_id = %d", $pk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			case 'options':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$table} WHERE option_id = %d", $pk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			case 'termmeta':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$table} WHERE meta_id = %d", $pk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			case 'term_taxonomy':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$table} WHERE term_taxonomy_id = %d", $pk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			case 'commentmeta':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_id FROM {$table} WHERE meta_id = %d", $pk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			default:
				return (int) $pk;
		}
	}

	/* =====================================================================
	 * Files
	 * ===================================================================== */

	private static function apply_file( array $item, TFMU_Replacer $replacer, $run_id ) {
		$path = TFMU_Store::editable_path( $item['path'] );
		if ( ! $path ) {
			return array( 'stat' => 'skipped', 'msg' => 'El archivo ya no existe o está fuera del tema y los plugins.' );
		}
		$theme    = isset( $item['theme'] ) ? (string) $item['theme'] : '';
		$sin_permiso = array(
			'stat'  => 'files_runtime',
			'theme' => $theme,
			'msg'   => $theme
				? 'El servidor no deja escribir este archivo. Usa "⚡ Implementar en tiempo real" para que WordPress use una copia corregida.'
				: 'Sin permiso de escritura en el servidor. Queda corregido al vuelo al mostrar la página.',
		);
		if ( ! self::make_writable( $path ) && ! self::can_use_wp_filesystem( $path ) ) {
			return $sin_permiso;
		}
		$original = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $original ) {
			return array( 'stat' => 'errors', 'msg' => 'No se pudo leer el archivo.' );
		}
		$new = $replacer->replace_text( $original );
		if ( null === $new ) {
			return array( 'stat' => 'errors', 'msg' => 'No se pudo procesar el archivo.' );
		}
		if ( $new === $original ) {
			return array( 'stat' => 'skipped', 'msg' => 'Ya estaba actualizado.' );
		}
		if ( self::is_php( $path ) && self::php_parses( $original ) && ! self::php_parses( $new ) ) {
			return array( 'stat' => 'errors', 'msg' => 'No se escribió: el cambio rompería el código PHP.' );
		}
		$backup = TFMU_Store::add_backup(
			array(
				'run_id'    => $run_id,
				'item_type' => 'file',
				'item_path' => $path,
				'old_value' => $original,
				'new_hash'  => sha1( $new ),
			)
		);
		if ( ! $backup ) {
			return array( 'stat' => 'errors', 'msg' => 'No se pudo guardar el respaldo; el archivo no se tocó.' );
		}
		if ( ! self::store_file( $path, $new ) ) {
			TFMU_Store::delete_backup_row( $backup );
			return $sin_permiso;
		}
		return array( 'stat' => 'files_changed', 'msg' => 'Archivo actualizado.' );
	}

	/**
	 * Segundo intento cuando el archivo no se puede escribir: si pertenece al mismo
	 * usuario con el que corre PHP, basta con devolverle el permiso de escritura.
	 */
	private static function make_writable( $path ) {
		clearstatcache( true, $path );
		if ( is_writable( $path ) ) {
			return true;
		}
		$perms = fileperms( $path ) & 0777;
		if ( @chmod( $path, $perms | 0200 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			clearstatcache( true, $path );
			return is_writable( $path );
		}
		return false;
	}

	/** Tercer intento: el sistema de archivos de WordPress con FTP/SSH configurado en wp-config.php. */
	private static function can_use_wp_filesystem( $path ) {
		if ( ! defined( 'FTP_HOST' ) && ! defined( 'FTP_USER' ) && ! ( defined( 'FS_METHOD' ) && 'direct' !== FS_METHOD ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return 'direct' !== get_filesystem_method( array(), dirname( $path ) ) && WP_Filesystem();
	}

	private static function store_file( $path, $content ) {
		if ( self::make_writable( $path ) && self::write_file( $path, $content ) ) {
			return true;
		}
		if ( ! self::can_use_wp_filesystem( $path ) ) {
			return false;
		}
		global $wp_filesystem;
		$ok = $wp_filesystem && $wp_filesystem->put_contents( $path, $content, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : false );
		clearstatcache( true, $path );
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $ok && sha1( (string) file_get_contents( $path ) ) === sha1( $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	private static function is_php( $path ) {
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'php', 'phtml', 'inc' ), true );
	}

	private static function php_parses( $code ) {
		if ( ! function_exists( 'token_get_all' ) || ! defined( 'TOKEN_PARSE' ) ) {
			return true;
		}
		try {
			token_get_all( $code, TOKEN_PARSE );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Writes to a temporary file in the same folder and renames it, so a
	 * visitor never loads a half-written functions.php. Falls back to a
	 * locked direct write when the folder itself is not writable.
	 */
	private static function write_file( $path, $content ) {
		$mode = fileperms( $path ) & 0777;
		$dir  = dirname( $path );
		$ok   = false;
		if ( is_writable( $dir ) ) {
			$tmp = $dir . '/.' . basename( $path ) . '.tfmu-' . wp_generate_password( 6, false, false );
			if ( false !== file_put_contents( $tmp, $content, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@chmod( $tmp, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
				$ok = @rename( $tmp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				if ( ! $ok ) {
					@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
		if ( ! $ok ) {
			$ok = false !== @file_put_contents( $path, $content, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		clearstatcache( true, $path );
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $ok && sha1( (string) file_get_contents( $path ) ) === sha1( $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/* =====================================================================
	 * Restore
	 * ===================================================================== */

	private static function restore_row( array $row ) {
		global $wpdb;
		if ( 'db' === $row['item_type'] ) {
			if ( ! TFMU_Store::valid_source( $row['item_table'], $row['item_column'] ) ) {
				return array( 'stat' => 'errors', 'msg' => 'Ubicación no permitida.' );
			}
			$sources = TFMU_Store::sources();
			$table   = TFMU_Store::table_name( $row['item_table'] );
			$pk      = $sources[ $row['item_table'] ]['pk'];
			$col     = $row['item_column'];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$table} WHERE {$pk} = %d", $row['item_pk'] ) );
			if ( null === $current ) {
				return array( 'stat' => 'skipped', 'msg' => 'Ya no existe en la base de datos.' );
			}
			if ( $current === $row['old_value'] ) {
				if ( self::is_snapshot( $row['run_id'] ) ) {
					return array( 'stat' => 'skipped', 'msg' => 'Ya tiene el valor del respaldo.' );
				}
				TFMU_Store::mark_restored( $row['id'] );
				return array( 'stat' => 'restored', 'msg' => 'Ya tenía el valor original.' );
			}
			if ( sha1( $current ) !== $row['new_hash'] ) {
				return array( 'stat' => 'skipped', 'msg' => 'No se restauró porque se editó después del cambio (se protege lo nuevo).' );
			}
			if ( false === $wpdb->update( $table, array( $col => $row['old_value'] ), array( $pk => $row['item_pk'] ), array( '%s' ), array( '%d' ) ) ) {
				return array( 'stat' => 'errors', 'msg' => 'La base de datos rechazó la restauración.' );
			}
			TFMU_Store::flush_db_item_cache( $row['item_table'], self::cache_ref( $row['item_table'], $row['item_pk'] ) );
			TFMU_Store::mark_restored( $row['id'] );
			return array( 'stat' => 'restored', 'msg' => 'Restaurado.' );
		}

		$path = TFMU_Store::editable_path( $row['item_path'] );
		if ( ! $path ) {
			return array( 'stat' => 'skipped', 'msg' => 'El archivo ya no existe o está fuera del tema y los plugins.' );
		}
		$current = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $current === $row['old_value'] ) {
			if ( self::is_snapshot( $row['run_id'] ) ) {
				return array( 'stat' => 'skipped', 'msg' => 'Ya tiene el contenido del respaldo.' );
			}
			TFMU_Store::mark_restored( $row['id'] );
			return array( 'stat' => 'restored', 'msg' => 'Ya tenía el contenido original.' );
		}
		if ( sha1( $current ) !== $row['new_hash'] ) {
			return array( 'stat' => 'skipped', 'msg' => 'No se restauró porque el archivo se editó después del cambio.' );
		}
		if ( ! self::store_file( $path, $row['old_value'] ) ) {
			return array( 'stat' => 'errors', 'msg' => 'El servidor no permitió escribir el archivo.' );
		}
		TFMU_Store::mark_restored( $row['id'] );
		return array( 'stat' => 'restored', 'msg' => 'Archivo restaurado.' );
	}

	private static function row_label( array $row ) {
		if ( 'file' === $row['item_type'] ) {
			return TFMU_Store::relative_path( $row['item_path'] );
		}
		return sprintf( '%s #%d (%s)', $row['item_table'], $row['item_pk'], $row['item_column'] );
	}

	/* =====================================================================
	 * Manual backup (before changing anything)
	 * ===================================================================== */

	private static function is_snapshot( $run_id ) {
		return 0 === strpos( (string) $run_id, 's' );
	}

	/**
	 * Saves the current value of everything found by the last scan, without
	 * changing anything. Each row remembers what the migration would produce,
	 * so it can be restored safely after the change, exactly like an undo.
	 */
	public static function create_snapshot() {
		global $wpdb;
		$scan = TFMU_Scanner::get_state();
		if ( ! $scan || empty( $scan['done'] ) || empty( $scan['items'] ) ) {
			return new WP_Error( 'tfmu_no_scan', 'Primero rastrea el sitio para saber qué respaldar.' );
		}
		$replacer = new TFMU_Replacer( $scan['pairs'] );
		$run_id   = TFMU_Store::new_run_id( 's' );
		$saved    = 0;
		$sources  = TFMU_Store::sources();
		foreach ( $scan['items'] as $item ) {
			if ( 'db' === $item['kind'] ) {
				if ( ! TFMU_Store::valid_source( $item['table'], $item['column'] ) ) {
					continue;
				}
				$table = TFMU_Store::table_name( $item['table'] );
				$pk    = $sources[ $item['table'] ]['pk'];
				$col   = $item['column'];
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$table} WHERE {$pk} = %d", $item['pk'] ) );
				$new = null === $raw ? null : $replacer->replace_value( $raw );
				if ( null === $new ) {
					continue;
				}
				$row = array( 'item_type' => 'db', 'item_table' => $item['table'], 'item_column' => $col, 'item_pk' => $item['pk'] );
			} else {
				$path = TFMU_Store::editable_path( $item['path'] );
				$raw  = $path ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$new  = false === $raw ? null : $replacer->replace_text( $raw );
				if ( null === $new ) {
					continue;
				}
				$row = array( 'item_type' => 'file', 'item_path' => $path );
			}
			$row['run_id']    = $run_id;
			$row['old_value'] = $raw;
			$row['new_hash']  = sha1( $new );
			if ( TFMU_Store::add_backup( $row ) ) {
				$saved++;
			}
		}
		if ( ! $saved ) {
			return new WP_Error( 'tfmu_empty', 'No había nada que respaldar.' );
		}
		$user = wp_get_current_user();
		TFMU_Store::save_run(
			array(
				'id'     => $run_id,
				'type'   => 'respaldo',
				'date'   => current_time( 'mysql' ),
				'user'   => $user->user_login,
				'pairs'  => $scan['pairs'],
				'stats'  => array_merge( self::empty_stats(), array( 'saved' => $saved ) ),
				'log'    => array(),
				'status' => 'respaldo',
			)
		);
		return $run_id;
	}

	/* =====================================================================
	 * Backup file (download / import)
	 * ===================================================================== */

	public static function export( $run_id ) {
		global $wpdb;
		$run = TFMU_Store::get_run( $run_id );
		if ( ! $run ) {
			return null;
		}
		$table = TFMU_Store::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %s ORDER BY id ASC", $run_id ), ARRAY_A );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'type'     => $row['item_type'],
				'table'    => $row['item_table'],
				'column'   => $row['item_column'],
				'pk'       => (int) $row['item_pk'],
				'path'     => 'file' === $row['item_type'] ? TFMU_Store::relative_path( $row['item_path'] ) : '',
				'old'      => base64_encode( (string) $row['old_value'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'new_hash' => $row['new_hash'],
			);
		}
		return array(
			'plugin'    => 'tf-migrar-urls',
			'version'   => TFMU_VERSION,
			'site'      => home_url( '/' ),
			'exported'  => current_time( 'mysql' ),
			'run'       => array(
				'id'    => $run['id'],
				'date'  => $run['date'],
				'user'  => $run['user'],
				'pairs' => $run['pairs'],
			),
			'items'     => $items,
		);
	}

	/**
	 * Loads a downloaded backup as a new history entry that can be restored.
	 */
	public static function import( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || 'tf-migrar-urls' !== ( isset( $data['plugin'] ) ? $data['plugin'] : '' ) || empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return new WP_Error( 'tfmu_bad_file', 'El archivo no es un respaldo válido de Migrar URLs.' );
		}
		$run_id   = TFMU_Store::new_run_id( 'i' );
		$accepted = 0;
		$rejected = 0;
		foreach ( $data['items'] as $item ) {
			$old  = isset( $item['old'] ) ? base64_decode( (string) $item['old'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$hash = isset( $item['new_hash'] ) ? (string) $item['new_hash'] : '';
			if ( false === $old || ! preg_match( '/^[a-f0-9]{40}$/', $hash ) ) {
				$rejected++;
				continue;
			}
			if ( 'db' === ( isset( $item['type'] ) ? $item['type'] : '' ) ) {
				if ( ! TFMU_Store::valid_source( (string) $item['table'], (string) $item['column'] ) ) {
					$rejected++;
					continue;
				}
				$row = array( 'item_type' => 'db', 'item_table' => $item['table'], 'item_column' => $item['column'], 'item_pk' => (int) $item['pk'] );
			} else {
				$candidate = path_is_absolute( (string) $item['path'] ) ? (string) $item['path'] : ABSPATH . ltrim( (string) $item['path'], '/' );
				$path      = TFMU_Store::editable_path( $candidate );
				if ( ! $path ) {
					$path = TFMU_Store::editable_path( dirname( WP_CONTENT_DIR ) . '/' . ltrim( (string) $item['path'], '/' ) );
				}
				if ( ! $path ) {
					$rejected++;
					continue;
				}
				$row = array( 'item_type' => 'file', 'item_path' => $path );
			}
			$row['run_id']    = $run_id;
			$row['old_value'] = $old;
			$row['new_hash']  = $hash;
			if ( TFMU_Store::add_backup( $row ) ) {
				$accepted++;
			}
		}
		if ( ! $accepted ) {
			return new WP_Error( 'tfmu_bad_file', 'El respaldo no tiene ningún elemento que se pueda restaurar en este sitio.' );
		}
		$user = wp_get_current_user();
		TFMU_Store::save_run(
			array(
				'id'     => $run_id,
				'type'   => 'importado',
				'date'   => current_time( 'mysql' ),
				'user'   => $user->user_login,
				'pairs'  => isset( $data['run']['pairs'] ) && is_array( $data['run']['pairs'] ) ? $data['run']['pairs'] : array(),
				'stats'  => array_merge( self::empty_stats(), array( 'imported' => $accepted, 'rejected' => $rejected ) ),
				'log'    => array(),
				'status' => 'importado',
				'source' => isset( $data['run']['id'] ) ? sanitize_text_field( $data['run']['id'] ) : '',
			)
		);
		return array( 'run_id' => $run_id, 'accepted' => $accepted, 'rejected' => $rejected );
	}
}
