<?php
/**
 * Database queries added by the plugin on the front end (SPEC §10 rows 1 and 3).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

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
		RequestHandler::$terminator = '__return_null';
		add_filter( 'wp_redirect', '__return_false' );
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		NotFoundLog::$cap_override  = null;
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
}
