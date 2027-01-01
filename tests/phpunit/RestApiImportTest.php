<?php
/**
 * RestApi: the import and export routes.
 *
 * @package Performant\Redirects
 */

// Test code: compact request arrays, the WordPress REST globals and the kill-switch constant are the point.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.NamingConventions.PrefixAllGlobals

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers RestApi: the import and export routes.
 */
class RestApiImportTest extends WP_UnitTestCase {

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

	private function upload( string $csv, bool $replace = false ) {
		$tmp = wp_tempnam( 'csv' );
		file_put_contents( $tmp, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$request = new WP_REST_Request( 'POST', '/performant-redirects/v1/import/check' );
		$request->set_file_params( array( 'file' => array( 'tmp_name' => $tmp, 'name' => 'r.csv', 'size' => strlen( $csv ) ) ) );
		$request->set_param( 'replace', $replace );
		$response = rest_get_server()->dispatch( $request );
		wp_delete_file( $tmp );
		return $response;
	}

	private function rules_count(): int {
		return (int) $this->call( 'GET', '/rules' )->get_data()['total'];
	}

	public function test_check_then_import_in_steps(): void {
		$this->call( 'POST', '/rules', array( 'source' => '/dup', 'target' => '/x' ) );
		$csv = "source,target,kind,match\n/a1,/t1,301,exact\n/a2,/t2,301,exact\n/a3,/t3,301,exact\n/a4,/t4,301,exact\n/a5,/t5,301,exact\n/loop,/loop,301,exact\n/wp-admin/x,/t,301,exact\n/dup,/y,301,exact\n";

		$response = $this->upload( $csv );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 5, $data['valid_count'] );
		$this->assertCount( 3, $data['errors'] );
		$this->assertSame( array( 7, 8, 9 ), array_column( $data['errors'], 'line' ) );
		$this->assertSame( 1, $this->rules_count() );

		$done = $this->call( 'POST', '/import', array( 'token' => $data['token'], 'offset' => 0 ) )->get_data();
		$this->assertSame( 5, $done['imported'] );
		$this->assertNull( $done['next_offset'] );
		$this->assertSame( 6, $this->rules_count() );
		$this->assertSame( 404, $this->call( 'POST', '/import', array( 'token' => $data['token'] ) )->get_status() );
	}

	public function test_1200_rows_import_in_three_calls(): void {
		$csv = "source,target,kind,match\n";
		for ( $i = 1; $i <= 1200; $i++ ) {
			$csv .= "/old$i,/new$i,301,exact\n";
		}
		$token  = $this->upload( $csv )->get_data()['token'];
		$offset = 0;
		$calls  = 0;
		$total  = 0;
		while ( null !== $offset ) {
			$data   = $this->call( 'POST', '/import', array( 'token' => $token, 'offset' => $offset ) )->get_data();
			$total += $data['imported'];
			$offset = $data['next_offset'];
			++$calls;
		}
		$this->assertSame( 3, $calls );
		$this->assertSame( 1200, $total );
	}

	public function test_another_users_token_is_404_and_cancel_drops_it(): void {
		$token = $this->upload( "source,target,kind,match\n/a,/b,301,exact\n" )->get_data()['token'];
		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->call( 'POST', '/import', array( 'token' => $token ) );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfredir_import_gone', $response->get_data()['code'] );
		wp_set_current_user( $admin );
		$this->assertSame( 200, $this->call( 'DELETE', "/import/$token" )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/import', array( 'token' => $token ) )->get_status() );
	}

	public function test_refusals(): void {
		$big = $this->upload( str_repeat( 'a', 2097153 ) );
		$this->assertSame( 413, $big->get_status() );
		$this->assertSame( 'perfredir_csv_too_big', $big->get_data()['code'] );
		$bin = $this->upload( "source,target,kind,match\n\0\xff" );
		$this->assertSame( 415, $bin->get_status() );
		$this->assertSame( 400, $this->upload( "a,b\n1,2\n" )->get_status() );
	}

	public function test_export_is_csv(): void {
		$this->call( 'POST', '/rules', array( 'source' => '/old', 'target' => '/new' ) );
		$response = $this->call( 'GET', '/export' );
		$this->assertStringStartsWith( "\"source\",\"target\",\"kind\",\"match\"\n", $response->get_data() );
		$headers = $response->get_headers();
		$this->assertSame( 'text/csv; charset=utf-8', $headers['Content-Type'] );
		$this->assertStringContainsString( 'attachment; filename="redirects-', $headers['Content-Disposition'] );
	}

	public function test_an_editor_gets_403_everywhere(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( 'POST', '/import/check' ), array( 'POST', '/import' ), array( 'DELETE', '/import/abc' ), array( 'GET', '/export' ) ) as $call ) {
			$this->assertSame( 403, $this->call( $call[0], $call[1], array( 'token' => 'abc' ) )->get_status() );
		}
	}

	public function test_a_token_with_other_characters_is_no_route(): void {
		$this->upload( "source,target,kind,match\n/a,/b,301,exact\n" );
		foreach ( array( 'a-b', 'a_b', '..%2f', 'a.b' ) as $token ) {
			$response = $this->call( 'DELETE', "/import/$token" );
			$this->assertSame( 404, $response->get_status(), $token );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $token );
		}
		$this->assertSame( 0, $this->rules_count() );
	}

	public function test_hostile_import_arguments_store_nothing(): void {
		$this->assertSame( 400, $this->call( 'POST', '/import', array( 'token' => array( 'x' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/import', array( 'token' => '<script>' ) )->get_status() );
		$this->assertSame( 0, $this->rules_count() );
	}

	public function test_source_route_and_the_old_route_give_the_same_report(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'redirection_items';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$this->assertSame( 404, $this->call( 'POST', '/import/source/redirection' )->get_status() );
		$wpdb->query( "CREATE TABLE {$table} ( id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, regex tinyint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL DEFAULT 'url', action_code int unsigned NOT NULL DEFAULT 301, action_data mediumtext, match_type varchar(20) NOT NULL DEFAULT 'url', PRIMARY KEY (id) )" );
		try {
			$wpdb->insert( $table, array( 'url' => '/old', 'action_data' => '/new' ) );
			$new = $this->call( 'POST', '/import/source/redirection' );
			$old = $this->call( 'POST', '/import/redirection' );
			$this->assertSame( 200, $new->get_status() );
			$this->assertSame( 1, $new->get_data()['valid_count'] );
			$this->assertSame( $old->get_data()['valid_count'], $new->get_data()['valid_count'] );
			$this->assertSame( $old->get_data()['errors'], $new->get_data()['errors'] );
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}

	public function test_an_unknown_source_is_400_and_an_editor_gets_403(): void {
		$response = $this->call( 'POST', '/import/source/nope' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_unknown_source', $response->get_data()['code'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/import/source/redirection' )->get_status() );
	}
}
