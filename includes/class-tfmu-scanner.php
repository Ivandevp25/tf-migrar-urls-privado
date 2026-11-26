<?php
/**
 * Scans the database and the theme/plugin code in small steps so the admin
 * screen can show a progress bar without hitting PHP time limits.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Scanner {

	const DB_BATCH      = 100;
	const TIME_BUDGET   = 2.0;
	const MAX_FILE_SIZE = 3145728;
	const EXTENSIONS    = array( 'php', 'js', 'css', 'html', 'htm', 'json', 'txt', 'inc', 'twig', 'xml', 'phtml', 'tpl' );
	const SKIP_DIRS     = array( '.git', '.svn', 'node_modules' );

	/** Order and titles of the result groups. */
	public static function groups() {
		return array(
			'content'   => '📄 Páginas y entradas',
			'elementor' => '🧩 Diseños de Elementor',
			'menus'     => '🧭 Menús',
			'options'   => '⚙️ Ajustes del sitio y de plugins',
			'otros'     => '🗂️ Categorías y comentarios',
			'theme'     => '💻 Código del tema (functions.php y otros archivos)',
			'plugins'   => '🔌 Código de plugins',
			'mu'        => '🔌 Plugins obligatorios (mu-plugins)',
			'config'    => '🔒 wp-config.php (solo informe)',
		);
	}

	private static function phases() {
		return array(
			array( 'key' => 'posts', 'label' => 'Revisando páginas y entradas' ),
			array( 'key' => 'postmeta', 'label' => 'Revisando diseños de Elementor, menús y campos' ),
			array( 'key' => 'options', 'label' => 'Revisando ajustes del sitio y de plugins' ),
			array( 'key' => 'termmeta', 'label' => 'Revisando categorías' ),
			array( 'key' => 'term_taxonomy', 'label' => 'Revisando descripciones de categorías' ),
			array( 'key' => 'comments', 'label' => 'Revisando comentarios' ),
			array( 'key' => 'commentmeta', 'label' => 'Revisando datos de comentarios' ),
			array( 'key' => 'files_list', 'label' => 'Listando archivos del tema y de los plugins' ),
			array( 'key' => 'files_scan', 'label' => 'Revisando archivos de código' ),
		);
	}

	private static function state_key() {
		return 'tfmu_scan_' . get_current_user_id();
	}

	public static function get_state() {
		$state = get_option( self::state_key() );
		return is_array( $state ) ? $state : null;
	}

	private static function save_state( array $state ) {
		update_option( self::state_key(), $state, false );
	}

	public static function start( TFMU_Replacer $replacer ) {
		$state = array(
			'pairs'      => $replacer->pairs(),
			'phase'      => 0,
			'cursor'     => 0,
			'max_pk'     => null,
			'files'      => array(),
			'file_index' => 0,
			'items'      => array(),
			'done'       => false,
			'started'    => time(),
		);
		self::save_state( $state );
		return self::progress( $state );
	}

	public static function step() {
		$state = self::get_state();
		if ( ! $state ) {
			return new WP_Error( 'tfmu_no_scan', 'No hay un rastreo en curso. Vuelve a pulsar Rastrear.' );
		}
		$replacer = new TFMU_Replacer( $state['pairs'] );
		$deadline = microtime( true ) + self::TIME_BUDGET;
		$phases   = self::phases();

		while ( ! $state['done'] && microtime( true ) < $deadline ) {
			$phase = $phases[ $state['phase'] ]['key'];
			if ( 'files_list' === $phase ) {
				$state['files'] = self::list_files();
				self::next_phase( $state );
			} elseif ( 'files_scan' === $phase ) {
				self::scan_files( $state, $replacer, $deadline );
			} else {
				self::scan_table( $state, $phase, $replacer, $deadline );
			}
		}
		self::save_state( $state );
		return self::progress( $state );
	}

	private static function next_phase( array &$state ) {
		$state['phase']++;
		$state['cursor'] = 0;
		$state['max_pk'] = null;
		if ( $state['phase'] >= count( self::phases() ) ) {
			$state['done']  = true;
			$state['phase'] = count( self::phases() ) - 1;
		}
	}

	/* ---------- Database ---------- */

	private static function scan_table( array &$state, $logical, TFMU_Replacer $replacer, $deadline ) {
		global $wpdb;
		$sources = TFMU_Store::sources();
		$source  = $sources[ $logical ];
		$table   = TFMU_Store::table_name( $logical );
		$pk      = $source['pk'];

		if ( null === $state['max_pk'] ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$state['max_pk'] = (int) $wpdb->get_var( "SELECT MAX({$pk}) FROM {$table}" );
		}

		$likes = array();
		$args  = array( (int) $state['cursor'] );
		foreach ( $source['cols'] as $col ) {
			foreach ( $replacer->hosts() as $host ) {
				$likes[] = "t.{$col} LIKE %s";
				$args[]  = '%' . $wpdb->esc_like( $host ) . '%';
			}
		}
		$cols  = 't.' . implode( ', t.', $source['cols'] );
		$where = '(' . implode( ' OR ', $likes ) . ')';

		switch ( $logical ) {
			case 'posts':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.post_title AS ref_title, t.post_type AS ref_type, t.ID AS ref_id
					FROM {$table} t WHERE t.{$pk} > %d AND t.post_type NOT IN ('revision','auto-draft') AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			case 'postmeta':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.meta_key AS ref_key, t.post_id AS ref_id, p.post_title AS ref_title, p.post_type AS ref_type
					FROM {$table} t LEFT JOIN {$wpdb->posts} p ON p.ID = t.post_id
					WHERE t.{$pk} > %d AND ( p.post_type IS NULL OR p.post_type NOT IN ('revision','auto-draft') ) AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			case 'options':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.option_name AS ref_key, t.option_name AS ref_id
					FROM {$table} t WHERE t.{$pk} > %d
					AND t.option_name NOT LIKE '\\_transient\\_%%' AND t.option_name NOT LIKE '\\_site\\_transient\\_%%' AND t.option_name NOT LIKE 'tfmu\\_%%'
					AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			case 'termmeta':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.meta_key AS ref_key, t.term_id AS ref_id FROM {$table} t WHERE t.{$pk} > %d AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			case 'term_taxonomy':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.taxonomy AS ref_key, t.term_id AS ref_id FROM {$table} t WHERE t.{$pk} > %d AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			case 'commentmeta':
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.meta_key AS ref_key, t.comment_id AS ref_id FROM {$table} t WHERE t.{$pk} > %d AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
				break;
			default: // comments
				$sql = "SELECT t.{$pk} AS pk, {$cols}, t.comment_ID AS ref_id FROM {$table} t WHERE t.{$pk} > %d AND {$where} ORDER BY t.{$pk} ASC LIMIT " . self::DB_BATCH;
		}

		while ( microtime( true ) < $deadline ) {
			$args[0] = (int) $state['cursor'];
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
			if ( empty( $rows ) ) {
				self::next_phase( $state );
				return;
			}
			foreach ( $rows as $row ) {
				$state['cursor'] = (int) $row['pk'];
				foreach ( $source['cols'] as $col ) {
					$count = $replacer->count( $row[ $col ] );
					if ( $count ) {
						$item = self::db_item( $logical, $col, $row, $count, $replacer );
						$state['items'][ $item['id'] ] = $item;
					}
				}
			}
			if ( count( $rows ) < self::DB_BATCH ) {
				self::next_phase( $state );
				return;
			}
		}
	}

	private static function db_item( $logical, $col, array $row, $count, TFMU_Replacer $replacer ) {
		$type  = isset( $row['ref_type'] ) ? (string) $row['ref_type'] : '';
		$key   = isset( $row['ref_key'] ) ? (string) $row['ref_key'] : '';
		$title = isset( $row['ref_title'] ) && '' !== trim( (string) $row['ref_title'] ) ? (string) $row['ref_title'] : '(sin título)';
		$group = 'otros';
		$label = '';
		$where = '';
		$link  = '';

		if ( 'posts' === $logical || 'postmeta' === $logical ) {
			if ( 'nav_menu_item' === $type ) {
				$group = 'menus';
			} elseif ( 'elementor_library' === $type || 0 === strpos( $key, '_elementor' ) ) {
				$group = 'elementor';
			} else {
				$group = 'content';
			}
			$type_object = $type ? get_post_type_object( $type ) : null;
			$type_label  = $type_object ? $type_object->labels->singular_name : ( $type ? $type : 'Contenido' );
			$label       = $title;
			$where       = 'posts' === $logical
				? sprintf( '%s #%d · %s', $type_label, $row['ref_id'], 'post_excerpt' === $col ? 'extracto' : 'contenido' )
				: sprintf( '%s #%d · campo %s', $type_label, $row['ref_id'], $key );
			if ( $row['ref_id'] && 'nav_menu_item' !== $type ) {
				$link = (string) get_edit_post_link( (int) $row['ref_id'], 'raw' );
			} elseif ( 'nav_menu_item' === $type ) {
				$link = admin_url( 'nav-menus.php' );
			}
		} elseif ( 'options' === $logical ) {
			$group = 'options';
			$label = $key;
			$where = 'Ajuste guardado (opción ' . $key . ')';
		} elseif ( 'termmeta' === $logical || 'term_taxonomy' === $logical ) {
			$term  = get_term( (int) $row['ref_id'] );
			$label = ( $term && ! is_wp_error( $term ) ) ? $term->name : 'Término #' . $row['ref_id'];
			$where = 'termmeta' === $logical ? 'Categoría · campo ' . $key : 'Categoría · descripción';
		} else {
			$label = 'Comentario #' . $row['ref_id'];
			$where = 'commentmeta' === $logical ? 'Comentario · campo ' . $key : ( 'comment_author_url' === $col ? 'Comentario · web del autor' : 'Comentario · texto' );
		}

		$value = (string) $row[ $col ];
		return array(
			'id'       => 'db:' . $logical . ':' . $col . ':' . $row['pk'],
			'kind'     => 'db',
			'group'    => $group,
			'table'    => $logical,
			'column'   => $col,
			'pk'       => (int) $row['pk'],
			'ref'      => $row['ref_id'],
			'label'    => $label,
			'where'    => $where,
			'link'     => $link,
			'count'    => $count,
			'editable' => true,
			'status'   => 'ok',
			'excerpt'  => self::excerpt( $value, $replacer ),
			'lines'    => array(),
		);
	}

	/* ---------- Files ---------- */

	/** @return array<int,array{path:string,group:string}> */
	private static function list_files() {
		$files = array();
		$seen  = array();
		$own   = realpath( TFMU_DIR );
		foreach ( TFMU_Store::code_roots() as $root ) {
			$dir = realpath( $root['dir'] );
			if ( ! $dir || ! is_dir( $dir ) ) {
				continue;
			}
			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveCallbackFilterIterator(
						new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
						function ( $current ) use ( $own ) {
							if ( $current->isDir() ) {
								$real = $current->getRealPath();
								return ! in_array( $current->getFilename(), self::SKIP_DIRS, true ) && $real !== $own;
							}
							return in_array( strtolower( $current->getExtension() ), self::EXTENSIONS, true );
						}
					),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $iterator as $file ) {
					$path = $file->getPathname();
					if ( isset( $seen[ $path ] ) ) {
						continue;
					}
					$seen[ $path ] = true;
					$files[]       = array( 'path' => $path, 'group' => $root['group'] );
				}
			} catch ( Exception $e ) {
				continue;
			}
		}
		$config = TFMU_Store::wp_config_path();
		if ( $config ) {
			$files[] = array( 'path' => $config, 'group' => 'config' );
		}
		return $files;
	}

	private static function scan_files( array &$state, TFMU_Replacer $replacer, $deadline ) {
		$total = count( $state['files'] );
		while ( $state['file_index'] < $total && microtime( true ) < $deadline ) {
			$entry = $state['files'][ $state['file_index'] ];
			$state['file_index']++;
			$path = $entry['path'];
			if ( ! is_readable( $path ) || filesize( $path ) > self::MAX_FILE_SIZE ) {
				continue;
			}
			$content = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$count   = $replacer->count( $content );
			if ( ! $count ) {
				continue;
			}
			$item = self::file_item( $entry, $content, $count, $replacer );
			$state['items'][ $item['id'] ] = $item;
		}
		if ( $state['file_index'] >= $total ) {
			$state['files'] = array(); // Free the stored list once it is no longer needed.
			self::next_phase( $state );
		}
	}

	private static function file_item( array $entry, $content, $count, TFMU_Replacer $replacer ) {
		$path     = $entry['path'];
		$relative = TFMU_Store::relative_path( $path );
		$is_config = 'config' === $entry['group'];
		$writable  = ! $is_config && is_writable( $path );
		$theme     = 'theme' === $entry['group'] ? TFMU_Shadow::slug_for_path( $path ) : '';
		$status    = $is_config ? 'report' : ( $writable ? 'ok' : 'readonly' );
		if ( 'readonly' === $status && $theme && TFMU_Shadow::is_active( $theme ) ) {
			$status = 'shadow';
		}
		$lines     = array();
		foreach ( preg_split( '/\r\n|\n|\r/', $content ) as $index => $line ) {
			if ( $replacer->count( $line ) ) {
				$lines[] = array( 'n' => $index + 1, 'text' => self::excerpt( $line, $replacer, 90 ) );
				if ( count( $lines ) >= 40 ) {
					break;
				}
			}
		}
		$label = basename( $path );
		if ( 'plugins' === $entry['group'] || 'mu' === $entry['group'] ) {
			$parts = explode( '/', wp_normalize_path( $relative ) );
			$slug  = array_search( 'plugins', $parts, true );
			$label = ( false !== $slug && isset( $parts[ $slug + 1 ] ) ? $parts[ $slug + 1 ] . ' › ' : '' ) . basename( $path );
		}
		return array(
			'id'       => 'file:' . md5( $path ),
			'kind'     => 'file',
			'group'    => $entry['group'],
			'path'     => $path,
			'label'    => $label,
			'where'    => $relative,
			'link'     => '',
			'count'    => $count,
			'editable' => ! $is_config,
			'status'   => $status,
			'theme'    => $theme,
			'excerpt'  => '',
			'lines'    => $lines,
		);
	}

	/* ---------- Helpers ---------- */

	private static function excerpt( $text, TFMU_Replacer $replacer, $radius = 80 ) {
		$text  = (string) $text;
		$match = $replacer->first_match( $text );
		if ( ! $match ) {
			return '';
		}
		$start   = max( 0, $match['offset'] - $radius );
		$length  = $match['length'] + 2 * $radius;
		$snippet = substr( $text, $start, $length );
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$snippet = mb_convert_encoding( $snippet, 'UTF-8', 'UTF-8' );
		}
		$snippet = trim( preg_replace( '/\s+/', ' ', $snippet ) );
		return ( $start > 0 ? '…' : '' ) . $snippet . ( $start + $length < strlen( $text ) ? '…' : '' );
	}

	private static function progress( array $state ) {
		$phases = self::phases();
		$index  = (int) $state['phase'];
		$key    = $phases[ $index ]['key'];
		$label  = $phases[ $index ]['label'];
		$db     = 7;

		if ( $state['done'] ) {
			$percent = 100;
			$label   = 'Rastreo terminado';
		} elseif ( $index < $db ) {
			$fraction = $state['max_pk'] ? min( 1, $state['cursor'] / max( 1, $state['max_pk'] ) ) : 0;
			$percent  = ( $index + $fraction ) / $db * 30;
		} elseif ( 'files_list' === $key ) {
			$percent = 32;
		} else {
			$total   = max( 1, count( $state['files'] ) );
			$percent = 35 + 65 * min( 1, $state['file_index'] / $total );
			$label  .= sprintf( ' (%d de %d)', $state['file_index'], count( $state['files'] ) );
		}

		$response = array(
			'done'    => (bool) $state['done'],
			'percent' => (int) floor( $percent ),
			'label'   => $label,
			'found'   => count( $state['items'] ),
		);
		if ( $state['done'] ) {
			$response['items']  = array_values( $state['items'] );
			$response['groups'] = self::groups();
			$response['pairs']  = $state['pairs'];
		}
		return $response;
	}
}
