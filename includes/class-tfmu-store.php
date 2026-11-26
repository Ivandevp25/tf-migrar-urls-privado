<?php
/**
 * Backups, history, runtime settings and the whitelist of database sources.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Store {

	const DB_VERSION  = '1';
	const MAX_HISTORY = 40;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'tfmu_backup';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id varchar(40) NOT NULL,
				item_type varchar(10) NOT NULL,
				item_table varchar(64) NOT NULL DEFAULT '',
				item_column varchar(64) NOT NULL DEFAULT '',
				item_pk bigint(20) unsigned NOT NULL DEFAULT 0,
				item_path text NULL,
				old_value longtext NULL,
				new_hash char(40) NOT NULL DEFAULT '',
				restored tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY run_id (run_id)
			) {$charset};"
		);
		update_option( 'tfmu_db_version', self::DB_VERSION, false );
		add_option( 'tfmu_runtime_enabled', '1', '', false );
	}

	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( 'tfmu_db_version' ) ) {
			self::install();
		}
	}

	/**
	 * Database places that can be scanned and changed. Users, passwords and
	 * other plugins' private tables are deliberately not listed.
	 *
	 * @return array<string,array{pk:string,cols:string[]}>
	 */
	public static function sources() {
		return array(
			'posts'         => array( 'pk' => 'ID', 'cols' => array( 'post_content', 'post_excerpt' ) ),
			'postmeta'      => array( 'pk' => 'meta_id', 'cols' => array( 'meta_value' ) ),
			'options'       => array( 'pk' => 'option_id', 'cols' => array( 'option_value' ) ),
			'termmeta'      => array( 'pk' => 'meta_id', 'cols' => array( 'meta_value' ) ),
			'term_taxonomy' => array( 'pk' => 'term_taxonomy_id', 'cols' => array( 'description' ) ),
			'comments'      => array( 'pk' => 'comment_ID', 'cols' => array( 'comment_content', 'comment_author_url' ) ),
			'commentmeta'   => array( 'pk' => 'meta_id', 'cols' => array( 'meta_value' ) ),
		);
	}

	public static function table_name( $logical ) {
		global $wpdb;
		$sources = self::sources();
		return isset( $sources[ $logical ] ) ? $wpdb->$logical : '';
	}

	public static function valid_source( $logical, $column ) {
		$sources = self::sources();
		return isset( $sources[ $logical ] ) && in_array( $column, $sources[ $logical ]['cols'], true );
	}

	/* ---------- Code locations ---------- */

	/**
	 * @return array<int,array{dir:string,group:string}>
	 */
	public static function code_roots() {
		// Carpetas reales del tema (sin la copia de "tiempo real"), para revisar siempre el original.
		$roots = array( array( 'dir' => TFMU_Shadow::original_dir( get_stylesheet() ), 'group' => 'theme' ) );
		if ( get_template() !== get_stylesheet() ) {
			$roots[] = array( 'dir' => TFMU_Shadow::original_dir( get_template() ), 'group' => 'theme' );
		}
		$roots[] = array( 'dir' => WP_PLUGIN_DIR, 'group' => 'plugins' );
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$roots[] = array( 'dir' => WPMU_PLUGIN_DIR, 'group' => 'mu' );
		}
		return $roots;
	}

	public static function wp_config_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$parent = dirname( ABSPATH ) . '/wp-config.php';
		return ( file_exists( $parent ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) ? $parent : '';
	}

	/** A file may only be edited when it lives inside the theme, plugins or mu-plugins folders. */
	public static function editable_path( $path ) {
		$real = realpath( (string) $path );
		if ( ! $real || ! is_file( $real ) ) {
			return false;
		}
		$own = realpath( TFMU_DIR );
		if ( $own && 0 === strpos( $real, $own . DIRECTORY_SEPARATOR ) ) {
			return false;
		}
		foreach ( self::code_roots() as $root ) {
			$dir = realpath( $root['dir'] );
			if ( $dir && 0 === strpos( $real, $dir . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}
		return false;
	}

	public static function relative_path( $path ) {
		$base = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$path = wp_normalize_path( $path );
		if ( 0 === strpos( $path, $base . '/' ) ) {
			return substr( $path, strlen( $base ) + 1 );
		}
		$content = wp_normalize_path( dirname( WP_CONTENT_DIR ) );
		return 0 === strpos( $path, $content . '/' ) ? substr( $path, strlen( $content ) + 1 ) : $path;
	}

	/* ---------- Runtime correction ---------- */

	public static function runtime_enabled() {
		return '1' === (string) get_option( 'tfmu_runtime_enabled', '1' );
	}

	/** @return array<int,array{from:string,to:string}> */
	public static function runtime_pairs() {
		$pairs = get_option( 'tfmu_runtime_pairs', array() );
		return is_array( $pairs ) ? array_values( $pairs ) : array();
	}

	public static function add_runtime_pairs( array $pairs ) {
		$current = self::runtime_pairs();
		$keys    = array();
		foreach ( $current as $pair ) {
			$keys[ $pair['from'] ] = true;
		}
		foreach ( $pairs as $pair ) {
			if ( ! isset( $keys[ $pair['from'] ] ) ) {
				$current[]               = array( 'from' => $pair['from'], 'to' => $pair['to'] );
				$keys[ $pair['from'] ] = true;
			}
		}
		update_option( 'tfmu_runtime_pairs', $current, true );
	}

	public static function remove_runtime_pair( $from ) {
		$pairs = array_values(
			array_filter(
				self::runtime_pairs(),
				function ( $pair ) use ( $from ) {
					return $pair['from'] !== $from;
				}
			)
		);
		update_option( 'tfmu_runtime_pairs', $pairs, true );
	}

	/* ---------- Pairs typed in the form ---------- */

	public static function last_pairs() {
		$pairs = get_option( 'tfmu_last_pairs', array() );
		if ( is_array( $pairs ) && $pairs ) {
			return $pairs;
		}
		return array(
			array( 'from' => 'https://dev-transforma.scrd.gov.co/', 'to' => 'https://transforma.scrd.gov.co/' ),
			array( 'from' => 'https://dev-moodle-transforma.scrd.gov.co/', 'to' => 'https://moodle-transforma.scrd.gov.co/' ),
		);
	}

	/* ---------- History ---------- */

	public static function history() {
		$history = get_option( 'tfmu_history', array() );
		return is_array( $history ) ? $history : array();
	}

	public static function get_run( $run_id ) {
		foreach ( self::history() as $run ) {
			if ( $run['id'] === $run_id ) {
				return $run;
			}
		}
		return null;
	}

	public static function save_run( array $run ) {
		$history = self::history();
		$found   = false;
		foreach ( $history as $index => $item ) {
			if ( $item['id'] === $run['id'] ) {
				$history[ $index ] = $run;
				$found             = true;
				break;
			}
		}
		if ( ! $found ) {
			array_unshift( $history, $run );
		}
		$removed = array_slice( $history, self::MAX_HISTORY );
		$history = array_slice( $history, 0, self::MAX_HISTORY );
		update_option( 'tfmu_history', $history, false );
		foreach ( $removed as $old ) {
			self::delete_backup( $old['id'] );
		}
	}

	public static function new_run_id( $prefix = 'm' ) {
		return $prefix . gmdate( 'YmdHis' ) . strtolower( wp_generate_password( 5, false, false ) );
	}

	/* ---------- Backup rows ---------- */

	public static function add_backup( array $row ) {
		global $wpdb;
		$ok = $wpdb->insert(
			self::table(),
			array(
				'run_id'      => $row['run_id'],
				'item_type'   => $row['item_type'],
				'item_table'  => isset( $row['item_table'] ) ? $row['item_table'] : '',
				'item_column' => isset( $row['item_column'] ) ? $row['item_column'] : '',
				'item_pk'     => isset( $row['item_pk'] ) ? (int) $row['item_pk'] : 0,
				'item_path'   => isset( $row['item_path'] ) ? $row['item_path'] : null,
				'old_value'   => $row['old_value'],
				'new_hash'    => $row['new_hash'],
				'restored'    => isset( $row['restored'] ) ? (int) $row['restored'] : 0,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function delete_backup_row( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	public static function delete_backup( $run_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'run_id' => $run_id ), array( '%s' ) );
	}

	/** @return int[] */
	public static function pending_backup_ids( $run_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE run_id = %s AND restored = 0 ORDER BY id ASC", $run_id ) ) );
	}

	public static function backup_row( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
	}

	public static function mark_restored( $id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'restored' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
	}

	public static function backup_count( $run_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id = %s", $run_id ) );
	}

	/* ---------- Caches ---------- */

	public static function flush_db_item_cache( $logical, $ref ) {
		switch ( $logical ) {
			case 'posts':
				clean_post_cache( (int) $ref );
				break;
			case 'postmeta':
				wp_cache_delete( (int) $ref, 'post_meta' );
				clean_post_cache( (int) $ref );
				break;
			case 'options':
				wp_cache_delete( (string) $ref, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				break;
			case 'termmeta':
				wp_cache_delete( (int) $ref, 'term_meta' );
				break;
			case 'term_taxonomy':
				clean_term_cache( (int) $ref );
				break;
			case 'comments':
				clean_comment_cache( (int) $ref );
				break;
			case 'commentmeta':
				wp_cache_delete( (int) $ref, 'comment_meta' );
				break;
		}
	}

	/** Elementor regenerates its CSS files with the new URLs. */
	public static function clear_site_caches() {
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		wp_cache_flush();
	}
}
