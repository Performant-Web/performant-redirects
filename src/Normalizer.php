<?php
/**
 * Turns a request path or a typed address into the one stored form (SPEC §9 Matching).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Pure string work: no database writes. The home address is read through home_url().
 */
final class Normalizer {

	// Only "scheme://" starts a full URL. A leading "//" is a path: a request path can begin with it.
	const URL_PREFIX = '#^[a-z][a-z0-9+.\-]*://[^/?\#]*#i';

	/**
	 * The path and query string of an address, in the stored form.
	 *
	 * An address on another host is returned unchanged; refusing it is the caller's job.
	 *
	 * @param string $input A path, or a full URL.
	 * @return array{path: string, query: string}
	 */
	public static function split( $input ) {
		$input = (string) $input;
		if ( self::is_other_host( $input ) ) {
			return array(
				'path'  => $input,
				'query' => '',
			);
		}

		$rest = (string) preg_replace( self::URL_PREFIX, '', $input, 1 );

		list( $raw_path, $query ) = self::cut_query( self::cut_fragment( $rest ) );

		return array(
			'path'  => self::normal_path( $raw_path ),
			'query' => $query,
		);
	}

	/**
	 * The stored form of a path. See split() for full URLs and other hosts.
	 *
	 * @param string $input A path, or a full URL.
	 * @return string
	 */
	public static function path( $input ) {
		$parts = self::split( $input );
		return $parts['path'];
	}

	/**
	 * Whether the input is a full URL whose host is not this site's host.
	 *
	 * @param string $input A path, or a full URL.
	 * @return bool
	 */
	public static function is_other_host( $input ) {
		$host = self::url_host( (string) $input );
		return null !== $host && self::home_host() !== $host;
	}

	/**
	 * Host of a full URL, lower-cased; null for a path or a URL without a host.
	 *
	 * @param string $input Any string.
	 * @return string|null
	 */
	private static function url_host( $input ) {
		if ( 1 !== preg_match( self::URL_PREFIX, $input ) ) {
			return null;
		}
		$host = wp_parse_url( $input, PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? strtolower( $host ) : null;
	}

	/**
	 * This site's host, lower-cased.
	 *
	 * @return string
	 */
	private static function home_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Removes the part from "#" on. A fragment never reaches the server, so it is not part of a rule.
	 *
	 * @param string $rest Address without scheme and host.
	 * @return string
	 */
	private static function cut_fragment( $rest ) {
		$hash = strpos( $rest, '#' );
		return false === $hash ? $rest : substr( $rest, 0, $hash );
	}

	/**
	 * Splits the raw path from the query string (the text after the first "?").
	 *
	 * @param string $rest Address without scheme, host and fragment.
	 * @return array{0: string, 1: string} Raw path and query.
	 */
	private static function cut_query( $rest ) {
		$question = strpos( $rest, '?' );
		if ( false === $question ) {
			return array( $rest, '' );
		}
		return array( substr( $rest, 0, $question ), substr( $rest, $question + 1 ) );
	}

	/**
	 * Decodes once, collapses repeated slashes, lower-cases, removes the install folder and the trailing slash.
	 *
	 * Decoding happens before the case and slash rules, so "%2541" becomes "%41" and stops there.
	 *
	 * @param string $raw_path Path as it arrived, still percent-encoded.
	 * @return string
	 */
	private static function normal_path( $raw_path ) {
		$path = (string) preg_replace( '#/+#', '/', rawurldecode( $raw_path ) );
		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}
		$path = self::strip_install_folder( mb_strtolower( $path, 'UTF-8' ) );
		$path = rtrim( $path, '/' );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Removes the folder a subdirectory install lives in: "/shop/old" becomes "/old" when home is ".../shop".
	 *
	 * @param string $path Lower-cased, decoded path that starts with "/".
	 * @return string
	 */
	private static function strip_install_folder( $path ) {
		$home_path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$folder    = mb_strtolower( rawurldecode( rtrim( $home_path, '/' ) ), 'UTF-8' );
		if ( '' === $folder || '/' === $folder ) {
			return $path;
		}
		if ( $path === $folder ) {
			return '/';
		}
		// The slash after the folder keeps "/shopping" from losing "/shop".
		if ( 0 === strpos( $path, $folder . '/' ) ) {
			return substr( $path, strlen( $folder ) );
		}
		return $path;
	}
}
