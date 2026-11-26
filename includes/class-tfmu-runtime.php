<?php
/**
 * "Corrección al vuelo": while a code file still contains the old domain
 * (because the server does not allow writing it), the domain is replaced in
 * everything WordPress sends out: pages, AJAX/REST responses, redirects,
 * e-mails and server-side requests. Nothing is stored; admin screens are
 * left untouched so the scanner always sees the real data.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Runtime {

	/** @var TFMU_Replacer|null */
	private static $replacer = null;

	/** @var bool */
	private static $in_request = false;

	public static function boot() {
		if ( ! TFMU_Store::runtime_enabled() ) {
			return;
		}
		$pairs = TFMU_Store::runtime_pairs();
		if ( ! $pairs ) {
			return;
		}
		self::$replacer = new TFMU_Replacer( $pairs );
		if ( ! self::$replacer->has_pairs() ) {
			return;
		}

		add_action( 'init', array( __CLASS__, 'start_buffer' ), PHP_INT_MIN );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_old_hosts' ) );
		add_filter( 'wp_redirect', array( __CLASS__, 'filter_redirect' ), PHP_INT_MAX );
		add_filter( 'wp_mail', array( __CLASS__, 'filter_mail' ), PHP_INT_MAX );
		add_filter( 'pre_http_request', array( __CLASS__, 'filter_http_request' ), 10, 3 );
	}

	private static function should_buffer() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 0 !== strpos( $action, 'tfmu_' ); // The plugin's own screens must show the real values.
		}
		return ! is_admin();
	}

	public static function start_buffer() {
		if ( self::should_buffer() ) {
			ob_start( array( __CLASS__, 'filter_output' ) );
		}
	}

	/**
	 * @param string $buffer Output about to be sent.
	 */
	public static function filter_output( $buffer ) {
		if ( '' === $buffer || ! self::$replacer || ! self::$replacer->contains_any( $buffer ) ) {
			return $buffer;
		}
		foreach ( headers_list() as $header ) {
			$lower = strtolower( $header );
			if ( 0 === strpos( $lower, 'content-encoding:' ) ) {
				return $buffer; // Already compressed by another plugin.
			}
			if ( 0 === strpos( $lower, 'content-type:' ) && ! preg_match( '#text/|json|javascript|xml#', $lower ) ) {
				return $buffer; // Images, PDFs and other downloads stay untouched.
			}
		}
		$result = self::$replacer->replace_text( $buffer );
		return null === $result ? $buffer : $result;
	}

	public static function allow_old_hosts( $hosts ) {
		foreach ( self::$replacer->hosts() as $host ) {
			$hosts[] = preg_replace( '/:\d+$/', '', $host );
		}
		return $hosts;
	}

	public static function filter_redirect( $location ) {
		$result = self::$replacer->replace_text( (string) $location );
		return null === $result ? $location : $result;
	}

	public static function filter_mail( $args ) {
		foreach ( array( 'subject', 'message' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
				$result       = self::$replacer->replace_text( $args[ $key ] );
				$args[ $key ] = null === $result ? $args[ $key ] : $result;
			}
		}
		return $args;
	}

	/**
	 * Server-side calls to the old domain are sent to the new one.
	 */
	public static function filter_http_request( $pre, $args, $url ) {
		if ( false !== $pre || self::$in_request ) {
			return $pre;
		}
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( ! $host || ! self::$replacer->count( $host ) ) {
			return $pre;
		}
		$new_url = self::$replacer->replace_text( $url );
		if ( null === $new_url || $new_url === $url ) {
			return $pre;
		}
		self::$in_request = true;
		$response         = wp_remote_request( $new_url, $args );
		self::$in_request = false;
		return $response;
	}
}
