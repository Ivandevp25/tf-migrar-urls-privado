<?php
/**
 * Domain replacement engine.
 *
 * Only the host changes: scheme, path, query and fragment are preserved.
 * Works on plain text, JSON (including escaped slashes), URL-encoded values
 * and PHP serialized data, whose string lengths are rebuilt so the data is
 * never corrupted.
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

final class TFMU_Replacer {

	/** @var array<int,array{from:string,to:string}> */
	private $pairs = array();

	/** @var string[] */
	private $patterns = array();

	/** @var string[] */
	private $replacements = array();

	/**
	 * @param array<int,array{from?:string,to?:string}> $pairs Old/new URL or domain pairs.
	 */
	public function __construct( array $pairs ) {
		foreach ( $pairs as $pair ) {
			$from = self::normalize_host( isset( $pair['from'] ) ? $pair['from'] : '' );
			$to   = self::normalize_host( isset( $pair['to'] ) ? $pair['to'] : '' );
			if ( '' === $from || '' === $to || $from === $to ) {
				continue;
			}
			$this->pairs[]        = array( 'from' => $from, 'to' => $to );
			$this->patterns[]     = self::pattern_for( $from );
			$this->replacements[] = $to;
		}
	}

	/**
	 * Accepts "https://dev-x.gov.co/", "//dev-x.gov.co", "dev-x.gov.co/ruta" or "dev-x.gov.co"
	 * and returns only the host ("dev-x.gov.co"), or '' when it is not a valid host.
	 */
	public static function normalize_host( $value ) {
		$value = strtolower( trim( (string) $value ) );
		$value = preg_replace( '#^[a-z][a-z0-9+.\-]*://#', '', $value );
		$value = ltrim( $value, '/' );
		$value = preg_replace( '#[/?\#\\\\].*$#', '', $value );
		$value = preg_replace( '#^[^@]*@#', '', $value );
		$value = trim( $value, '. ' );
		return preg_match( '/^[a-z0-9](?:[a-z0-9\-.]*[a-z0-9])?(?::\d{1,5})?$/', $value ) ? $value : '';
	}

	/**
	 * The host must not be part of a longer host: "dev-transforma.scrd.gov.co" never
	 * matches inside "x-dev-transforma.scrd.gov.co" or "dev-transforma.scrd.gov.co.uk".
	 * URL-encoded (%2F) and unicode-escaped (/) slashes before it are accepted.
	 */
	private static function pattern_for( $host ) {
		return '~(?:(?<=%2F)|(?<=%2f)|(?<=u002F)|(?<=u002f)|(?<![A-Za-z0-9.\-]))'
			. preg_quote( $host, '~' )
			. '(?![A-Za-z0-9\-]|\.[A-Za-z0-9])~i';
	}

	public function has_pairs() {
		return ! empty( $this->pairs );
	}

	/** @return array<int,array{from:string,to:string}> */
	public function pairs() {
		return $this->pairs;
	}

	/** @return string[] */
	public function hosts() {
		return array_column( $this->pairs, 'from' );
	}

	/** Cheap pre-check before running the regular expressions. */
	public function contains_any( $text ) {
		$text = (string) $text;
		foreach ( $this->pairs as $pair ) {
			if ( false !== stripos( $text, $pair['from'] ) ) {
				return true;
			}
		}
		return false;
	}

	public function count( $text ) {
		$text = (string) $text;
		if ( ! $this->contains_any( $text ) ) {
			return 0;
		}
		$total = 0;
		foreach ( $this->patterns as $pattern ) {
			$total += (int) preg_match_all( $pattern, $text );
		}
		return $total;
	}

	/**
	 * First match offset and the host found, for previews.
	 *
	 * @return array{offset:int,length:int}|null
	 */
	public function first_match( $text ) {
		$best = null;
		foreach ( $this->patterns as $pattern ) {
			if ( preg_match( $pattern, (string) $text, $m, PREG_OFFSET_CAPTURE ) && ( null === $best || $m[0][1] < $best['offset'] ) ) {
				$best = array( 'offset' => $m[0][1], 'length' => strlen( $m[0][0] ) );
			}
		}
		return $best;
	}

	/**
	 * Plain text, HTML, JS, PHP or JSON.
	 *
	 * @return string|null Null when the regular expression engine fails.
	 */
	public function replace_text( $text ) {
		$text = (string) $text;
		if ( ! $this->contains_any( $text ) ) {
			return $text;
		}
		$result = preg_replace( $this->patterns, $this->replacements, $text );
		return null === $result ? null : $result;
	}

	/**
	 * A raw database value: serialized data is rebuilt token by token.
	 *
	 * @return string|null Null when the value cannot be changed safely.
	 */
	public function replace_value( $raw ) {
		$raw = (string) $raw;
		if ( ! $this->contains_any( $raw ) ) {
			return $raw;
		}
		if ( self::looks_serialized( $raw ) ) {
			if ( ! self::unserializes( $raw ) ) {
				return null; // Already corrupted: never touch it.
			}
			return $this->replace_serialized( $raw );
		}
		return $this->replace_text( $raw );
	}

	public static function looks_serialized( $value ) {
		$value = trim( (string) $value );
		if ( function_exists( 'is_serialized' ) ) {
			return is_serialized( $value );
		}
		if ( 'N;' === $value ) {
			return true;
		}
		return (bool) preg_match( '/^(?:[aOCsE]:\d+:|[idb]:[^;]*;$)/', $value ) && in_array( substr( $value, -1 ), array( ';', '}' ), true );
	}

	public static function unserializes( $value ) {
		$value = trim( (string) $value );
		if ( 'b:0;' === $value ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return false !== @unserialize( $value, array( 'allowed_classes' => false ) );
	}

	/**
	 * Walks the serialized string without instantiating any class and rewrites
	 * every s:N:"…"; with its new byte length. Nested serialized strings are
	 * handled recursively. Custom-serialized objects (C:) that contain the
	 * domain are rejected because their payload cannot be rebuilt safely.
	 *
	 * @return string|null
	 */
	private function replace_serialized( $s, $depth = 0 ) {
		if ( $depth > 8 ) {
			return null;
		}
		$len = strlen( $s );
		$pos = 0;
		$out = '';
		while ( $pos < $len ) {
			$c = $s[ $pos ];
			if ( 's' === $c ) {
				if ( ! preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$n     = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				if ( $start + $n + 2 > $len || '";' !== substr( $s, $start + $n, 2 ) ) {
					return null;
				}
				$content = substr( $s, $start, $n );
				if ( $this->contains_any( $content ) ) {
					$content = self::looks_serialized( $content ) && self::unserializes( $content )
						? $this->replace_serialized( trim( $content ), $depth + 1 )
						: $this->replace_text( $content );
					if ( null === $content ) {
						return null;
					}
				}
				$out .= 's:' . strlen( $content ) . ':"' . $content . '";';
				$pos  = $start + $n + 2;
			} elseif ( 'a' === $c ) {
				if ( ! preg_match( '/\Ga:\d+:\{/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$out .= $m[0];
				$pos += strlen( $m[0] );
			} elseif ( 'O' === $c ) {
				if ( ! preg_match( '/\GO:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$start = $pos + strlen( $m[0] ) + (int) $m[1];
				if ( ! preg_match( '/\G":\d+:\{/', $s, $m2, 0, $start ) ) {
					return null;
				}
				$out .= substr( $s, $pos, $start - $pos ) . $m2[0];
				$pos  = $start + strlen( $m2[0] );
			} elseif ( 'C' === $c ) {
				if ( ! preg_match( '/\GC:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$start = $pos + strlen( $m[0] ) + (int) $m[1];
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $start ) ) {
					return null;
				}
				$data_start = $start + strlen( $m2[0] );
				$data_end   = $data_start + (int) $m2[1];
				if ( $data_end >= $len || '}' !== $s[ $data_end ] ) {
					return null;
				}
				if ( $this->contains_any( substr( $s, $data_start, $data_end - $data_start ) ) ) {
					return null;
				}
				$out .= substr( $s, $pos, $data_end + 1 - $pos );
				$pos  = $data_end + 1;
			} elseif ( 'E' === $c ) {
				if ( ! preg_match( '/\GE:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$end = $pos + strlen( $m[0] ) + (int) $m[1];
				if ( '";' !== substr( $s, $end, 2 ) ) {
					return null;
				}
				$out .= substr( $s, $pos, $end + 2 - $pos );
				$pos  = $end + 2;
			} elseif ( '}' === $c ) {
				$out .= '}';
				$pos++;
			} elseif ( 'N' === $c ) {
				if ( ';' !== substr( $s, $pos + 1, 1 ) ) {
					return null;
				}
				$out .= 'N;';
				$pos += 2;
			} elseif ( false !== strpos( 'idbrR', $c ) ) {
				if ( ! preg_match( '/\G[idbrR]:[^;]*;/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$out .= $m[0];
				$pos += strlen( $m[0] );
			} elseif ( ctype_space( $c ) ) {
				$out .= $c;
				$pos++;
			} else {
				return null;
			}
		}
		return self::unserializes( $out ) ? $out : null;
	}
}
