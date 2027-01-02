<?php
/**
 * The save-time check for a regular-expression rule (SPEC §9 Pattern, F13).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * A pure function of the pattern as typed: no storage, no request handling.
 * It allows a small set of operators so a pattern cannot stall the site (P2) and the rule for what a pattern may contain is one that can be stated (P5).
 */
final class Pattern {

	/**
	 * The most characters a pattern may have.
	 */
	public const MAX_LENGTH = 200;

	/**
	 * The most repeats a quantifier may allow.
	 */
	public const MAX_REPEAT = 100;

	/**
	 * The most match steps one pattern may take on a request, set by `(*LIMIT_MATCH)`.
	 */
	public const MATCH_LIMIT = 10000;

	/**
	 * Pattern rules skipped on this request because matching failed: id => PCRE error.
	 *
	 * @var array<int, int>
	 */
	private static $skipped = array();

	/**
	 * Checks a pattern the owner is about to save.
	 *
	 * @param string $pattern The pattern as typed.
	 * @return true|WP_Error True when it may be saved, otherwise the refusal and its reason.
	 */
	public static function check( string $pattern ) {
		if ( '' === $pattern ) {
			return self::refuse( 'empty', __( 'A pattern cannot be empty', 'performant-redirects' ) );
		}
		if ( mb_strlen( $pattern ) > self::MAX_LENGTH ) {
			/* translators: %d: the most characters a pattern may have. */
			return self::refuse( 'length', sprintf( __( 'A pattern may have at most %d characters', 'performant-redirects' ), self::MAX_LENGTH ) );
		}
		$syntax = self::scan( $pattern );
		if ( is_wp_error( $syntax ) ) {
			return $syntax;
		}
		return self::compile( $pattern );
	}

	/**
	 * Reads the pattern once, left to right, outside classes.
	 *
	 * @param string $pattern The pattern.
	 * @return true|WP_Error
	 */
	private static function scan( string $pattern ) {
		$length = strlen( $pattern );
		$quant  = array( false ); // Per open group: does it contain a quantifier.
		$prev   = false;          // Is the last item a closed group that contains a quantifier.
		$i      = 0;
		while ( $i < $length ) {
			$char = $pattern[ $i ];
			$step = 1;
			$was  = $prev;
			$prev = false;
			if ( '\\' === $char ) {
				$step = 2;
				$err  = self::escape( $pattern[ $i + 1 ] ?? '' );
			} elseif ( '[' === $char ) {
				$step = self::class_length( $pattern, $i );
				$err  = null;
			} elseif ( '(' === $char ) {
				$err     = self::open_group( $pattern, $i, $step );
				$quant[] = false;
			} elseif ( ')' === $char ) {
				$err = self::close_group( $quant, $prev );
			} else {
				$err = self::quantifier( $pattern, $i, $step, $was, $quant );
			}
			if ( is_wp_error( $err ) ) {
				return $err;
			}
			$i += $step;
		}
		return 1 === count( $quant ) ? true : self::refuse( 'compile', __( 'A parenthesis is not closed', 'performant-redirects' ) );
	}

	/**
	 * Refuses back-references; any other escape is left to the compile test.
	 *
	 * @param string $next The character after the backslash.
	 * @return WP_Error|null
	 */
	private static function escape( string $next ): ?WP_Error {
		if ( ( $next >= '1' && $next <= '9' && 1 === strlen( $next ) ) || 'k' === $next || 'g' === $next ) {
			return self::refuse( 'backreference', __( 'Back-references such as \1 are not allowed in a pattern', 'performant-redirects' ) );
		}
		return null;
	}

