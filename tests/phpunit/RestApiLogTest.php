<?php
/**
 * RestApi: the log routes.
 *
 * @package Performant\Redirects
 */

// Test code: compact request arrays, the WordPress REST globals and the kill-switch constant are the point.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\LogPruner;
use Performant\Redirects\NotFoundLog;
use Performant\Redirects\RuleStore;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers RestApi: the log routes.
 */
class RestApiLogTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		RuleStore::$cap_override = null;
		global $wp_rest_server;
		$wp_rest_server = null;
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

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-redirects/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function seed( int $count, int $hits = 1 ): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$now             = gmdate( 'Y-m-d H:i:s' );
		$values          = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s,%s,%d,%s,%s)', sha1( "/p$i" ), "/p$i", $hits, $now, $now );
		}
		$wpdb->query( "INSERT INTO {$table} (address_key,address,hits,first_seen,last_seen) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
	}

	private function log_count(): int {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
	}

	public function test_list_sorts_by_hits_then_id_and_searches(): void {
		NotFoundLog::record( '/a', null );
		NotFoundLog::record( '/b', null );
		NotFoundLog::record( '/b', 'example.org' );
		NotFoundLog::record( '/c', null );
		$data = $this->call( 'GET', '/log' )->get_data();
		$this->assertSame( array( '/b', '/a', '/c' ), array_column( $data['rows'], 'address' ) );
		$this->assertSame( 2, $data['rows'][0]['hits'] );
		$this->assertSame( 'example.org', $data['rows'][0]['referrer_host'] );
		$this->assertSame( 3, $data['total'] );
		$this->assertFalse( $data['full'] );
		$found = $this->call( 'GET', '/log', array( 'search' => 'c' ) )->get_data();
		$this->assertSame( array( '/c' ), array_column( $found['rows'], 'address' ) );
	}

	public function test_a_search_of_only_spaces_finds_only_addresses_with_them(): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$now             = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( '/two  spaces', '/none' ) as $address ) {
			$wpdb->insert( $table, array( 'address_key' => sha1( $address ), 'address' => $address, 'hits' => 1, 'first_seen' => $now, 'last_seen' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$response = $this->call( 'GET', '/log', array( 'search' => '  ' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( '/two  spaces' ), array_column( $response->get_data()['rows'], 'address' ) );
		$this->assertSame( 1, $response->get_data()['total'] );
		$this->assertSame( 2, $this->call( 'GET', '/log', array( 'search' => '' ) )->get_data()['total'] );
	}

	public function test_full_at_the_cap(): void {
		$this->seed( NotFoundLog::MAX_ROWS );
		$this->assertTrue( $this->call( 'GET', '/log', array( 'per_page' => 1 ) )->get_data()['full'] );
	}

	public function test_clear_deletes_nothing_and_schedules(): void {
		$this->seed( 1200 );
		$response = $this->call( 'DELETE', '/log' );
		$this->assertSame( 202, $response->get_status() );
		$this->assertTrue( $response->get_data()['clearing'] );
		$this->assertSame( 1200, $response->get_data()['remaining'] );
		$this->assertSame( 1200, $this->log_count() );
		$this->assertTrue( LogPruner::is_clearing() );
		$list = $this->call( 'GET', '/log' )->get_data();
		$this->assertTrue( $list['clearing'] );
		$this->assertSame( 1200, $list['remaining'] );
		LogPruner::cancel_clear();
	}

	public function test_delete_one_row(): void {
		NotFoundLog::record( '/gone', null );
		$id = $this->call( 'GET', '/log' )->get_data()['rows'][0]['id'];
		$this->assertSame( 200, $this->call( 'DELETE', "/log/$id" )->get_status() );
		$this->assertSame( 0, $this->log_count() );
		$this->assertSame( 404, $this->call( 'DELETE', "/log/$id" )->get_status() );
	}

	public function test_ignore_adds_the_path_and_removes_the_row(): void {
		NotFoundLog::record( '/stop-me', null );
		$id       = $this->call( 'GET', '/log' )->get_data()['rows'][0]['id'];
		$response = $this->call( 'POST', "/log/$id/ignore" );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/stop-me', $response->get_data()['ignored'] );
		$this->assertSame( 0, $this->log_count() );
		$this->assertSame( 1, count( array_keys( NotFoundLog::settings()['ignored_paths'], '/stop-me', true ) ) );
		$this->call( 'POST', '/log/999/ignore' );
		$this->assertSame( 404, $this->call( 'POST', '/log/999/ignore' )->get_status() );
		$this->assertTrue( NotFoundLog::is_ignored( '/stop-me' ) );
	}

	public function test_an_editor_gets_403_everywhere(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( 'GET', '/log' ), array( 'DELETE', '/log' ), array( 'DELETE', '/log/1' ), array( 'POST', '/log/1/ignore' ) ) as $call ) {
			$this->assertSame( 403, $this->call( $call[0], $call[1] )->get_status() );
		}
	}

	public function test_a_non_integer_id_is_no_route_and_changes_nothing(): void {
		$this->seed( 1 );
		$ignored = NotFoundLog::settings()['ignored_paths'];
		foreach ( array( array( 'DELETE', '/log/abc' ), array( 'POST', '/log/abc/ignore' ), array( 'DELETE', '/log/1x' ) ) as $call ) {
			$response = $this->call( $call[0], $call[1] );
			$this->assertSame( 404, $response->get_status() );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		}
		$this->assertSame( 1, $this->log_count() );
		$this->assertSame( $ignored, NotFoundLog::settings()['ignored_paths'] );
	}

	public function test_hostile_list_arguments_are_refused(): void {
		$this->seed( 2 );
		foreach ( array( array( 'per_page' => 100000 ), array( 'page' => 'x' ), array( 'search' => array( 'a' ) ) ) as $params ) {
			$this->assertSame( 400, $this->call( 'GET', '/log', $params )->get_status(), wp_json_encode( $params ) );
		}
		$this->assertSame( 2, $this->log_count() );
	}
}
