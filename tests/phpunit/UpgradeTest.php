<?php
/**
 * The v0.2 migration from the v0.1 schema (STANDARDS §5.2, SPEC §9 v0.2 data).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use WP_UnitTestCase;

/**
 * Builds the exact v0.1 rules table, then runs the upgrade. Real tables (dbDelta cannot see temporary ones).
 */
class UpgradeTest extends WP_UnitTestCase {

	private const V1_COLUMNS = array( 'id', 'lookup_key', 'source', 'match', 'target', 'kind', 'created' );

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
	}

	public function tear_down() {
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	/**
	 * The v0.1 site: both tables as v0.1 created them, 3 rules of each match kind, version '1'.
	 */
	private function install_v1(): void {
		global $wpdb;
		$charset             = $wpdb->get_charset_collate();
		list( $rules, $log ) = Lifecycle::table_names();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"CREATE TABLE {$rules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  lookup_key char(40) NOT NULL,
  source varchar(1000) NOT NULL,
  `match` varchar(8) NOT NULL,
  target varchar(2000) NOT NULL,
  kind smallint(5) unsigned NOT NULL,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY lookup_key (lookup_key)
) {$charset};"
		);
		$wpdb->query(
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
) {$charset};"
		);
		foreach ( array( 'exact', 'wildcard' ) as $match ) {
			for ( $i = 1; $i <= 3; $i++ ) {
				$wpdb->insert(
					$rules,
					array(
						'lookup_key' => sha1( "{$match}{$i}" ),
						'source'     => "/{$match}-{$i}",
						'match'      => $match,
						'target'     => "/new-{$match}-{$i}",
						'kind'       => array( 301, 302, 410 )[ $i - 1 ],
						'created'    => "2026-0{$i}-01 10:00:00",
					)
				);
			}
		}
		// phpcs:enable
		update_option( Lifecycle::VERSION_OPTION, '1', false );
	}

	private function rows(): array {
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		return $wpdb->get_results( "SELECT * FROM `{$rules}` ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function create_table(): array {
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		return $wpdb->get_row( "SHOW CREATE TABLE `{$rules}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public function test_upgrade_from_v1_keeps_every_rule_and_adds_the_defaults() {
		$this->install_v1();
		$before = $this->rows();
		$this->assertCount( 6, $before );

		Lifecycle::maybe_upgrade();

		$after = $this->rows();
		$this->assertCount( 6, $after );
		foreach ( $before as $i => $row ) {
			foreach ( self::V1_COLUMNS as $column ) {
				$this->assertSame( $row[ $column ], $after[ $i ][ $column ], "Rule {$row['id']} keeps {$column}." );
			}
			$this->assertSame( '0', $after[ $i ]['hits'] );
			$this->assertNull( $after[ $i ]['last_hit'] );
			$this->assertSame( 'manual', $after[ $i ]['origin'] );
		}
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( array(), Lifecycle::table_errors() );
	}

	public function test_running_the_upgrade_twice_changes_nothing() {
		$this->install_v1();
		Lifecycle::maybe_upgrade();
		$rows   = $this->rows();
		$create = $this->create_table();

		Lifecycle::install_site();
		Lifecycle::maybe_upgrade();

		$this->assertSame( $rows, $this->rows() );
		$this->assertSame( $create, $this->create_table() );
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_a_site_already_at_v2_runs_nothing() {
		Lifecycle::activate();
		$runs    = 0;
		$counter = static function ( $queries ) use ( &$runs ) {
			++$runs;
			return $queries;
		};
		add_filter( 'dbdelta_queries', $counter );

		Lifecycle::maybe_upgrade();

		remove_filter( 'dbdelta_queries', $counter );
		$this->assertSame( 0, $runs, 'No migration runs at the current version.' );
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_the_version_is_not_recorded_when_a_new_column_is_missing() {
		Lifecycle::activate();
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		$wpdb->query( "ALTER TABLE `{$rules}` DROP COLUMN origin" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		update_option( Lifecycle::VERSION_OPTION, '1', false );
		add_filter( 'dbdelta_queries', '__return_empty_array' );

		Lifecycle::maybe_upgrade();

		remove_filter( 'dbdelta_queries', '__return_empty_array' );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_upgrade_to_v3_gives_an_existing_query_rule_its_path_key() {
		$this->install_v1();
		Lifecycle::maybe_upgrade();
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rules,
			array(
				'lookup_key' => sha1( 'query|/q?m=1' ),
				'source'     => '/q?m=1',
				'match'      => 'query',
				'target'     => '/q',
				'kind'       => 301,
				'created'    => '2026-01-01 10:00:00',
			)
		);
		update_option( Lifecycle::VERSION_OPTION, '2', false );

		Lifecycle::maybe_upgrade();

		$this->assertSame( \Performant\Redirects\Matcher::path_key( '/q' ), $wpdb->get_var( "SELECT query_path_key FROM `{$rules}` WHERE `match` = 'query'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
	}

	/**
	 * The v0.2 site at DB_VERSION 3: the rules table without the match_id key, with a rule of each origin and match kind, with hits set.
	 */
	private function install_v3(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$rules   = Lifecycle::table_names()[0];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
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
) {$charset};"
		);
		$rows = array(
			array( 'exact', '/exact-1', '/new-exact-1', 301, 'manual', null, 4, '2026-02-01 09:00:00' ),
			array( 'wildcard', '/wild/*', '/new-wild', 302, 'manual', null, 0, null ),
			array( 'query', '/q?m=1', '/q', 301, 'auto', '/q', 7, '2026-03-01 09:00:00' ),
			array( 'exact', '/gone', '/gone', 410, 'auto', null, 1, '2026-04-01 09:00:00' ),
		);
		foreach ( $rows as $row ) {
			list( $match, $source, $target, $kind, $origin, $path_key, $hits, $last_hit ) = $row;
			$wpdb->insert(
				$rules,
				array(
					'lookup_key'     => sha1( "{$match}|{$source}" ),
					'source'         => $source,
					'match'          => $match,
					'target'         => $target,
					'kind'           => $kind,
					'created'        => '2026-01-01 10:00:00',
					'hits'           => $hits,
					'last_hit'       => $last_hit,
					'origin'         => $origin,
					'query_path_key' => null === $path_key ? null : \Performant\Redirects\Matcher::path_key( $path_key ),
				)
			);
		}
		// phpcs:enable
		update_option( Lifecycle::VERSION_OPTION, '3', false );
	}

	/**
	 * The columns of one index on the rules table, in key order.
	 *
	 * @param string $key The index name.
	 * @return string[]
	 */
	private function index_columns( string $key ): array {
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		$rows  = $wpdb->get_results( "SHOW INDEX FROM `{$rules}` WHERE Key_name = '{$key}'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( static fn ( $row ) => $row->Column_name, $rows ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}

	public function test_upgrade_from_v3_adds_the_match_id_key_and_keeps_every_rule() {
		$this->install_v3();
		$before = $this->rows();
		$this->assertCount( 4, $before );

		Lifecycle::maybe_upgrade();

		$this->assertSame( $before, $this->rows(), 'Every rule keeps every value, hits and origin included.' );
		$this->assertSame( array( 'match', 'id' ), $this->index_columns( 'match_id' ) );
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( array(), Lifecycle::table_errors() );
	}

	public function test_running_the_v4_upgrade_twice_changes_the_key_and_rows_not_at_all() {
		$this->install_v3();
		Lifecycle::maybe_upgrade();
		$rows   = $this->rows();
		$create = $this->create_table();
		$key    = $this->index_columns( 'match_id' );

		Lifecycle::install_site();
		Lifecycle::maybe_upgrade();

		$this->assertSame( $rows, $this->rows() );
		$this->assertSame( $create, $this->create_table() );
		$this->assertSame( $key, $this->index_columns( 'match_id' ) );
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
	}
}