	/**
	 * Length of a class `[...]` starting at $start, so its characters are not read as operators.
	 *
	 * @param string $pattern The pattern.
	 * @param int    $start   Position of the `[`.
	 * @return int
	 */
	private static function class_length( string $pattern, int $start ): int {
		$length = strlen( $pattern );
		$i      = $start + 1;
		if ( $i < $length && '^' === $pattern[ $i ] ) {
			++$i;
		}
		if ( $i < $length && ']' === $pattern[ $i ] ) {
			++$i; // A first ] is a literal.
		}
		while ( $i < $length ) {
			if ( '\\' === $pattern[ $i ] ) {
				$i += 2;
			} elseif ( '[' === $pattern[ $i ] && ':' === ( $pattern[ $i + 1 ] ?? '' ) && false !== strpos( $pattern, ':]', $i + 2 ) ) {
				$i = strpos( $pattern, ':]', $i + 2 ) + 2;
			} elseif ( ']' === $pattern[ $i ] ) {
				return $i + 1 - $start;
			} else {
				++$i;
			}
		}
		return $length - $start;
	}

	/**
	 * Allows `(` and `(?:`; refuses every other `(?` form and `(*` verbs.
	 *
	 * @param string $pattern The pattern.
	 * @param int    $i       Position of the `(`.
	 * @param int    $step    Set to the characters the group opening takes.
	 * @return WP_Error|null
	 */
	private static function open_group( string $pattern, int $i, int &$step ): ?WP_Error {
		$next = $pattern[ $i + 1 ] ?? '';
		if ( '*' === $next ) {
			return self::refuse( 'group', __( 'Verbs such as (*FAIL) are not allowed in a pattern', 'performant-redirects' ) );
		}
		if ( '?' !== $next ) {
			return null;
		}
		$form  = substr( $pattern, $i + 2, 2 );
		$first = $form[0] ?? '';
		if ( ':' === $first ) {
			$step = 3;
			return null;
		}
		if ( in_array( $first, array( '=', '!' ), true ) || in_array( $form, array( '<=', '<!' ), true ) ) {
			return self::refuse( 'lookaround', __( 'Look-ahead and look-behind groups such as (?= are not allowed in a pattern', 'performant-redirects' ) );
		}
		return self::refuse( 'group', __( 'Only plain groups ( ) and (?: ) are allowed in a pattern; named, atomic, conditional and comment groups and inline flags are not', 'performant-redirects' ) );
	}

	/**
	 * Closes a group and passes "contains a quantifier" up to the group around it.
	 *
	 * @param bool[] $quant Open groups' flags.
	 * @param bool   $prev  Set to whether the closed group contains a quantifier.
	 * @return WP_Error|null
	 */
	private static function close_group( array &$quant, bool &$prev ): ?WP_Error {
		if ( count( $quant ) < 2 ) {
			return self::refuse( 'compile', __( 'A closing parenthesis has no opening one', 'performant-redirects' ) );
		}
		$prev                         = array_pop( $quant );
		$quant[ count( $quant ) - 1 ] = $quant[ count( $quant ) - 1 ] || $prev;
		return null;
	}

	/**
	 * Checks a quantifier at $i (`?`, `*`, `+`, `{m,n}`); any other character is a literal.
	 *
	 * @param string $pattern The pattern.
	 * @param int    $i       Position.
	 * @param int    $step    Set to the characters the quantifier takes.
	 * @param bool   $was     Was the item before a closed group that contains a quantifier.
	 * @param bool[] $quant   Open groups' flags.
	 * @return WP_Error|null
	 */
	private static function quantifier( string $pattern, int $i, int &$step, bool $was, array &$quant ): ?WP_Error {
		$char = $pattern[ $i ];
		$max  = null;
		if ( '{' === $char && preg_match( '/\G\{(\d+)(,(\d*))?\}/', $pattern, $m, 0, $i ) ) {
			$step = strlen( $m[0] );
			$max  = isset( $m[2] ) ? ( '' === ( $m[3] ?? '' ) ? PHP_INT_MAX : (int) $m[3] ) : (int) $m[1];
			$max  = max( $max, (int) $m[1] );
		} elseif ( '?' === $char || '*' === $char || '+' === $char ) {
			$max = 0;
		} else {
			return null;
		}
		if ( $max > self::MAX_REPEAT ) {
			/* translators: %d: the most repeats a quantifier may allow. */
			return self::refuse( 'repeat', sprintf( __( 'A repeat such as {m,n} must have an upper limit of at most %d', 'performant-redirects' ), self::MAX_REPEAT ) );
		}
		if ( $was ) {
			return self::refuse( 'nested', __( 'A repeated group that has a repeat inside it, such as (a+)+, is not allowed in a pattern', 'performant-redirects' ) );
		}
		$quant[ count( $quant ) - 1 ] = true;
		$after                        = $pattern[ $i + $step ] ?? '';
		if ( '+' === $after ) {
			return self::refuse( 'group', __( 'Possessive quantifiers are not allowed in a pattern', 'performant-redirects' ) );
		}
		if ( '?' === $after ) {
			++$step; // Lazy: harmless.
		}
		return null;
	}

