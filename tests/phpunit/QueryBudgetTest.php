<?php
/**
 * Database queries added by the plugin on the front end (SPEC §10 rows 1 and 3).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RequestHandler;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Counts queries made by RequestHandler::handle().
 */
class QueryBudgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		update_option( 'home', 'http://example.test' );
		RequestHandler::$terminator = '__return_null';
		add_filter( 'wp_redirect', '__return_false' );
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		parent::tear_down();
	}

	private function queries_for( string $url ): int {
		global $wpdb;
		$this->go_to( $url );
		$before = $wpdb->num_queries;
		RequestHandler::handle();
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
		$this->assertLessThanOrEqual( 3, $this->queries_for( 'http://example.test/nothing-here' ) );
	}
}
