<?php
/**
 * RestApi: the rules routes.
 *
 * @package Performant\Redirects
 */

// Test code: compact request arrays, the WordPress REST globals and the kill-switch constant are the point.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.NamingConventions.PrefixAllGlobals

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Arrays.ArrayDeclarationSpacing

namespace Performant\Redirects\Tests;

use Performant\Redirects\AddressWatcher;
use Performant\Redirects\Guard;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the rules half of src/RestApi.php.
 */
class RestApiRulesTest extends WP_UnitTestCase {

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

	private function add( string $source, string $target ): int {
		$response = $this->call( 'POST', '/rules', array( 'source' => $source, 'target' => $target ) );
		$this->assertSame( 201, $response->get_status() );
		return $response->get_data()['id'];
	}

	public function test_add_and_list(): void {
		$id       = $this->add( '/old', '/new' );
		$response = $this->call( 'GET', '/rules' );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 1, $data['pages'] );
		$this->assertSame( $id, $data['rules'][0]['id'] );
		$this->assertSame( '/old', $data['rules'][0]['source'] );
		$this->assertSame( 301, $data['rules'][0]['kind'] );
		$this->assertNull( $data['rules'][0]['chain'] );
		$this->assertSame( '1', (string) $response->get_headers()['X-WP-Total'] );
	}

	public function test_list_shows_a_chain(): void {
		$this->add( '/a', '/b' );
		$this->add( '/b', '/c' );
		$rules  = $this->call( 'GET', '/rules' )->get_data()['rules'];
		$chains = array_filter( wp_list_pluck( $rules, 'chain' ) );
		$this->assertCount( 1, $chains );
		$this->assertSame( array( '/a', '/b', '/c' ), array_values( $chains )[0] );
	}

	public function test_add_returns_warning_key(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/x', 'target' => '/y' ) );
		$this->assertArrayHasKey( 'warning', $response->get_data() );
		$this->assertNull( $response->get_data()['warning'] );
	}

	public function test_update_and_missing(): void {
		$id       = $this->add( '/old', '/new' );
		$response = $this->call( 'PUT', "/rules/$id", array( 'source' => '/old', 'target' => '/other', 'kind' => 302 ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/other', $response->get_data()['target'] );
		$this->assertSame( 302, $response->get_data()['kind'] );

		$missing = $this->call( 'PUT', '/rules/99999', array( 'source' => '/q', 'target' => '/r' ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'perfredir_not_found', $missing->as_error()->get_error_code() );
	}

	public function test_410_needs_no_target(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/gone', 'kind' => 410 ) );
		$this->assertSame( 201, $response->get_status() );
	}

	public function test_delete(): void {
		$id = $this->add( '/old', '/new' );
		$ok = $this->call( 'DELETE', "/rules/$id" );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( array( 'deleted' => true, 'id' => $id ), $ok->get_data() );
		$this->assertSame( 404, $this->call( 'DELETE', "/rules/$id" )->get_status() );
	}

	/**
	 * Delete is not blocked by the kill switch.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_delete_works_with_the_kill_switch(): void {
		$id = $this->add( '/old', '/new' );
		define( 'PERFORMANT_REDIRECTS_DISABLE', true );
		$this->assertSame( 200, $this->call( 'DELETE', "/rules/$id" )->get_status() );
	}

	public function test_loop_is_refused_with_its_chain(): void {
		$this->add( '/a', '/b' );
		$response = $this->call( 'POST', '/rules', array( 'source' => '/b', 'target' => '/a' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_loop', $response->as_error()->get_error_code() );
		$this->assertNotEmpty( $response->as_error()->get_error_data()['chain'] );
	}

	public function test_protected_source_is_refused(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/wp-login.php', 'target' => '/x' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_protected_source', $response->as_error()->get_error_code() );
	}

	public function test_duplicate_is_409(): void {
		$this->add( '/old', '/new' );
		$response = $this->call( 'POST', '/rules', array( 'source' => '/old', 'target' => '/z' ) );
		$this->assertSame( 409, $response->get_status() );
	}

	public function test_cap_is_409_with_export_link(): void {
		RuleStore::$cap_override = 1;
		$this->add( '/one', '/two' );
		$response = $this->call( 'POST', '/rules', array( 'source' => '/three', 'target' => '/four' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfredir_rule_cap', $response->as_error()->get_error_code() );
		$this->assertStringContainsString( 'performant-redirects/v1/export', $response->as_error()->get_error_data()['export'] );
	}

	public function test_bad_args_are_400(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/a', 'target' => '/b', 'kind' => 304 ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/rules', array( 'per_page' => 500 ) )->get_status() );
	}

	public function test_a_search_of_only_spaces_finds_only_rules_with_them(): void {
		global $wpdb;
		$spaced = $this->add( '/spaced', '/new' );
		$this->add( '/plain', '/new' );
		list( $table ) = Lifecycle::table_names();
		$wpdb->update( $table, array( 'target' => '/two  spaces' ), array( 'id' => $spaced ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$response = $this->call( 'GET', '/rules', array( 'search' => '  ' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( '/spaced' ), array_column( $response->get_data()['rules'], 'source' ) );
		$this->assertCount( 2, $this->call( 'GET', '/rules', array( 'search' => '' ) )->get_data()['rules'] );
	}

	public function test_flatten(): void {
		$this->add( '/a', '/b' );
		$first = $this->add( '/b', '/c' );
		$a     = $this->call( 'GET', '/rules', array( 'search' => '/a' ) )->get_data()['rules'][0];
		$this->assertSame( '/a', $a['source'] );
		$response = $this->call( 'POST', "/rules/{$a['id']}/flatten" );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/c', $response->get_data()['target'] );

		$plain = $this->call( 'POST', "/rules/$first/flatten" );
		$this->assertSame( 200, $plain->get_status() );
		$this->assertSame( '/c', $plain->get_data()['target'] );
		$this->assertSame( 404, $this->call( 'POST', '/rules/99999/flatten' )->get_status() );
	}

	public function test_missing_table_is_503(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$response = $this->call( 'GET', '/rules' );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfredir_missing_table', $response->as_error()->get_error_code() );
	}

	public function test_too_long_chain_is_refused_with_its_chain(): void {
		for ( $i = 0; $i < Guard::MAX_STEPS; $i++ ) {
			$this->add( "/s$i", '/s' . ( $i + 1 ) );
		}
		$response = $this->call( 'POST', '/rules', array( 'source' => '/head', 'target' => '/s0' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_too_long', $response->as_error()->get_error_code() );
		$this->assertNotEmpty( $response->as_error()->get_error_data()['chain'] );
	}

	public function test_update_into_a_loop_is_refused_and_nothing_changes(): void {
		$this->add( '/a', '/b' );
		$id       = $this->add( '/b', '/c' );
		$response = $this->call( 'PUT', "/rules/$id", array( 'source' => '/b', 'target' => '/a' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_loop', $response->as_error()->get_error_code() );
		$this->assertNotEmpty( $response->as_error()->get_error_data()['chain'] );
		$this->assertSame( '/c', RuleStore::get( $id )['target'] );
	}

	public function test_editor_gets_403_and_no_data(): void {
		$id = $this->add( '/secret-source', '/secret-target' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$calls = array(
			array( 'GET', '/rules' ),
			array( 'POST', '/rules' ),
			array( 'PUT', "/rules/$id" ),
			array( 'DELETE', "/rules/$id" ),
			array( 'POST', "/rules/$id/flatten" ),
		);
		foreach ( $calls as $call ) {
			$response = $this->call( $call[0], $call[1], array( 'source' => '/q', 'target' => '/r' ) );
			$this->assertSame( 403, $response->get_status(), implode( ' ', $call ) );
			$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );
			$this->assertStringNotContainsString( 'secret', wp_json_encode( $response->get_data() ) );
		}
		$this->assertNotNull( RuleStore::get( $id ) );
	}

	private function add_automatic( string $source, string $target ): int {
		$checked = RuleStore::validate(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
			)
		);
		return RuleStore::insert( $checked, 'auto' );
	}

	public function test_each_rule_says_its_origin(): void {
		$this->add( '/typed', '/a' );
		$this->add_automatic( '/auto', '/b' );
		$rules   = $this->call( 'GET', '/rules' )->get_data()['rules'];
		$origins = array_column( $rules, 'origin', 'source' );
		$this->assertSame( 'manual', $origins['/typed'] );
		$this->assertSame( 'auto', $origins['/auto'] );
	}

	public function test_origin_filter_lists_only_that_origin(): void {
		$this->add( '/typed', '/a' );
		$this->add_automatic( '/auto', '/b' );
		$auto   = $this->call( 'GET', '/rules', array( 'origin' => 'auto' ) );
		$manual = $this->call( 'GET', '/rules', array( 'origin' => 'manual' ) );
		$this->assertSame( 200, $auto->get_status() );
		$this->assertSame( array( '/auto' ), array_column( $auto->get_data()['rules'], 'source' ) );
		$this->assertSame( array( '/typed' ), array_column( $manual->get_data()['rules'], 'source' ) );
	}

	public function test_any_other_origin_is_400(): void {
		$this->assertSame( 400, $this->call( 'GET', '/rules', array( 'origin' => 'x' ) )->get_status() );
	}

	public function test_editing_an_automatic_rule_makes_it_manual(): void {
		$id = $this->add_automatic( '/auto', '/b' );
		$this->assertSame( 200, $this->call( 'PUT', "/rules/$id", array( 'source' => '/auto', 'target' => '/c' ) )->get_status() );
		$this->assertSame( 'manual', RuleStore::get( $id )['origin'] );
	}

	public function test_dismiss_clears_the_skipped_list_and_an_editor_gets_403(): void {
		update_option( AddressWatcher::SKIPPED_OPTION, array( array( 'reason' => 'loop', 'old' => '/a', 'new' => '/b', 'time' => time() ) ), false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'DELETE', '/rules/skipped' )->get_status() );
		$this->assertNotEmpty( get_option( AddressWatcher::SKIPPED_OPTION ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->call( 'DELETE', '/rules/skipped' )->get_status() );
		$this->assertFalse( get_option( AddressWatcher::SKIPPED_OPTION, false ) );
	}

	private function set_hits( int $id, int $hits ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table_names()[0], array( 'hits' => $hits ), array( 'id' => $id ) );
	}

	public function test_orderby_hits_and_never_used(): void {
		$a = $this->add( '/a', '/x' );
		$b = $this->add( '/b', '/x' );
		$this->add( '/c', '/x' );
		$this->set_hits( $a, 2 );
		$this->set_hits( $b, 9 );
		$data = $this->call( 'GET', '/rules', array( 'orderby' => 'hits', 'order' => 'desc' ) )->get_data();
		$this->assertSame( $b, $data['rules'][0]['id'] );
		$this->assertSame( 9, $data['rules'][0]['hits'] );
		$this->assertNull( $data['rules'][0]['last_hit'] );
		$this->assertFalse( $data['rules'][0]['counting'] );
		$never = $this->call( 'GET', '/rules', array( 'never_used' => '1' ) )->get_data();
		$this->assertSame( 1, $never['total'] );
	}

	public function test_orderby_hits_asc_and_last_hit_both_ways(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$a     = $this->add( '/a', '/x' );
		$b     = $this->add( '/b', '/x' );
		$c     = $this->add( '/c', '/x' );
		$this->set_hits( $a, 2 );
		$this->set_hits( $b, 9 );
		$wpdb->update( $table, array( 'last_hit' => '2026-01-01 00:00:00' ), array( 'id' => $a ) );
		$wpdb->update( $table, array( 'last_hit' => '2026-02-01 00:00:00' ), array( 'id' => $b ) );
		$ids = static function ( $data ) {
			return array_column( $data['rules'], 'id' );
		};
		$get = function ( $orderby, $order ) use ( $ids ) {
			return $ids( $this->call( 'GET', '/rules', array( 'orderby' => $orderby, 'order' => $order ) )->get_data() );
		};
		$this->assertSame( array( $c, $a, $b ), $get( 'hits', 'asc' ) );
		$this->assertSame( array( $c, $a, $b ), $get( 'last_hit', 'asc' ), 'NULL last_hit sorts first ascending, as MySQL does.' );
		$this->assertSame( array( $b, $a, $c ), $get( 'last_hit', 'desc' ), 'NULL last_hit sorts last descending, as MySQL does.' );
	}

	public function test_reset_clears_last_hit(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$id    = $this->add( '/a', '/x' );
		$wpdb->update( $table, array( 'hits' => 3, 'last_hit' => '2026-01-01 00:00:00' ), array( 'id' => $id ) );
		$this->call( 'POST', '/rules/hits/reset', array( 'offset' => 0 ) );
		$this->assertNull( $wpdb->get_var( "SELECT last_hit FROM {$table} WHERE id = " . (int) $id ), 'last_hit is NULL after a reset.' ); // phpcs:ignore WordPress.DB
	}

	public function test_reset_with_a_missing_table_is_503(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$response = $this->call( 'POST', '/rules/hits/reset', array( 'offset' => 0 ) );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfredir_missing_table', $response->as_error()->get_error_code() );
	}

	public function test_bad_orderby_is_400(): void {
		$response = $this->call( 'GET', '/rules', array( 'orderby' => 'bogus' ) );
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_reset_runs_in_batches_of_500(): void {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		for ( $i = 0; $i < 1200; $i++ ) {
			$wpdb->insert( $table, array( 'source' => "/s{$i}", 'target' => '/t', 'kind' => 301, 'match' => 'exact', 'lookup_key' => "k{$i}", 'hits' => 5, 'last_hit' => '2026-01-01 00:00:00', 'created' => '2026-01-01 00:00:00' ) );
		}
		$this->assertSame( 500, $this->call( 'POST', '/rules/hits/reset', array( 'offset' => 0 ) )->get_data()['next_offset'] );
		$this->assertSame( 1000, $this->call( 'POST', '/rules/hits/reset', array( 'offset' => 500 ) )->get_data()['next_offset'] );
		$this->assertNull( $this->call( 'POST', '/rules/hits/reset', array( 'offset' => 1000 ) )->get_data()['next_offset'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE hits <> 0 OR last_hit IS NOT NULL" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_an_editor_gets_403_on_hit_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/rules/hits/reset' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/rules', array( 'orderby' => 'hits' ) )->get_status() );
	}

	public function test_a_non_integer_id_is_no_route_and_changes_nothing(): void {
		$id = $this->add( '/old', '/new' );
		foreach ( array( array( 'POST', '/rules/abc' ), array( 'DELETE', '/rules/abc' ), array( 'POST', '/rules/abc/flatten' ), array( 'DELETE', "/rules/{$id}x" ) ) as $call ) {
			$response = $this->call( $call[0], $call[1], array( 'source' => '/x', 'target' => '/y' ) );
			$this->assertSame( 404, $response->get_status() );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		}
		$data = $this->call( 'GET', '/rules' )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( '/old', $data['rules'][0]['source'] );
	}

	public function test_hostile_arguments_are_refused_and_nothing_is_stored(): void {
		$hostile = array(
			'kind 200'     => array( 'source' => '/a', 'target' => '/b', 'kind' => 200 ),
			'kind text'    => array( 'source' => '/a', 'target' => '/b', 'kind' => '301; DROP' ),
			'array source' => array( 'source' => array( '/a' ), 'target' => '/b' ),
			'array target' => array( 'source' => '/a', 'target' => array( '/b' ) ),
			'long source'  => array( 'source' => '/' . str_repeat( 'a', 1001 ), 'target' => '/b' ),
			'long target'  => array( 'source' => '/a', 'target' => '/' . str_repeat( 'b', 2001 ) ),
			'missing'      => array( 'target' => '/b' ),
		);
		foreach ( $hostile as $label => $params ) {
			$response = $this->call( 'POST', '/rules', $params );
			$this->assertSame( 400, $response->get_status(), $label );
			$this->assertSame( 'rest_invalid_param' === $response->get_data()['code'] || 'rest_missing_callback_param' === $response->get_data()['code'], true, $label );
		}
		$this->assertSame( 0, $this->call( 'GET', '/rules' )->get_data()['total'] );
	}

	public function test_hostile_list_arguments_are_refused(): void {
		foreach ( array( array( 'per_page' => 1000 ), array( 'page' => 'x' ), array( 'order' => 'asc; DROP' ), array( 'orderby' => 'id' ), array( 'origin' => '<script>' ), array( 'search' => array( 'a' ) ) ) as $params ) {
			$response = $this->call( 'GET', '/rules', $params );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $params ) );
		}
	}

	public function test_a_hostile_source_is_stored_only_in_its_normalized_form(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/a"><script>x</script>', 'target' => '/b' ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( \Performant\Redirects\Normalizer::path( '/a"><script>x</script>' ), $response->get_data()['source'] );
		$data = $this->call( 'GET', '/rules' )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( $response->get_data()['source'], $data['rules'][0]['source'] );
	}

	public function test_a_javascript_target_is_refused_and_nothing_is_stored(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/a', 'target' => 'javascript:alert(1)' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_bad_target', $response->get_data()['code'] );
		$this->assertSame( 0, $this->call( 'GET', '/rules' )->get_data()['total'] );
	}

	public function test_a_wp_admin_source_is_refused_and_nothing_is_stored(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/wp-admin/x', 'target' => '/b' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_protected_source', $response->get_data()['code'] );
		$this->assertSame( 0, $this->call( 'GET', '/rules' )->get_data()['total'] );
	}

	public function test_the_front_page_as_a_source_is_refused_and_nothing_is_stored(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/', 'target' => '/b' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfredir_empty_source', $response->get_data()['code'] );
		$this->assertSame( 0, $this->call( 'GET', '/rules' )->get_data()['total'] );
	}

	public function test_match_regex_on_post_and_put(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/old/(.*)', 'target' => '/new/$1', 'match' => 'regex' ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'regex', $response->get_data()['match'] );
		$id  = $response->get_data()['id'];
		$put = $this->call( 'PUT', "/rules/$id", array( 'source' => '/older/(.*)', 'target' => '/new/$1', 'match' => 'regex' ) );
		$this->assertSame( 200, $put->get_status() );
		$this->assertSame( '/older/(.*)', $put->get_data()['source'] );
		$loop = $this->call( 'POST', '/rules', array( 'source' => '/blog/(.*)', 'target' => '/blog/$1', 'match' => 'regex' ) );
		$this->assertSame( 400, $loop->get_status() );
		$this->assertSame( 'perfredir_loop', $loop->as_error()->get_error_code() );
		$bad = $this->call( 'POST', '/rules', array( 'source' => '(a+)+', 'target' => '/x', 'match' => 'regex' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'perfredir_pattern_nested', $bad->as_error()->get_error_code() );
	}

	public function test_match_bogus_is_400(): void {
		$response = $this->call( 'POST', '/rules', array( 'source' => '/a', 'target' => '/b', 'match' => 'bogus' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
	}
}
