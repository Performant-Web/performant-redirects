<?php
/**
 * Builds the lookup keys for a request path and picks the rule that wins (SPEC §9 Matching, F2).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Pure logic: no database access. RuleStore runs the one lookup with the keys from here.
 */
final class Matcher {

	// SPEC §9: at most 12 keys per request, so the lookup stays one small IN (...) query.
	const MAX_KEYS = 12;

	// Exact key + these folder keys + the root key = MAX_KEYS at most.
	const MAX_FOLDER_KEYS = 10;

	/**
	 * The lookup key of a rule or a request: a hash of its kind and its path (fits lookup_key char(40)).
	 *
	 * @param string $kind 'exact' or 'wildcard'.
	 * @param string $path The stored path; for a wildcard, the prefix without the "/*".
	 * @return string 40 hex characters.
	 */
	public static function key( $kind, $path ) {
		return sha1( $kind . '|' . $path );
	}

	/**
	 * The keys to look up for a normalised request path, most specific first.
	 *
	 * The exact key, then a wildcard key for the path itself and its deepest parent folders, then
	 * always the wildcard key of "/". A deep path loses the wildcards of its shallow non-root folders
	 * (beyond MAX_FOLDER_KEYS levels), never the root one, so a "/*" rule still applies (SPEC §7, F2).
	 *
	 * @param string $path A normalised request path, such as "/blog/2020/a-post".
	 * @return string[]
	 */
	public static function keys( $path ) {
		$path     = (string) $path;
		$prefixes = self::folder_prefixes( $path );
		$folders  = array_slice( $prefixes, 0, -1, false );
		$keys     = array( self::key( 'exact', $path ) );
		foreach ( array_slice( $folders, 0, self::MAX_FOLDER_KEYS ) as $prefix ) {
			$keys[] = self::key( 'wildcard', $prefix );
		}
		$keys[] = self::key( 'wildcard', '/' );

		return $keys;
	}

	/**
	 * The hash of a path alone, stored on a query rule and matched with "OR query_path_key = %s" (SPEC F11).
	 *
	 * @param string $path A normalised path, without a query.
	 * @return string 40 hex characters.
	 */
	public static function path_key( $path ) {
		return sha1( 'querypath|' . $path );
	}

	/**
	 * The prefix a wildcard source is stored under: "/blog/*" gives "/blog", "/*" gives "/".
	 *
	 * @param string $source A stored wildcard source.
	 * @return string
	 */
	public static function wildcard_prefix( $source ) {
		$prefix = (string) preg_replace( '#/?\*$#', '', (string) $source );

		return '' === $prefix ? '/' : $prefix;
	}

	/**
	 * The rule that wins for a path, with what its wildcard matched.
	 *
	 * A query rule whose pairs are all in the request beats an exact rule (more pairs first, then the
	 * lower id); an exact rule beats any wildcard; between wildcards the longest prefix wins. Rows are
	 * checked against the path again, so a hash collision cannot pick the wrong rule.
	 *
	 * @param array<int, array<string, mixed>> $rows  Rows from the one lookup: each has 'match' ('exact', 'wildcard' or 'query') and 'source'.
	 * @param string                           $path  The normalised request path.
	 * @param array<string, string>            $pairs The request's pairs, from QueryKey::request_pairs().
	 * @return array{rule: array<string, mixed>, remainder: string}|null Null when no rule applies.
	 */
	public static function pick( array $rows, $path, array $pairs = array() ) {
		$path   = (string) $path;
		$winner = null;
		foreach ( $rows as $row ) {
			$found = self::match_row( $row, $path, $pairs );
			if ( null === $found ) {
				continue;
			}
			if ( null === $winner || $found['specificity'] > $winner['specificity'] || ( $found['specificity'] === $winner['specificity'] && (int) $found['rule']['id'] < (int) $winner['rule']['id'] ) ) {
				$winner = $found;
			}
		}

		if ( null === $winner ) {
			return null;
		}

		return array(
			'rule'      => $winner['rule'],
			'remainder' => $winner['remainder'],
		);
	}

	/**
	 * Whether one row applies to the path, with its specificity for the comparison in pick().
	 *
	 * @param array<string, mixed>  $row   A rule row.
	 * @param string                $path  The normalised request path.
	 * @param array<string, string> $pairs The request's pairs.
	 * @return array{rule: array<string, mixed>, remainder: string, specificity: int}|null
	 */
	private static function match_row( array $row, $path, array $pairs ) {
		if ( 'query' === $row['match'] ) {
			return self::match_query_row( $row, $path, $pairs );
		}
		if ( 'exact' === $row['match'] ) {
			if ( $row['source'] !== $path ) {
				return null;
			}

			return array(
				'rule'        => $row,
				'remainder'   => '',
				'specificity' => PHP_INT_MAX - 20,
			);
		}

		$prefix    = self::wildcard_prefix( $row['source'] );
		$remainder = self::wildcard_remainder( $prefix, $path );
		if ( null === $remainder ) {
			return null;
		}

		return array(
			'rule'        => $row,
			'remainder'   => $remainder,
			'specificity' => strlen( $prefix ),
		);
	}

	/**
	 * Whether a query rule applies: the same path, and every pair of the rule is in the request.
	 *
	 * @param array<string, mixed>  $row   A rule row with match 'query'.
	 * @param string                $path  The normalised request path.
	 * @param array<string, string> $pairs The request's pairs.
	 * @return array{rule: array<string, mixed>, remainder: string, specificity: int}|null
	 */
	private static function match_query_row( array $row, $path, array $pairs ) {
		$source = (string) $row['source'];
		$cut    = strpos( $source, '?' );
		if ( false === $cut || substr( $source, 0, $cut ) !== $path ) {
			return null;
		}
		$wanted = QueryKey::stored_pairs( substr( $source, $cut + 1 ) );
		if ( array() === $wanted ) {
			return null;
		}
		foreach ( $wanted as $name => $value ) {
			if ( ! isset( $pairs[ $name ] ) || (string) $pairs[ $name ] !== $value ) {
				return null;
			}
		}

		return array(
			'rule'        => $row,
			'remainder'   => '',
			'specificity' => PHP_INT_MAX - 10 + count( $wanted ),
		);
	}

	/**
	 * What a path has after a wildcard prefix, or null when the prefix does not cover the path.
	 *
	 * "/blog" covers "/blog" (empty remainder) and "/blog/x" but not "/blogger".
	 *
	 * @param string $prefix The wildcard prefix, such as "/blog" or "/".
	 * @param string $path   The normalised request path.
	 * @return string|null
	 */
	private static function wildcard_remainder( $prefix, $path ) {
		if ( $path === $prefix ) {
			return '';
		}

		$folder = rtrim( $prefix, '/' ) . '/';
		if ( 0 !== strpos( $path, $folder ) ) {
			return null;
		}

		return substr( $path, strlen( $folder ) );
	}

	/**
	 * Every parent folder of a path as a wildcard prefix, deepest first, ending with "/".
	 *
	 * @param string $path A normalised request path.
	 * @return string[]
	 */
	private static function folder_prefixes( $path ) {
		$segments = array_values(
			array_filter(
				explode( '/', $path ),
				static function ( $segment ) {
					return '' !== $segment;
				}
			)
		);
		$prefixes = array();
		for ( $depth = count( $segments ); $depth >= 0; $depth-- ) {
			$prefixes[] = '/' . implode( '/', array_slice( $segments, 0, $depth ) );
		}

		return $prefixes;
	}
}
