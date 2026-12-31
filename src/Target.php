<?php
/**
 * Builds the address a redirect sends the visitor to (SPEC §9 Target, F2, Must never 6).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Pure string work: no database access. A relative target is read through home_url().
 */
final class Target {

	/**
	 * The final Location for a rule.
	 *
	 * The host (and scheme, for a full target) always comes from the rule, never from the request.
	 * The remainder replaces the "*" in the target's path; a target without "*" ignores it.
	 *
	 * @param string $target    The rule's target: a path such as "/new-page", or a full URL.
	 * @param string $remainder What the wildcard matched in the request path.
	 * @param string $query     The request's query string, without the "?".
	 * @return string
	 */
	public static function build( $target, $remainder, $query ) {
		$target = (string) $target;
		$parts  = self::split_target( $target );
		$path   = str_replace( '*', self::clean_remainder( (string) $remainder ), $parts['path'] );
		$query  = '' !== $parts['query'] ? $parts['query'] : (string) $query;

		$address = '' === $parts['origin'] ? home_url( $path ) : $parts['origin'] . $path;

		return '' === $query ? $address : $address . '?' . $query;
	}

	/**
	 * The final Location for a pattern rule: "$1" to "$9" in the target's path become the captured groups.
	 *
	 * Each group is cleaned like a wildcard remainder, so it cannot change the rule's host. A missing group is empty.
	 *
	 * @param string   $target   The rule's target.
	 * @param string[] $captures preg_match captures; index 0 is the whole match.
	 * @param string   $query    The request's query string, without the "?".
	 * @return string
	 */
	public static function build_pattern( $target, array $captures, $query ) {
		$parts = self::split_target( (string) $target );
		$path  = (string) preg_replace_callback(
			'/\$([1-9])/',
			static function ( $found ) use ( $captures ) {
				return self::clean_remainder( (string) ( $captures[ (int) $found[1] ] ?? '' ) );
			},
			$parts['path']
		);
		$query = '' !== $parts['query'] ? $parts['query'] : (string) $query;

		$address = '' === $parts['origin'] ? home_url( $path ) : $parts['origin'] . $path;

		return '' === $query ? $address : $address . '?' . $query;
	}

	/**
	 * Cuts a target into its origin (scheme and host, empty for a relative target), path and query.
	 *
	 * @param string $target The rule's target.
	 * @return array{origin: string, path: string, query: string}
	 */
	private static function split_target( $target ) {
		$origin = '';
		if ( 1 === preg_match( Normalizer::URL_PREFIX, $target ) ) {
			$origin = self::origin_of( $target );
			$target = (string) preg_replace( Normalizer::URL_PREFIX, '', $target, 1 );
		}

		$question = strpos( $target, '?' );
		$path     = false === $question ? $target : substr( $target, 0, $question );
		$query    = false === $question ? '' : substr( $target, $question + 1 );

		return array(
			'origin' => $origin,
			'path'   => '' === $path ? '/' : $path,
			'query'  => $query,
		);
	}

	/**
	 * Scheme and host (with port) of a full URL, such as "https://example.org:8443".
	 *
	 * @param string $url A full URL.
	 * @return string
	 */
	private static function origin_of( $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port   = wp_parse_url( $url, PHP_URL_PORT );
		$port   = is_int( $port ) ? ':' . $port : '';

		return $scheme . '://' . $host . $port;
	}

	/**
	 * Makes the matched remainder safe to put in a path.
	 *
	 * It is decoded once, so "%2F%2Fevil.com" cannot become "//evil.com" at the start of the path.
	 * Then control characters, a scheme and leading slashes or backslashes go, and what is left is
	 * percent-encoded so it cannot start a query string or a fragment.
	 *
	 * @param string $remainder The wildcard's match, as the request had it.
	 * @return string
	 */
	private static function clean_remainder( $remainder ) {
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', rawurldecode( $remainder ) );
		do {
			$before = $text;
			$text   = (string) preg_replace( '#^[a-z][a-z0-9+.\-]*:#i', '', $text, 1 );
			$text   = ltrim( $text, '/\\' );
		} while ( $text !== $before );

		return (string) preg_replace_callback(
			'#[^A-Za-z0-9\-._~/]#',
			static function ( $found ) {
				return rawurlencode( $found[0] );
			},
			$text
		);
	}
}
