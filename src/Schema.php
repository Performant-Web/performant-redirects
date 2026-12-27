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
  KEY query_path_key (query_path_key)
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

		$rows = $wpdb->get_results( "SELECT id, source FROM `{$rules}` WHERE `match` = 'query' AND query_path_key IS NULL", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name, at install only.
		foreach ( (array) $rows as $row ) {
			$wpdb->update( $rules, array( 'query_path_key' => Matcher::path_key( (string) strstr( $row['source'] . '?', '?', true ) ) ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Install only.
		}
	}

	/**
	 * Whether the rules table has every column a migration added. Run at install only, never on a visitor request.
	 *
	 * @param string $rules The rules table name.
	 */
	public static function rules_columns_present( string $rules ): bool {
		global $wpdb;

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$rules}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name, at install only.
		return array() === array_diff( self::ADDED_RULE_COLUMNS, (array) $columns );
	}
}
