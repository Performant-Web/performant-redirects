<?php
/**
 * Reads the ?name=value pairs of a rule source into one sorted, encoded form (SPEC §8 F11, §9 component 17).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Pure string work on what the owner typed. It never reads a request.
 */
final class QueryKey {

	/**
	 * The most pairs a source can have.
	 */
	public const MAX_PAIRS = 5;

	/**
	 * The longest name or value, in characters after decoding.
	 */
	public const MAX_LENGTH = 100;

	/**
	 * The stored query part of a source: "a=1&b=2", sorted by name then value.
	 *
	 * @param string $query The text after the "?" as typed; may be empty.
	 * @return string|WP_Error
	 */
	public static function encode( $query ) {
		$pairs = array();
		foreach ( explode( '&', (string) $query ) as $segment ) {
			if ( '' !== $segment ) {
				$pairs[] = self::decode_pair( $segment );
			}
		}
		if ( array() === $pairs ) {
			return self::error( 'perfredir_query_empty', __( 'Add a name and value after the ?, like ?m=1', 'performant-redirects' ) );
		}
		if ( count( $pairs ) > self::MAX_PAIRS ) {
			/* translators: %d: the most pairs allowed. */
			return self::error( 'perfredir_query_too_many', sprintf( __( 'An address can include up to %d ?name=value pairs.', 'performant-redirects' ), self::MAX_PAIRS ) );
		}
		$names = array();
		foreach ( $pairs as $pair ) {
			$problem = self::check_pair( $pair[0], $pair[1] );
			if ( $problem ) {
				return $problem;
			}
			if ( isset( $names[ $pair[0] ] ) ) {
				return self::error( 'perfredir_query_repeated', __( "Each name can appear once in a redirect's address.", 'performant-redirects' ) );
			}
			$names[ $pair[0] ] = true;
		}
		usort(
			$pairs,
			static function ( $a, $b ) {
				$by_name = strcmp( $a[0], $b[0] );

				return 0 !== $by_name ? $by_name : strcmp( $a[1], $b[1] );
			}
		);

		return implode(
			'&',
			array_map(
				static function ( $pair ) {
					return rawurlencode( $pair[0] ) . '=' . rawurlencode( $pair[1] );
				},
				$pairs
			)
		);
	}

	/**
	 * The pairs of a request's query string, as name => value (decoded once; "+" is a space).
	 *
	 * A name that appears more than once is left out, so only a rule that does not use it can match
	 * (SPEC §15 item 8). Nothing here is stored.
	 *
	 * @param string $query The raw query string, without the "?".
	 * @return array<string, string>
	 */
	public static function request_pairs( $query ) {
		$pairs = array();
		$seen  = array();
		foreach ( array_slice( explode( '&', (string) $query ), 0, 50 ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$pair = self::decode_pair( $segment );
			if ( isset( $seen[ $pair[0] ] ) ) {
				unset( $pairs[ $pair[0] ] );
				continue;
			}
			$seen[ $pair[0] ]  = true;
			$pairs[ $pair[0] ] = $pair[1];
		}

		return $pairs;
	}

	/**
	 * The pairs of a stored query source ("a=1&b=2", already encoded by encode()), as name => value.
	 *
	 * @param string $query The stored query part.
	 * @return array<string, string>
	 */
	public static function stored_pairs( $query ) {
		$pairs = array();
		foreach ( explode( '&', (string) $query ) as $segment ) {
			$parts = explode( '=', $segment, 2 );
			if ( 2 === count( $parts ) ) {
				$pairs[ rawurldecode( $parts[0] ) ] = rawurldecode( $parts[1] );
			}
		}

		return $pairs;
	}

	/**
	 * Splits "name=value" and decodes each part once; "+" and "%20" both mean a space.
	 *
	 * @param string $segment One piece between ampersands.
	 * @return array{0: string, 1: string}
	 */
	private static function decode_pair( $segment ) {
		$parts = explode( '=', $segment, 2 );

		return array(
			rawurldecode( str_replace( '+', ' ', $parts[0] ) ),
			rawurldecode( str_replace( '+', ' ', isset( $parts[1] ) ? $parts[1] : '' ) ),
		);
	}

	/**
	 * Refuses an empty name, an array name and a name or value that is too long.
	 *
	 * @param string $name  Decoded name.
	 * @param string $value Decoded value.
	 * @return WP_Error|null
	 */
	private static function check_pair( $name, $value ) {
		if ( '' === $name ) {
			return self::error( 'perfredir_query_no_name', __( 'Each ?name=value pair needs a name.', 'performant-redirects' ) );
		}
		if ( false !== strpos( $name, '[' ) ) {
			return self::error( 'perfredir_query_array', __( 'A name like a[] is not supported. Use a plain name.', 'performant-redirects' ) );
		}
		if ( mb_strlen( $name, 'UTF-8' ) > self::MAX_LENGTH || mb_strlen( $value, 'UTF-8' ) > self::MAX_LENGTH ) {
			/* translators: %d: the longest name or value. */
			return self::error( 'perfredir_query_too_long', sprintf( __( 'A name or value can be up to %d characters.', 'performant-redirects' ), self::MAX_LENGTH ) );
		}

		return null;
	}

	/**
	 * A refusal, with the reason the owner reads.
	 *
	 * @param string $code    Error code.
	 * @param string $message The reason.
	 * @return WP_Error
	 */
	private static function error( $code, $message ) {
		return new WP_Error( $code, $message );
	}
}
