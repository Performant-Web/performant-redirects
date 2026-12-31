<?php
/**
 * The pattern rules: their count and the one query that reads them (SPEC §9 PatternList, F13).
 *
 * @package Performant\Redirects
 */

// Every query here reads our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

namespace Performant\Redirects;

use WP_Error;

/**
 * Pattern rules are few by design (at most MAX), so they are read in one small query.
 */
final class PatternList {

	/**
	 * The most pattern rules a site can hold.
	 */
	public const MAX = 100;

	/**
	 * How many pattern rules there are.
	 *
	 * @return int
	 */
	public static function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE `match` = 'regex'", Lifecycle::table_names()[0] ) );
	}

	/**
	 * The pattern rules, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE `match` = 'regex' ORDER BY id LIMIT %d", Lifecycle::table_names()[0], self::MAX ), ARRAY_A );

		return array_map(
			static function ( $row ) {
				$row['id']   = (int) $row['id'];
				$row['kind'] = (int) $row['kind'];
				return $row;
			},
			(array) $rows
		);
	}

	/**
	 * The refusal when a rule would be the 101st pattern.
	 *
	 * @param string $kind     The match the rule will have.
	 * @param string $was      The match it has now ('' for a new rule).
	 * @return WP_Error|null
	 */
	public static function refuse_if_full( string $kind, string $was ): ?WP_Error {
		if ( 'regex' !== $kind || 'regex' === $was || self::count() < self::MAX ) {
			return null;
		}

		return new WP_Error( 'perfredir_pattern_cap', __( 'At most 100 pattern rules. Delete one or use a wildcard rule.', 'performant-redirects' ) );
	}
}
