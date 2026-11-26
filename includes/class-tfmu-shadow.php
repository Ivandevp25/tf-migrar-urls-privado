<?php
/**
 * "Implementar en tiempo real" para el tema.
 *
 * Cuando el servidor no deja escribir functions.php, el plugin crea una copia
 * corregida del tema (con el dominio nuevo) dentro de uploads, que sí es
 * escribible, y hace que WordPress cargue el código PHP desde esa copia.
 * El tema activo, sus ajustes, Elementor y las URLs de sus archivos no cambian.
 *
 * Seguridad:
 * - La copia se comprueba con el analizador de PHP antes de usarse.
 * - Tras activarla se visita el sitio; si responde con error, se desactiva sola.
 * - Si el tema original cambia (por ejemplo, una actualización), la copia deja
 *   de usarse automáticamente y se avisa en el escritorio.
 * - Para desactivarla a mano sin entrar al escritorio basta con borrar la
 *   carpeta wp-content/uploads/tf-migrar-urls/temas/ o crear en ella un archivo
 *   llamado DESACTIVAR.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Shadow {

	const OPTION   = 'tfmu_shadows';
	const MAX_SIZE = 83886080; // 80 MB por tema.
	const TEXT_EXT = array( 'php', 'js', 'css', 'html', 'htm', 'json', 'txt', 'inc', 'twig', 'xml', 'phtml', 'tpl', 'svg' );
	const SKIP     = array( '.git', '.svn', 'node_modules' );

	/** @var array<string,string> slug => carpeta de la copia en uso en esta petición */
	private static $active = array();

	/* =====================================================================
	 * Arranque: se ejecuta al cargar el plugin, antes de que WordPress lea el tema.
	 * ===================================================================== */

	public static function boot() {
		foreach ( self::all() as $slug => $info ) {
			if ( self::usable( $info ) ) {
				self::$active[ $slug ] = $info['dir'];
			}
		}
		if ( self::$active ) {
			add_filter( 'template_directory', array( __CLASS__, 'filter_template_dir' ), 1, 2 );
			add_filter( 'stylesheet_directory', array( __CLASS__, 'filter_stylesheet_dir' ), 1, 2 );
		}
		add_action( 'admin_notices', array( __CLASS__, 'stale_notice' ) );
	}

	public static function filter_template_dir( $dir, $template ) {
		return isset( self::$active[ $template ] ) ? self::$active[ $template ] : $dir;
	}

	public static function filter_stylesheet_dir( $dir, $stylesheet ) {
		return isset( self::$active[ $stylesheet ] ) ? self::$active[ $stylesheet ] : $dir;
	}

	/** @return array<string,array> */
	public static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function get( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ] ) ? $all[ $slug ] : null;
	}

	public static function is_active( $slug ) {
		return isset( self::$active[ $slug ] );
	}

	/** La copia solo se usa si existe y el tema original no ha cambiado desde que se creó. */
	public static function usable( $info ) {
		if ( empty( $info['dir'] ) || ! is_dir( $info['dir'] ) || file_exists( dirname( $info['dir'] ) . '/DESACTIVAR' ) ) {
			return false;
		}
		return ! self::changed_files( $info );
	}

	/** Archivos del tema original que cambiaron después de crear la copia. */
	public static function changed_files( $info ) {
		$changed = array();
		foreach ( (array) $info['files'] as $rel => $sig ) {
			$path = $info['orig_dir'] . '/' . $rel;
			clearstatcache( true, $path );
			if ( ! file_exists( $path ) || filesize( $path ) !== $sig['size'] || filemtime( $path ) !== $sig['mtime'] ) {
				$changed[] = $rel;
			}
		}
		return $changed;
	}

	public static function stale_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( self::all() as $slug => $info ) {
			if ( ! empty( $info['dir'] ) && is_dir( $info['dir'] ) && self::changed_files( $info ) ) {
				printf(
					'<div class="notice notice-warning"><p><strong>Migrar URLs:</strong> el tema <code>%s</code> cambió (quizá se actualizó), así que su corrección en tiempo real se pausó para no ocultar la versión nueva. Entra a <a href="%s">🔁 Migrar URLs</a>, rastrea y vuelve a implementarla.</p></div>',
					esc_html( $slug ),
					esc_url( admin_url( 'admin.php?page=tf-migrar-urls' ) )
				);
			}
		}
	}

	/* =====================================================================
	 * Rutas
	 * ===================================================================== */

	/** Carpeta real del tema, sin pasar por el filtro de la copia. */
	public static function original_dir( $slug ) {
		return wp_normalize_path( get_theme_root( $slug ) . '/' . $slug );
	}

	public static function base_dir() {
		$uploads = wp_upload_dir( null, false );
		return wp_normalize_path( $uploads['basedir'] ) . '/tf-migrar-urls/temas';
	}

	/** Slug del tema al que pertenece un archivo (o '' si no está en un tema activo). */
	public static function slug_for_path( $path ) {
		$path = wp_normalize_path( (string) $path );
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $slug ) {
			$dir = self::original_dir( $slug );
			if ( 0 === strpos( $path, $dir . '/' ) ) {
				return $slug;
			}
		}
		return '';
	}

	/* =====================================================================
	 * Activar / desactivar
	 * ===================================================================== */

	/**
	 * Crea la copia corregida del tema y la pone en uso.
	 *
	 * @return array|WP_Error
	 */
	public static function enable( $slug, array $pairs ) {
		$slug = (string) $slug;
		if ( ! in_array( $slug, array( get_stylesheet(), get_template() ), true ) ) {
			return new WP_Error( 'tfmu_theme', 'Solo se puede aplicar al tema activo.' );
		}
		$replacer = new TFMU_Replacer( $pairs );
		if ( ! $replacer->has_pairs() ) {
			return new WP_Error( 'tfmu_pairs', 'No hay dominios para cambiar. Rastrea primero.' );
		}
		$orig = self::original_dir( $slug );
		if ( ! is_dir( $orig ) ) {
			return new WP_Error( 'tfmu_theme', 'No se encontró la carpeta del tema.' );
		}

		$base = self::base_dir();
		if ( ! wp_mkdir_p( $base ) || ! is_writable( $base ) ) {
			return new WP_Error( 'tfmu_uploads', 'La carpeta de medios (uploads) tampoco se puede escribir; no es posible aplicar en tiempo real.' );
		}
		self::protect( dirname( $base ) );
		self::protect( $base );

		// Una carpeta nueva cada vez: la copia anterior sigue funcionando hasta el último momento.
		$dir = $base . '/' . $slug . '-' . gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
		$copy = self::copy_theme( $orig, $dir, $replacer );
		if ( is_wp_error( $copy ) ) {
			self::delete_dir( $dir );
			return $copy;
		}
		if ( ! $copy['changed'] ) {
			self::delete_dir( $dir );
			return new WP_Error( 'tfmu_nothing', 'El tema no contiene el dominio antiguo: no hace falta aplicar nada.' );
		}

		$previous = self::get( $slug );
		$user     = wp_get_current_user();
		$all      = self::all();
		$all[ $slug ] = array(
			'slug'     => $slug,
			'dir'      => $dir,
			'orig_dir' => $orig,
			'pairs'    => $replacer->pairs(),
			'files'    => $copy['files'],
			'changed'  => $copy['changed'],
			'count'    => $copy['count'],
			'date'     => current_time( 'mysql' ),
			'user'     => $user->user_login,
		);
		update_option( self::OPTION, $all, true );

		// Comprobación: el sitio debe seguir respondiendo con la copia en uso.
		$check = self::health_check();
		if ( 'error' === $check['status'] ) {
			if ( $previous ) {
				$all[ $slug ] = $previous;
			} else {
				unset( $all[ $slug ] );
			}
			update_option( self::OPTION, $all, true );
			self::delete_dir( $dir );
			return new WP_Error( 'tfmu_health', 'Se revirtió automáticamente: con la copia corregida el sitio respondió con error (' . $check['detail'] . '). El sitio quedó como estaba.' );
		}
		if ( $previous && ! empty( $previous['dir'] ) && $previous['dir'] !== $dir ) {
			self::delete_dir( $previous['dir'] );
		}

		TFMU_Store::save_run(
			array(
				'id'     => TFMU_Store::new_run_id( 't' ),
				'type'   => 'tiempo_real',
				'date'   => current_time( 'mysql' ),
				'user'   => $user->user_login,
				'pairs'  => $replacer->pairs(),
				'stats'  => array( 'files_changed' => count( $copy['changed'] ), 'coincidencias' => $copy['count'], 'tema' => $slug ),
				'log'    => array(),
				'status' => 'tiempo_real',
			)
		);
		TFMU_Store::clear_site_caches();

		return array(
			'slug'    => $slug,
			'changed' => $copy['changed'],
			'count'   => $copy['count'],
			'check'   => $check,
		);
	}

	public static function disable( $slug ) {
		$all = self::all();
		if ( isset( $all[ $slug ] ) ) {
			$dir = $all[ $slug ]['dir'];
			unset( $all[ $slug ] );
			update_option( self::OPTION, $all, true );
			self::delete_dir( $dir );
		}
		TFMU_Store::clear_site_caches();
		return true;
	}

	/* =====================================================================
	 * Copia del tema
	 * ===================================================================== */

	private static function copy_theme( $orig, $dir, TFMU_Replacer $replacer ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'tfmu_copy', 'No se pudo crear la carpeta de la copia.' );
		}
		$files   = array();
		$changed = array();
		$count   = 0;
		$total   = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $orig, FilesystemIterator::SKIP_DOTS ),
				function ( $current ) {
					return ! ( $current->isDir() && in_array( $current->getFilename(), self::SKIP, true ) );
				}
			),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $item ) {
			$src = wp_normalize_path( $item->getPathname() );
			$rel = ltrim( substr( $src, strlen( $orig ) ), '/' );
			$dst = $dir . '/' . $rel;
			if ( $item->isDir() ) {
				if ( ! wp_mkdir_p( $dst ) ) {
					return new WP_Error( 'tfmu_copy', 'No se pudo copiar la carpeta ' . $rel );
				}
				continue;
			}
			$total += $item->getSize();
			if ( $total > self::MAX_SIZE ) {
				return new WP_Error( 'tfmu_copy', 'El tema es demasiado grande para copiarlo (más de 80 MB).' );
			}
			$ext = strtolower( pathinfo( $src, PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::TEXT_EXT, true ) ) {
				$content = file_get_contents( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false === $content ) {
					return new WP_Error( 'tfmu_copy', 'No se pudo leer ' . $rel );
				}
				$hits = $replacer->count( $content );
				if ( $hits ) {
					$new = $replacer->replace_text( $content );
					if ( null === $new ) {
						return new WP_Error( 'tfmu_copy', 'No se pudo procesar ' . $rel );
					}
					if ( in_array( $ext, array( 'php', 'phtml', 'inc' ), true ) && self::php_parses( $content ) && ! self::php_parses( $new ) ) {
						return new WP_Error( 'tfmu_copy', 'No se aplicó: el cambio rompería el código PHP de ' . $rel );
					}
					$content   = $new;
					$changed[] = $rel;
					$count    += $hits;
				}
				if ( false === file_put_contents( $dst, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					return new WP_Error( 'tfmu_copy', 'No se pudo escribir la copia de ' . $rel );
				}
			} elseif ( ! @copy( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new WP_Error( 'tfmu_copy', 'No se pudo copiar ' . $rel );
			}
			// Firma del original: si cambia, la copia deja de usarse.
			if ( in_array( $ext, array( 'php', 'phtml', 'inc' ), true ) || in_array( $rel, $changed, true ) ) {
				clearstatcache( true, $src );
				$files[ $rel ] = array( 'size' => filesize( $src ), 'mtime' => filemtime( $src ) );
			}
		}
		return array( 'files' => $files, 'changed' => $changed, 'count' => $count );
	}

	private static function php_parses( $code ) {
		if ( ! defined( 'TOKEN_PARSE' ) ) {
			return true;
		}
		try {
			token_get_all( $code, TOKEN_PARSE );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Impide que la copia se pueda abrir desde el navegador. */
	private static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	private static function delete_dir( $dir ) {
		$dir = wp_normalize_path( (string) $dir );
		if ( ! $dir || ! is_dir( $dir ) || 0 !== strpos( $dir, self::base_dir() . '/' ) ) {
			return; // Nunca se borra nada fuera de la carpeta de copias.
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $item ) {
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Visita la portada como un visitante. Un error 500 o la pantalla de "error crítico"
	 * significa que la copia no sirve. Si el servidor no deja hacer la visita, no se
	 * revierte (no hay evidencia de error) y se avisa para comprobar a mano.
	 */
	public static function health_check() {
		$url      = add_query_arg( 'tfmu_check', wp_generate_password( 6, false, false ), home_url( '/' ) );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => false,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 'unknown', 'detail' => $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code >= 500 || false !== stripos( $body, 'critical error' ) || false !== stripos( $body, 'error crítico' ) || false !== stripos( $body, 'error cr&iacute;tico' ) ) {
			return array( 'status' => 'error', 'detail' => 'código ' . $code );
		}
		return array( 'status' => 'ok', 'detail' => 'código ' . $code );
	}
}
