<?php
/**
 * Copy diagnostics: the Site Health Info section and the Settings tab box.
 *
 * @package Performant\Redirects
 */

// Test code: direct queries are the point.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB

namespace Performant\Redirects\Tests;

use Performant\Redirects\Diagnostics;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\SettingsTab;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Diagnostics::diagnostics() and SettingsTab::render().
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->drop_tables();
		delete_option( 'perfredir_log_rows' );
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function section(): array {
		add_filter( 'debug_information', array( Diagnostics::class, 'debug_information' ) );
		$info = apply_filters( 'debug_information', array() );
		return $info['performant-redirects']['fields'];
	}

	private function seed(): void {
		global $wpdb;
		foreach ( array( array( '/secret-one', '/secret-two', 301 ), array( '/secret-two', '/secret-three', 301 ), array( '/gone-page', '', 410 ), array( '/old/*', '/new', 302 ) ) as $row ) {
			RuleStore::add(
				array(
					'source' => $row[0],
					'target' => $row[1],
					'kind'   => $row[2],
				)
			);
		}
		list( , $log ) = Lifecycle::table_names();
		for ( $i = 1; $i <= 5; $i++ ) {
			$wpdb->insert(
				$log,
				array(
					'address_key' => sha1( "k$i" ),
					'address'     => "/logged-address-$i",
					'hits'        => 1,
					'first_seen'  => '2026-01-01 00:00:00',
					'last_seen'   => '2026-01-01 00:00:00',
				)
			);
		}
		update_option( 'perfredir_log_rows', 5, false );
	}

	public function test_the_section_has_counts_and_no_addresses(): void {
		$this->seed();
		$fields = $this->section();
		$values = wp_list_pluck( $fields, 'value', 'label' );

		$this->assertSame( '4 of 10000', $values['Rules'] );
		$this->assertStringContainsString( '301: 2', $values['Rules by kind'] );
		$this->assertStringContainsString( '410: 1', $values['Rules by kind'] );
		$this->assertStringContainsString( '302: 1', $values['Rules by kind'] );
		$this->assertStringContainsString( 'exact: 3', $values['Rules by match'] );
		$this->assertStringContainsString( 'wildcard: 1', $values['Rules by match'] );
		$this->assertSame( '1', $values['Rules in a chain'] );
		$this->assertSame( '5 of 2,000', $values['404 log'] );
		$this->assertSame( 'No', $values['Log full'] );
		$this->assertSame( 'None', $values['Problems'] );

		$text = wp_json_encode( $fields );
		foreach ( array( 'secret-one', 'secret-two', 'secret-three', 'gone-page', '/old', 'logged-address' ) as $private ) {
			$this->assertStringNotContainsString( $private, $text );
		}
	}

	public function test_a_missing_table_says_missing_without_a_sql_error(): void {
		global $wpdb;
		list( $rules ) = Lifecycle::table_names();
		try {
			$wpdb->query( "DROP TABLE `{$rules}`" );
			$wpdb->last_error = '';
			$values           = wp_list_pluck( $this->section(), 'value', 'label' );
			$this->assertStringStartsWith( 'Missing: ', $values['Tables'] );
			$this->assertSame( '', $wpdb->last_error );
			$this->assertStringContainsString( 'table is missing', $values['Problems'] );
		} finally {
			Lifecycle::install_site();
		}
	}

	public function test_the_section_runs_at_most_five_queries(): void {
		global $wpdb;
		$this->seed();
		foreach ( array( Lifecycle::VERSION_OPTION, 'perfredir_settings', 'perfredir_log_rows' ) as $option ) {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$before = $wpdb->num_queries;
		Diagnostics::debug_information( array() );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
	}

	/**
	 * The constant is set for this one test only.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_kill_switch_is_a_problem(): void {
		define( 'PERFORMANT_REDIRECTS_DISABLE', true );
		Lifecycle::install_site();
		$values = wp_list_pluck( $this->section(), 'value', 'label' );
		$this->assertSame( 'Yes', $values['Switched off by wp-config.php'] );
		$this->assertStringContainsString( 'switched off by wp-config.php', $values['Problems'] );
	}

	public function test_hit_counting_shows_on_or_off(): void {
		update_option( 'perfredir_settings', array( 'count_hits' => false ), false );
		$this->assertSame( 'Off', wp_list_pluck( $this->section(), 'value', 'label' )['Hit counting'] );
		update_option( 'perfredir_settings', array( 'count_hits' => true ), false );
		$this->assertSame( 'On', wp_list_pluck( $this->section(), 'value', 'label' )['Hit counting'] );
		$this->assertStringContainsString( 'Hit counting: On', SettingsTab::diagnostics_text() );
	}

	public function test_the_settings_tab_holds_the_same_lines(): void {
		$this->seed();
		ob_start();
		SettingsTab::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<textarea id="perfredir-diagnostics" readonly', $html );
		$this->assertStringContainsString( 'Rules in a chain: 1', $html );
		$this->assertStringContainsString( 'Problems: None', $html );
		$this->assertStringNotContainsString( 'secret-one', $html );
	}

	public function test_the_info_filter_is_added_only_in_admin(): void {
		$hook = array( Diagnostics::class, 'debug_information' );
		remove_all_filters( 'debug_information' );

		set_current_screen( 'front' );
		Diagnostics::register();
		$this->assertFalse( has_filter( 'debug_information', $hook ) );

		set_current_screen( 'dashboard' );
		Diagnostics::register();
		$this->assertNotFalse( has_filter( 'debug_information', $hook ) );
		set_current_screen( 'front' );
	}

	public function test_an_editor_gets_403_on_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		RulesScreen::render();
	}
}
