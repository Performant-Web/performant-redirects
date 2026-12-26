<?php
/**
 * RulesScreen: the save and list handlers and the page.
 *
 * @package Performant\Redirects
 */

// Test code: raw superglobals and the kill-switch constant are the point.
// phpcs:disable WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery

namespace Performant\Redirects\Tests;

use Performant\Redirects\Guard;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/RulesScreen.php and src/RulesTable.php.
 */
class RulesScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-redirects' );
	}

	public function tear_down() {
		RuleStore::$cap_override = null;
		$_GET                    = array();
		$_POST                   = array();
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function add( string $source, string $target ): int {
		$id = RuleStore::add(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	private function save( string $source, string $target, int $kind = 301 ): array {
		return RulesScreen::save(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => $kind,
			)
		);
	}

	private function page(): string {
		ob_start();
		RulesScreen::render();
		return (string) ob_get_clean();
	}

	public function test_save_stores_a_301() {
		$notice = $this->save( '/old', '/new' );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 1, RuleStore::count() );
		$this->assertSame( 301, RuleStore::list( 1 )['rows'][0]['kind'] );
	}

	public function test_loop_is_refused_with_the_chain() {
		$this->add( '/b', '/a' );
		$notice = $this->save( '/a', '/b' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( '/a → /b → /a', $notice['message'] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_wp_admin_is_refused() {
		$notice = $this->save( '/wp-admin', '/new' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_live_page_warning() {
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_status' => 'publish',
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		$notice = $this->save( '/about', '/new' );
		$this->assertSame( 'warning', $notice['type'] );
		$this->assertStringContainsString( 'WordPress already has a page here', $notice['message'] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_cap_is_refused_with_the_export_link() {
		RuleStore::$cap_override = 1;
		$this->add( '/one', '/x' );
		$notice = $this->save( '/two', '/y' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'the most this plugin keeps. Delete some, or export them first.', $notice['message'] );
		$this->assertStringContainsString( '/export', $notice['link'][0] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_missing_nonce_and_editor_write_nothing() {
		add_filter(
			'wp_die_handler',
			static function () {
				return static function () {
					throw new \RuntimeException( 'died' );
				};
			}
		);
		$_POST = array(
			'source' => '/old',
			'target' => '/new',
			'kind'   => 301,
		);
		try {
			RulesScreen::handle_save();
			$this->fail( 'A missing nonce must stop the request.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['perfredir_nonce'] = wp_create_nonce( RulesScreen::NONCE );
		try {
			RulesScreen::handle_save();
			$this->fail( 'An editor must be refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_flatten_points_a_to_c() {
		$a = $this->add( '/a', '/b' );
		$this->add( '/b', '/c' );
		RulesScreen::list_action( array( 'perfredir_do' => 'flatten:' . $a ) );
		$this->assertSame( '/c', RuleStore::get( $a )['target'] );
	}

	public function test_delete_and_bulk_delete() {
		$a = $this->add( '/a', '/x' );
		$b = $this->add( '/b', '/y' );
		$c = $this->add( '/c', '/z' );
		RulesScreen::list_action( array( 'perfredir_do' => 'delete:' . $a ) );
		$this->assertNull( RuleStore::get( $a ) );
		RulesScreen::list_action(
			array(
				'action' => 'delete',
				'ids'    => array( $b, $c ),
			)
		);
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_page_shows_chain_and_kill_switch() {
		$this->add( '/a', '/b' );
		$this->add( '/b', '/c' );
		define( 'PERFORMANT_REDIRECTS_DISABLE', true );
		$html = $this->page();
		$this->assertStringContainsString( 'Chain: /a → /b → /c', $html );
		$this->assertStringContainsString( 'Point /a to /c', $html );
		$this->assertStringContainsString( 'All rules are switched off by', $html );
		$this->assertStringContainsString( 'Browsers remember a 301', $html );
	}

	public function test_empty_state() {
		$this->assertStringContainsString( 'No redirects yet. Add one, or import a CSV.', $this->page() );
	}

	public function test_page_with_10000_rules_runs_at_most_12_queries() {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$rows  = array();
		for ( $i = 1; $i <= 10000; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s, %s, 'exact', %s, 301, %s)", \Performant\Redirects\Matcher::key( 'exact', "/p{$i}" ), "/p{$i}", "/q{$i}", '2026-01-01 00:00:00' );
		}
		foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO `{$table}` (lookup_key, source, `match`, target, kind, created) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		$before = $wpdb->num_queries;
		$html   = $this->page();
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
		$this->assertStringContainsString( '/p10000', $html );
	}

	public function test_the_list_shows_exact_with_query_for_a_query_rule() {
		$this->add( '/page?m=1', '/page' );
		$this->assertStringContainsString( 'Exact, with query', $this->page() );
	}
}
