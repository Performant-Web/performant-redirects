<?php
/**
 * RuleStore: add, update, delete, the one lookup, refusals and the cap.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\Matcher;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/RuleStore.php. Real tables are used, and dropped after.
 */
class RuleStoreTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
	}

	public function tear_down() {
		RuleStore::$cap_override = null;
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

	private function rule( string $source, string $target = '/new', int $kind = 301 ): array {
		return array(
			'source' => $source,
			'target' => $target,
			'kind'   => $kind,
		);
	}

	private function assertCode( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_add_stores_the_normalised_source_and_find_uses_one_query() {
		global $wpdb;
		$id = RuleStore::add( $this->rule( '/Old-Page/', '/new-page' ) );
		$this->assertIsInt( $id );

		$before = $wpdb->num_queries;
		$rows   = RuleStore::find( Matcher::keys( '/old-page' ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$this->assertCount( 1, $rows );
		$this->assertSame( '/old-page', $rows[0]['source'] );
		$this->assertSame( 'exact', $rows[0]['match'] );
		$this->assertSame( 301, $rows[0]['kind'] );
		$this->assertSame( $id, $rows[0]['id'] );
	}

	public function test_a_wildcard_is_stored_with_its_slash_star_and_found_for_a_deeper_path() {
		RuleStore::add( $this->rule( '/Blog/*', '/news/*' ) );
		$rows = RuleStore::find( Matcher::keys( '/blog/2020/post' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( '/blog/*', $rows[0]['source'] );
		$this->assertSame( 'wildcard', $rows[0]['match'] );
	}

	public function test_a_wildcard_must_follow_a_slash_and_be_the_last_part() {
		$this->assertCode( 'perfredir_bad_wildcard', RuleStore::add( $this->rule( '/blog*' ) ) );
		$this->assertCode( 'perfredir_bad_wildcard', RuleStore::add( $this->rule( '/a/*/b' ) ) );
		$this->assertCode( 'perfredir_bad_wildcard', RuleStore::add( $this->rule( '/a/*/b/*' ) ) );
	}

	public function test_a_full_url_source_on_this_host_keeps_only_its_path() {
		RuleStore::add( $this->rule( home_url( '/Some/Page/#x' ) ) );
		$this->assertSame( '/some/page', RuleStore::find( Matcher::keys( '/some/page' ) )[0]['source'] );
	}

	public function test_unusable_sources_are_refused() {
		$this->assertCode( 'perfredir_empty_source', RuleStore::add( $this->rule( '' ) ) );
		$this->assertCode( 'perfredir_empty_source', RuleStore::add( $this->rule( '/' ) ) );
		$this->assertCode( 'perfredir_other_host', RuleStore::add( $this->rule( 'https://other.example/x' ) ) );
	}

	public function test_303_and_308_save_and_304_is_refused() {
		$this->assertIsInt( RuleStore::add( $this->rule( '/see-other', '/other', 303 ) ) );
		$this->assertIsInt( RuleStore::add( $this->rule( '/moved', '/elsewhere', 308 ) ) );
		$this->assertSame( 303, RuleStore::find( Matcher::keys( '/see-other' ) )[0]['kind'] );
		$this->assertSame( 308, RuleStore::find( Matcher::keys( '/moved' ) )[0]['kind'] );
		$this->assertCode( 'perfredir_bad_kind', RuleStore::add( $this->rule( '/not-modified', '/x', 304 ) ) );
	}

	public function test_kind_and_target_rules() {
		$this->assertIsInt( RuleStore::add( $this->rule( '/gone', '', 410 ) ) );
		$this->assertSame( '', RuleStore::find( Matcher::keys( '/gone' ) )[0]['target'] );
		$this->assertCode( 'perfredir_missing_target', RuleStore::add( $this->rule( '/a', '', 301 ) ) );
		$this->assertCode( 'perfredir_bad_kind', RuleStore::add( $this->rule( '/b', '/x', 304 ) ) );
		$this->assertCode( 'perfredir_bad_target', RuleStore::add( $this->rule( '/c', 'new-page' ) ) );
		$this->assertCode( 'perfredir_bad_target', RuleStore::add( $this->rule( '/d', '//evil.example/x' ) ) );
		$this->assertCode( 'perfredir_bad_target', RuleStore::add( $this->rule( '/e', '/x/*' ) ) );
		$this->assertIsInt( RuleStore::add( $this->rule( '/f', 'https://example.org/page' ) ) );
	}

	public function test_a_duplicate_source_is_refused_with_the_existing_id() {
		$id    = RuleStore::add( $this->rule( '/dup' ) );
		$again = RuleStore::add( $this->rule( '/DUP/' ) );

		$this->assertCode( 'perfredir_duplicate', $again );
		$this->assertSame( $id, $again->get_error_data()['id'] );
	}

	public function test_update_and_delete() {
		$id = RuleStore::add( $this->rule( '/one' ) );
		$this->assertTrue( RuleStore::update( $id, $this->rule( '/one', '/other', 302 ) ) );
		$this->assertSame( '/other', RuleStore::get( $id )['target'] );
		$this->assertSame( 302, RuleStore::get( $id )['kind'] );

		RuleStore::add( $this->rule( '/two' ) );
		$this->assertCode( 'perfredir_duplicate', RuleStore::update( $id, $this->rule( '/two' ) ) );
		$this->assertCode( 'perfredir_not_found', RuleStore::update( 99999, $this->rule( '/zzz' ) ) );

		$this->assertTrue( RuleStore::delete( $id ) );
		$this->assertSame( array(), RuleStore::find( Matcher::keys( '/one' ) ) );
		$this->assertCode( 'perfredir_not_found', RuleStore::delete( $id ) );
	}

	public function test_list_is_newest_first_paged_and_searchable() {
		RuleStore::add( $this->rule( '/a1', '/x' ) );
		RuleStore::add( $this->rule( '/a2', '/needle' ) );
		RuleStore::add( $this->rule( '/a3', '/x' ) );

		$page = RuleStore::list( 1, 2 );
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( array( '/a3', '/a2' ), wp_list_pluck( $page['rows'], 'source' ) );
		$this->assertSame( array( '/a1' ), wp_list_pluck( RuleStore::list( 2, 2 )['rows'], 'source' ) );
		$this->assertSame( array( '/a2' ), wp_list_pluck( RuleStore::list( 1, 50, 'needle' )['rows'], 'source' ) );
		$this->assertSame( 3, RuleStore::count() );
	}

	public function test_list_filters_by_origin_only_when_the_origin_is_valid() {
		RuleStore::add( $this->rule( '/m1' ) );
		RuleStore::insert( RuleStore::validate( $this->rule( '/a1' ) ), 'auto' );
		RuleStore::add( $this->rule( '/m2' ) );

		$this->assertSame( array( '/m2', '/a1', '/m1' ), wp_list_pluck( RuleStore::list( 1, 50, '', '' )['rows'], 'source' ) );
		$this->assertSame( array( '/m2', '/a1', '/m1' ), wp_list_pluck( RuleStore::list( 1, 50, '', 'other' )['rows'], 'source' ) );
		$this->assertSame( array( '/a1' ), wp_list_pluck( RuleStore::list( 1, 50, '', 'auto' )['rows'], 'source' ) );
		$this->assertSame( array( '/m2', '/m1' ), wp_list_pluck( RuleStore::list( 1, 50, '', 'manual' )['rows'], 'source' ) );
		$this->assertSame( 1, RuleStore::list( 1, 50, 'm2', 'manual' )['total'] );
		$this->assertSame( 0, RuleStore::list( 1, 50, 'm2', 'auto' )['total'] );
	}

	public function test_the_cap_stops_the_next_add() {
		RuleStore::$cap_override = 3;
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertIsInt( RuleStore::add( $this->rule( "/r{$i}" ) ) );
		}
		$this->assertCode( 'perfredir_rule_cap', RuleStore::add( $this->rule( '/r4' ) ) );
		$this->assertSame( 10000, RuleStore::MAX_RULES );
	}

	public function test_a_missing_table_gives_errors_and_an_empty_find_without_output() {
		global $wpdb;
		$this->drop_tables();
		$wpdb->show_errors( true );

		ob_start();
		$rows = RuleStore::find( Matcher::keys( '/old' ) );
		$out  = ob_get_clean();

		$this->assertSame( array(), $rows );
		$this->assertSame( '', $out );
		$this->assertCode( 'perfredir_no_table', RuleStore::add( $this->rule( '/old' ) ) );
		$this->assertCode( 'perfredir_no_table', RuleStore::count() );
	}

	public function test_query_source_is_stored_sorted_and_is_a_duplicate_of_itself() {
		$id  = RuleStore::add( $this->rule( '/Page/?m=1&a=2', '/page' ) );
		$row = RuleStore::get( $id );
		$this->assertSame( '/page?a=2&m=1', $row['source'] );
		$this->assertSame( 'query', $row['match'] );
		$this->assertSame( Matcher::key( 'query', '/page?a=2&m=1' ), $row['lookup_key'] );
		$this->assertCode( 'perfredir_duplicate', RuleStore::add( $this->rule( '/page?a=2&m=1', '/x' ) ) );
		$this->assertCode( 'perfredir_duplicate', RuleStore::add( $this->rule( '/page?m=1&a=2', '/x' ) ) );
		$this->assertIsInt( RuleStore::add( $this->rule( '/page', '/other' ) ) );
	}

	public function test_query_source_refusals() {
		$this->assertCode( 'perfredir_query_wildcard', RuleStore::add( $this->rule( '/blog/*?m=1' ) ) );
		$this->assertCode( 'perfredir_query_empty', RuleStore::add( $this->rule( '/page?' ) ) );
		$this->assertCode( 'perfredir_query_repeated', RuleStore::add( $this->rule( '/page?a=1&a=2' ) ) );
	}

	private function pattern( string $pattern, string $target = '/new/$1' ) {
		return RuleStore::add(
			array(
				'source' => $pattern,
				'target' => $target,
				'kind'   => 301,
				'match'  => 'regex',
			)
		);
	}

	public function test_a_pattern_rule_saves_as_typed(): void {
		$id = $this->pattern( '  /Old/(.*)  ' );
		$this->assertIsInt( $id );
		$rule = RuleStore::get( $id );
		$this->assertSame( 'regex', $rule['match'] );
		$this->assertSame( '/Old/(.*)', $rule['source'] );
		$this->assertSame( Matcher::key( 'regex', '/Old/(.*)' ), $rule['lookup_key'] );
	}

	public function test_a_refused_pattern_returns_its_code(): void {
		$result = $this->pattern( '(a+)+' );
		$this->assertWPError( $result );
		$this->assertSame( 'perfredir_pattern_nested', $result->get_error_code() );
	}

	public function test_the_same_pattern_twice_is_a_duplicate(): void {
		$this->pattern( '/old/(.*)' );
		$this->assertSame( 'perfredir_duplicate', $this->pattern( '/old/(.*)' )->get_error_code() );
	}

	public function test_the_101st_pattern_is_refused(): void {
		for ( $i = 1; $i <= 100; $i++ ) {
			$this->assertIsInt( $this->pattern( "/p{$i}/(.*)" ) );
		}
		$this->assertSame( 100, \Performant\Redirects\PatternList::count() );
		$this->assertSame( 'perfredir_pattern_cap', $this->pattern( '/p101/(.*)' )->get_error_code() );
		$exact = RuleStore::add(
			array(
				'source' => '/plain',
				'target' => '/x',
				'kind'   => 301,
			)
		);
		$this->assertIsInt( $exact );
	}

	public function test_changing_the_pattern_resets_hits(): void {
		global $wpdb;
		$id = $this->pattern( '/old/(.*)' );
		$wpdb->update( Lifecycle::table_names()[0], array( 'hits' => 5 ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$input = array(
			'source' => '/older/(.*)',
			'target' => '/new/$1',
			'kind'   => 301,
			'match'  => 'regex',
		);
		$this->assertTrue( RuleStore::update( $id, $input ) );
		$this->assertSame( 0, (int) RuleStore::get( $id )['hits'] );
	}
}
