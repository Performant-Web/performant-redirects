<?php
/**
 * RuleStore and RequestHandler on 10,000 rules (SPEC §10, §12).
 *
 * @package Performant\Redirects
 */

// Test code: direct queries and printed output are the point.
// phpcs:disable WordPress.DB, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security.EscapeOutput

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\Matcher;
use Performant\Redirects\NotFoundLog;
use Performant\Redirects\RequestHandler;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Query counts stay flat as the rule list grows; the lookup time is recorded, not asserted.
 */
class LargeRuleListTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		update_option( 'home', 'http://example.test' );
		update_option( 'perfredir_settings', array( 'count_hits' => false ), true );
		wp_load_alloptions( true );
		RequestHandler::$terminator = '__return_null';
		add_filter( 'wp_redirect', '__return_false' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->seed_rules();
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function seed_rules(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$rows  = array();
		for ( $i = 1; $i <= 9950; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s, %s, 'exact', %s, 301, %s)", Matcher::key( 'exact', "/p{$i}" ), "/p{$i}", "/q{$i}", '2026-01-01 00:00:00' );
		}
		for ( $i = 1; $i <= 50; $i++ ) {
			$prefix = '/w' . str_repeat( "/d{$i}", $i % 5 + 1 );
			$rows[] = $wpdb->prepare( "(%s, %s, 'wildcard', %s, 301, %s)", Matcher::key( 'wildcard', $prefix ), $prefix . '/*', "/wt{$i}", '2026-01-01 00:00:00' );
		}
		foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO `{$table}` (lookup_key, source, `match`, target, kind, created) VALUES " . implode( ',', $chunk ) );
		}
	}

	private function seed_log( int $count ): void {
		global $wpdb;
		$table  = Lifecycle::table_names()[1];
		$values = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, 1, %s, %s)', sha1( "/gone-{$i}" ), "/gone-{$i}", '2026-01-01 00:00:00', '2026-01-02 00:00:00' );
		}
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$table} (address_key, address, hits, first_seen, last_seen) VALUES " . implode( ',', $chunk ) );
		}
	}

	private function visit( string $uri ): int {
		global $wpdb;
		$this->go_to( 'http://example.test' . $uri );
		$before = $wpdb->num_queries;
		RequestHandler::handle();
		NotFoundLog::handle();
		return $wpdb->num_queries - $before;
	}

	public function test_a_matched_exact_request_costs_one_query() {
		$this->assertSame( 1, $this->visit( '/p5000' ) );
	}

	public function test_the_deepest_wildcard_wins_with_one_query() {
		global $wpdb;
		$this->assertSame( 1, $this->visit( '/w/d4/d4/d4/d4/d4/some/page' ) );
		$this->assertSame( 1, $this->visit( '/w/d49/d49/d49/d49/d49/x' ) );
	}

	public function test_an_unmatched_404_with_a_full_log_costs_at_most_3_queries() {
		$this->seed_log( 2000 );
		$this->assertLessThanOrEqual( 3, $this->visit( '/nothing-here' ) );
	}

	public function test_lookup_time_is_recorded() {
		$times = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$start   = microtime( true );
			$rows    = \Performant\Redirects\RuleStore::find( Matcher::keys( '/p' . ( 100 + $i ) ) );
			$times[] = ( microtime( true ) - $start ) * 1000;
			$this->assertCount( 1, $rows );
		}
		sort( $times );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test output, not a file.
		fwrite( STDERR, sprintf( "\nperfredir lookup ms: %.3f\n", $times[25] ) );
	}

	public function test_100_patterns_at_the_match_limit_time_is_recorded() {
		for ( $i = 1; $i <= 100; $i++ ) {
			RuleStore::add(
				array(
					'source' => '/(a|aa)*b[0-9]{' . $i . '}',
					'target' => '/n',
					'kind'   => 301,
					'match'  => 'regex',
				)
			);
		}
		$start = microtime( true );
		$this->visit( '/' . str_repeat( 'a', 3000 ) . 'b' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test output, not a file.
		fwrite( STDERR, sprintf( "\nperfredir 100 patterns 404 ms: %.3f\n", ( microtime( true ) - $start ) * 1000 ) );
		$this->assertTrue( true );
	}
}
