<?php
/**
 * Uninstall: tables, options, transients and events go on every site, unless "keep data" (SPEC §14).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\LogPruner;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::uninstall() and uninstall.php. Real tables are used (SHOW TABLES cannot see temporary ones).
 */
class UninstallTest extends WP_UnitTestCase {

	/**
	 * A site this test created, deleted in tear_down (its tables were made outside the test's transaction).
	 *
	 * @var int
	 */
	private int $blog_id = 0;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		if ( $this->blog_id ) {
			wp_delete_site( $this->blog_id );
		}
		Lifecycle::uninstall();
		parent::tear_down();
	}

	/**
	 * Tables, a rule, every option, two transients and both events on the current site.
	 *
	 * @param bool $keep_data Whether this site ticks "keep data".
	 */
	private function use_plugin( bool $keep_data = false ): void {
		global $wpdb;

		Lifecycle::install_site();
		list( $rules ) = Lifecycle::table_names();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rules,
			array(
				'lookup_key' => sha1( '/old' ),
				'source'     => '/old',
				'match'      => 'exact',
				'target'     => '/new',
				'kind'       => 301,
				'created'    => '2026-12-26 00:00:00',
				'hits'       => 7,
				'last_hit'   => '2026-12-20 10:00:00',
				'origin'     => 'auto',
			)
		);
		update_option(
			'perfredir_settings',
			array(
				'keep_data'          => $keep_data,
				'count_hits'         => true,
				'redirect_on_change' => true,
			),
			false
		);
		update_option( 'perfredir_log_rows', 3, false );
		update_option( 'perfredir_skipped_changes', array( array( 'reason' => 'loop' ) ), false );
		set_transient( 'perfredir_import_abc', array( 'rows' => array() ), HOUR_IN_SECONDS );
		set_transient( 'perfredir_notice_1', 'Saved', 120 );
		wp_schedule_event( time() + 60, 'daily', Lifecycle::PRUNE_HOOK );
		wp_schedule_single_event( time() + 60, LogPruner::CLEAR_HOOK );
	}

	private function options_left(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'perfredir' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function rule_count(): int {
		global $wpdb;
		list( $rules ) = Lifecycle::table_names();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$rules}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The one rule of the current site, as stored.
	 */
	private function rule_row(): array {
		global $wpdb;
		list( $rules ) = Lifecycle::table_names();
		return (array) $wpdb->get_row( "SELECT * FROM `{$rules}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function assert_kept_v02_values(): void {
		$row = $this->rule_row();
		$this->assertSame( 7, (int) $row['hits'], 'the hit count is kept' );
		$this->assertSame( '2026-12-20 10:00:00', $row['last_hit'], 'the last use is kept' );
		$this->assertSame( 'auto', $row['origin'], 'the origin is kept' );
		$settings = get_option( 'perfredir_settings' );
		$this->assertTrue( $settings['count_hits'], 'count_hits is kept' );
		$this->assertTrue( $settings['redirect_on_change'], 'redirect_on_change is kept' );
	}

	private function assert_nothing_left(): void {
		$this->assertSame( Lifecycle::table_names(), Lifecycle::table_errors(), 'both tables are gone' );
		$this->assertSame( array(), $this->options_left(), 'no perfredir_ option or transient' );
		$this->assert_no_events();
	}

	private function assert_no_events(): void {
		$this->assertFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );
		$this->assertFalse( wp_next_scheduled( LogPruner::CLEAR_HOOK ) );
	}

	private function run_uninstall_file(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-redirects/performant-redirects.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	public function test_uninstall_removes_tables_options_transients_and_events() {
		$this->use_plugin();
		$this->assertSame( 1, $this->rule_count() );

		$this->run_uninstall_file();

		$this->assert_nothing_left();
	}

	public function test_keep_data_keeps_tables_rules_and_settings_and_stops_the_events() {
		$this->use_plugin( true );

		Lifecycle::uninstall();

		$this->assertSame( array(), Lifecycle::table_errors() );
		$this->assertSame( 1, $this->rule_count() );
		$this->assertTrue( get_option( 'perfredir_settings' )['keep_data'] );
		$this->assert_kept_v02_values();
		$this->assert_no_events();

		update_option( 'perfredir_settings', array( 'keep_data' => false ), false );
	}

	public function test_on_a_network_each_site_is_uninstalled_and_keep_data_is_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --gate runs the multisite suite.' );
		}
		$this->use_plugin();
		$this->blog_id = self::factory()->blog->create();
		switch_to_blog( $this->blog_id );
		$this->use_plugin( true );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assert_nothing_left();
		switch_to_blog( $this->blog_id );
		$this->assertSame( array(), Lifecycle::table_errors(), 'the site with keep data keeps both tables' );
		$this->assertSame( 1, $this->rule_count() );
		$this->assert_kept_v02_values();
		$this->assert_no_events();
		restore_current_blog();
	}

	public function test_on_a_network_every_site_loses_its_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --gate runs the multisite suite.' );
		}
		$this->use_plugin();
		$this->blog_id = self::factory()->blog->create();
		switch_to_blog( $this->blog_id );
		$this->use_plugin();
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assert_nothing_left();
		switch_to_blog( $this->blog_id );
		$this->assert_nothing_left();
		restore_current_blog();
	}
}
