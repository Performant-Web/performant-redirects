<?php
/**
 * Lifecycle: tables, idempotence, deactivation, per-site tables.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers src/Lifecycle.php. Real tables are used (SHOW TABLES cannot see temporary ones), and dropped after.
 */
class LifecycleTest extends WP_UnitTestCase {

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

	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function indexes( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM `{$table}`" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$out[ $row->Key_name ] = (int) $row->Non_unique; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		ksort( $out );
		return $out;
	}

	public function test_activation_creates_both_tables_with_columns_and_indexes() {
		Lifecycle::activate();
		list( $rules, $log ) = Lifecycle::table_names();

		$this->assertSame( array(), Lifecycle::table_errors() );
		$this->assertSame( array( 'id', 'lookup_key', 'source', 'match', 'target', 'kind', 'created', 'hits', 'last_hit', 'origin', 'query_path_key' ), $this->columns( $rules ) );
		$this->assertSame(
			array(
				'PRIMARY'        => 0,
				'lookup_key'     => 0,
				'match_id'       => 1,
				'query_path_key' => 1,
			),
			$this->indexes( $rules )
		);
		$this->assertSame( array( 'id', 'address_key', 'address', 'referrer_host', 'hits', 'first_seen', 'last_seen' ), $this->columns( $log ) );
		$this->assertSame(
			array(
				'PRIMARY'     => 0,
				'address_key' => 0,
				'hits'        => 1,
				'last_seen'   => 1,
			),
			$this->indexes( $log )
		);
		$this->assertSame( '4', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_activating_twice_changes_nothing() {
		Lifecycle::activate();
		list( $rules, $log ) = Lifecycle::table_names();
		global $wpdb;
		$before = array( $this->columns( $rules ), $this->indexes( $rules ), $this->columns( $log ), $this->indexes( $log ) );
		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$log}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		Lifecycle::activate();

		$this->assertSame( $before, array( $this->columns( $rules ), $this->indexes( $rules ), $this->columns( $log ), $this->indexes( $log ) ) );
		$this->assertSame( $create, $wpdb->get_row( "SHOW CREATE TABLE `{$log}`", ARRAY_N ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), Lifecycle::table_errors() );
	}

	public function test_log_table_stores_no_personal_data() {
		Lifecycle::activate();
		foreach ( $this->columns( Lifecycle::table_names()[1] ) as $column ) {
			$this->assertDoesNotMatchRegularExpression( '/ip|cookie|agent|user/i', $column );
		}
	}

	public function test_a_missing_table_is_reported_without_a_php_error() {
		Lifecycle::activate();
		global $wpdb;
		$log = Lifecycle::table_names()[1];
		$wpdb->query( "DROP TABLE `{$log}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		$this->assertSame( array( $log ), Lifecycle::table_errors() );
	}

	public function test_a_rules_table_without_the_match_id_key_is_not_recorded_as_up_to_date() {
		Lifecycle::activate();
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		$wpdb->query( "ALTER TABLE `{$rules}` DROP INDEX match_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		update_option( Lifecycle::VERSION_OPTION, '3', false );
		add_filter( 'dbdelta_queries', '__return_empty_array' );

		Lifecycle::maybe_upgrade();

		remove_filter( 'dbdelta_queries', '__return_empty_array' );
		$this->assertSame( '3', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_upgrade_runs_when_the_stored_version_is_lower() {
		update_option( Lifecycle::VERSION_OPTION, '0' );
		Lifecycle::maybe_upgrade();
		$this->assertSame( array(), Lifecycle::table_errors() );
		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_admin_init_does_not_read_the_schema_version_on_other_screens() {
		update_option( Lifecycle::VERSION_OPTION, '0' );
		unset( $_GET['page'] );
		Lifecycle::register();
		global $wpdb;

		$before = $wpdb->num_queries;
		Lifecycle::maybe_upgrade_on_our_screen();

		$this->assertSame( $before, $wpdb->num_queries, 'Other admin screens get +0 queries (SPEC §10).' );
		$this->assertSame( '0', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_admin_init_upgrades_on_our_screen() {
		update_option( Lifecycle::VERSION_OPTION, '0' );
		$_GET['page'] = 'performant-redirects';
		Lifecycle::maybe_upgrade_on_our_screen();
		unset( $_GET['page'] );

		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_admin_init_is_hooked_to_the_screen_check_only() {
		Lifecycle::register();
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade_on_our_screen' ) ) );
		$this->assertFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade' ) ) );
	}

	public function test_deactivation_keeps_tables_and_rows() {
		global $wpdb;
		Lifecycle::activate();
		list( $rules ) = Lifecycle::table_names();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rules,
			array(
				'lookup_key' => str_repeat( 'a', 40 ),
				'source'     => '/old',
				'match'      => 'exact',
				'target'     => '/new',
				'kind'       => 301,
				'created'    => '2026-01-01 00:00:00',
			)
		);
		wp_schedule_event( time() + 60, 'daily', Lifecycle::PRUNE_HOOK );

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );
		$this->assertSame( array(), Lifecycle::table_errors() );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM `{$rules}`" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_new_site_gets_tables_and_a_deleted_site_loses_them() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --gate runs the multisite suite.' );
		}
		$active = get_site_option( 'active_sitewide_plugins', array() );
		update_site_option( 'active_sitewide_plugins', $active + array( plugin_basename( PERFREDIR_FILE ) => time() ) );

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		$names = Lifecycle::table_names();
		$this->assertSame( array(), Lifecycle::table_errors() );
		restore_current_blog();

		wp_delete_site( $blog_id );

		global $wpdb;
		foreach ( $names as $table ) {
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		update_site_option( 'active_sitewide_plugins', $active );
	}
}
