<?php
/**
 * The CREATE TABLE statements and the columns each table must have.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * The shape of the two tables (SPEC §9 Data and v0.2 data), for Lifecycle to create and verify.
 */
final class Schema {

	/**
	 * Rules columns added by the v0.2 migrations (schemas '2' and '3'). Install verifies they exist before recording the version.
	 */
	private const ADDED_RULE_COLUMNS = array( 'hits', 'last_hit', 'origin', 'query_path_key' );

	/**
	 * The index the v0.3 migration (schema '4') adds, so the pattern list query is indexed.
	 */
	private const MATCH_INDEX = 'match_id';

	/**
	 * The CREATE TABLE statements for the current site, in the shape dbDelta needs.
	 *
	 * @param string $rules The rules table name.
	 * @param string $log   The log table name.
	 * @return string[]
	 */
	public static function statements( string $rules, string $log ): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$rules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  lookup_key char(40) NOT NULL,
  source varchar(1000) NOT NULL,
  `match` varchar(8) NOT NULL,
  target varchar(2000) NOT NULL,
  kind smallint(5) unsigned NOT NULL,
  created datetime NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  last_hit datetime NULL DEFAULT NULL,
  origin varchar(6) NOT NULL DEFAULT 'manual',
  query_path_key char(40) NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY lookup_key (lookup_key),
  KEY query_path_key (query_path_key),
  KEY match_id (`match`, id)
) {$charset};",
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  address_key char(40) NOT NULL,
  address varchar(255) NOT NULL,
  referrer_host varchar(191) NULL,
  hits int(10) unsigned NOT NULL,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY address_key (address_key),
  KEY last_seen (last_seen),
  KEY hits (hits)
) {$charset};",
		);
	}

	/**
	 * Gives a query rule saved before schema '3' its path key (SPEC F11). Install only; safe to repeat.
	 *
	 * @param string $rules The rules table name.
	 */
	public static function fill_query_path_keys( string $rules ): void {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source FROM %i WHERE `match` = %s AND query_path_key IS NULL', $rules, 'query' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table name, at install only.
		foreach ( (array) $rows as $row ) {
			$wpdb->update( $rules, array( 'query_path_key' => Matcher::path_key( (string) strstr( $row['source'] . '?', '?', true ) ) ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Install only.
		}
	}

	/**
	 * Whether the rules table has every column and index a migration added. Run at install only, never on a visitor request.
	 *
	 * @param string $rules The rules table name.
	 */
	public static function rules_columns_present( string $rules ): bool {
		global $wpdb;

		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $rules ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table name, at install only.
		$indexes = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $rules ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table name, at install only. Column 2 is Key_name.
		return array() === array_diff( self::ADDED_RULE_COLUMNS, (array) $columns ) && in_array( self::MATCH_INDEX, (array) $indexes, true );
	}
}