	/**
	 * The pattern as the matcher runs it: anchored, case-insensitive, UTF-8, with `#` escaped.
	 *
	 * @param string $pattern The pattern as typed.
	 * @return string
	 */
	public static function wrap( string $pattern ): string {
		$escaped = preg_replace( '/(?<!\\\\)((?:\\\\\\\\)*)#/', '$1\\#', $pattern );

		return '#^(?:' . $escaped . ')$#iu';
	}

	/**
	 * The first pattern rule, in the order given (by id), that matches the whole path.
	 *
	 * Each match is bounded by the `(*LIMIT_MATCH)` verb, never by a site-wide PHP setting.
	 * A rule that hits the limit, or any PCRE error, is no match: it is skipped for this
	 * request and its id is noted once in skipped(). No notice or warning is written.
	 *
	 * @param array<int, array<string, mixed>> $rows The pattern rules.
	 * @param string                           $path The path as Normalizer gives it.
	 * @return array{rule: array<string, mixed>, captures: string[]}|null
	 */
	public static function first_match( array $rows, string $path ): ?array {
		foreach ( $rows as $rule ) {
			$captures = array();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failing pattern is no match, never a notice.
			$result = @preg_match( self::bounded( (string) $rule['source'] ), $path, $captures );
			if ( 1 === $result ) {
				return array(
					'rule'     => $rule,
					'captures' => $captures,
				);
			}
			if ( false === $result ) {
				self::$skipped[ (int) ( $rule['id'] ?? 0 ) ] = preg_last_error();
			}
		}
		return null;
	}

	/**
	 * The ids of the pattern rules skipped on this request, each once, with the PCRE error.
	 *
	 * PREG_BACKTRACK_LIMIT_ERROR means the rule hit MATCH_LIMIT.
	 *
	 * @return array<int, int> Rule id => preg_last_error() value.
	 */
	public static function skipped(): array {
		return self::$skipped;
	}

	/**
	 * The wrapped pattern with the match limit in front of it.
	 *
	 * @param string $pattern The pattern as typed.
	 * @return string
	 */
	public static function bounded( string $pattern ): string {
		return '#(*LIMIT_MATCH=' . self::MATCH_LIMIT . ')' . substr( self::wrap( $pattern ), 1 );
	}

	/**
	 * Runs the wrapped pattern once.
	 *
	 * @param string $pattern The pattern.
	 * @return true|WP_Error
	 */
	private static function compile( string $pattern ) {
		$message = '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Captures the compile message; restored below.
		set_error_handler(
			static function ( $no, $text ) use ( &$message ) {
				$message = preg_replace( '/^preg_match\(\): /', '', $text );
				return true;
			}
		);
		$result = preg_match( self::wrap( $pattern ), '' );
		restore_error_handler();
		if ( false === $result ) {
			$reason = '' !== $message ? $message : ( function_exists( 'preg_last_error_msg' ) ? preg_last_error_msg() : '' );
			/* translators: %s: the reason PCRE gives. */
			return self::refuse( 'compile', sprintf( __( 'The pattern does not compile: %s', 'performant-redirects' ), $reason ) );
		}
		return true;
	}

	/**
	 * Builds a refusal.
	 *
	 * @param string $code   The part after `perfredir_pattern_`.
	 * @param string $reason The reason in plain words.
	 * @return WP_Error
	 */
	private static function refuse( string $code, string $reason ): WP_Error {
		return new WP_Error( 'perfredir_pattern_' . $code, $reason );
	}
}
