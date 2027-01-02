<?php
/**
 * Database queries added by the plugin on the front end (SPEC §10 rows 1 and 3).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\AddressWatcher;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\NotFoundLog;
use Performant\Redirects\RequestHandler;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Counts queries made by RequestHandler::handle().
 */
class QueryBudgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' ); // Plain permalinks would make every path the home page.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		update_option( 'home', 'http://example.test' );
		// A real site has its settings option in the autoloaded set, so reading it costs no query.
		update_option( 'perfredir_settings', array( 'count_hits' => false ), true );
		wp_load_alloptions( true );
		RequestHandler::$terminator = '__return_null';
		add_filter( 'wp_redirect', '__return_false' );
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		NotFoundLog::$cap_override  = null;
		AddressWatcher::$is_cli     = null;
		AddressWatcher::reset();
		remove_action( 'pre_post_update', array( AddressWatcher::class, 'remember' ) );
		remove_action( 'post_updated', array( AddressWatcher::class, 'compare' ) );
		parent::tear_down();
	}

	private function queries_for( string $url ): int {
		global $wpdb;
		$this->go_to( $url );
		$before = $wpdb->num_queries;
		RequestHandler::handle();
		NotFoundLog::handle();
		return $wpdb->num_queries - $before;
	}

	public function test_normal_page_and_front_page_add_none() {
		$id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$this->assertSame( 0, $this->queries_for( get_permalink( $id ) ) );
		$this->assertSame( 0, $this->queries_for( 'http://example.test/' ) );
	}

	public function test_matched_404_adds_one() {
		RuleStore::add(
			array(
				'source' => '/old',
				'target' => '/new',
				'kind'   => 301,
			)
		);
		$this->assertSame( 1, $this->queries_for( 'http://example.test/old' ) );
	}

	public function test_a_404_with_a_query_string_stays_in_budget_and_the_lookup_is_one_statement(): void {
		global $wpdb;
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfredir_prune' );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/nothing?m=1' ) );

		$lookups = array();
		$spy     = static function ( $sql ) use ( &$lookups ) {
			if ( false !== strpos( $sql, 'lookup_key IN' ) ) {
				$lookups[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$this->queries_for( 'http://example.test/nothing?m=1' );
		$this->queries_for( 'http://example.test/nothing' );
		remove_filter( 'query', $spy );

		$this->assertCount( 2, $lookups );
		$this->assertStringContainsString( 'OR query_path_key =', $lookups[0] );
		$this->assertStringNotContainsString( 'query_path_key', $lookups[1] );
	}

	public function test_a_redirect_adds_one_with_counting_off_and_two_with_it_on(): void {
		RuleStore::add(
			array(
				'source' => '/old',
				'target' => '/new',
				'kind'   => 301,
			)
		);
		update_option( 'perfredir_settings', array( 'count_hits' => false ), false );
		$this->assertSame( 1, $this->queries_for( 'http://example.test/old' ) );
		update_option( 'perfredir_settings', array( 'count_hits' => true ), false );
		$this->assertSame( 2, $this->queries_for( 'http://example.test/old' ) );
	}

	public function test_a_normal_page_with_counting_on_adds_none_and_two_hooks(): void {
		global $wp_filter;
		update_option( 'perfredir_settings', array( 'count_hits' => true ), false );
		$id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$this->assertSame( 0, $this->queries_for( get_permalink( $id ) ) );
		remove_all_actions( 'template_redirect' );
		RequestHandler::register();
		$this->assertSame( 2, array_sum( array_map( 'count', $wp_filter['template_redirect']->callbacks ) ) );
	}

	public function test_unmatched_404_adds_at_most_three() {
		// The daily prune event is scheduled once, on the first row ever; it is not a per-request cost.
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfredir_prune' );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/nothing-here' ) );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/nothing-here' ) );
	}

	public function test_404_on_a_full_log_adds_at_most_three() {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfredir_prune' );
		NotFoundLog::$cap_override = 1;
		$this->queries_for( 'http://example.test/first' );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/second' ) );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/first' ) );
	}

	public function test_v02_settings_on_a_front_end_page_adds_none_and_no_watcher(): void {
		update_option(
			'perfredir_settings',
			array(
				'redirect_on_change' => true,
				'count_hits'         => true,
			),
			false
		);
		$id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		foreach ( array( '/%postname%/', '' ) as $structure ) {
			$this->set_permalink_structure( $structure );
			$url = get_permalink( $id );
			$this->assertSame( 0, $this->queries_for( $url ), $url );
			$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $url, PHP_URL_PATH ) . ( '' === $structure ? '?page_id=' . $id : '' );
			AddressWatcher::$is_cli = false;
			AddressWatcher::register();
			$this->assertFalse( has_action( 'pre_post_update', array( AddressWatcher::class, 'remember' ) ), $url );
			$this->assertFalse( has_action( 'post_updated', array( AddressWatcher::class, 'compare' ) ), $url );
		}
	}

	public function test_a_post_save_with_the_watcher_on_adds_at_most_three(): void {
		global $wpdb;
		AddressWatcher::$is_cli = true;
		AddressWatcher::register();
		$off = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'off',
			)
		);
		$on  = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'on',
			)
		);

		update_option( 'perfredir_settings', array( 'redirect_on_change' => false ), false );
		$before = $wpdb->num_queries;
		wp_update_post(
			array(
				'ID'        => $off,
				'post_name' => 'off-2',
			)
		);
		$without = $wpdb->num_queries - $before;

		update_option( 'perfredir_settings', array( 'redirect_on_change' => true ), false );
		$before = $wpdb->num_queries;
		wp_update_post(
			array(
				'ID'        => $on,
				'post_name' => 'on-2',
			)
		);
		$with = $wpdb->num_queries - $before;

		$this->assertSame( 1, RuleStore::count() );
		$this->assertLessThanOrEqual( 3, $with - $without );
	}

	public function test_a_pattern_list_is_read_only_after_a_miss_and_the_budget_holds(): void {
		global $wpdb;
		for ( $i = 1; $i <= 100; $i++ ) {
			$added = RuleStore::add(
				array(
					'source' => "/p{$i}/(.*)",
					'target' => '/n/$1',
					'kind'   => 301,
					'match'  => 'regex',
				)
			);
			$this->assertNotWPError( $added );
		}
		$reads = 0;
		$spy   = static function ( $sql ) use ( &$reads ) {
			if ( false !== strpos( $sql, "`match` = 'regex'" ) ) {
				++$reads;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$this->assertSame( 0, $this->queries_for( get_permalink( $id ) ) );
		$this->assertSame( 0, $reads );
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfredir_prune' );
		update_option( 'perfredir_settings', array( 'count_hits' => false ), false );
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/nothing-here' ) );
		$this->assertSame( 2, $this->queries_for( 'http://example.test/p5/x' ) );
		remove_filter( 'query', $spy );
	}
}
