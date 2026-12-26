<?php
/**
 * HitCounter: one UPDATE per redirected GET, only with the setting on; kept or reset on edit (SPEC §12 F10).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\Matcher;
use Performant\Redirects\RequestHandler;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/HitCounter.php and its call from RequestHandler.
 */
class HitCounterTest extends WP_UnitTestCase {

	/**
	 * The SQL statements sent while a request was handled.
	 *
	 * @var string[]
	 */
	private array $queries = array();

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
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$this->empty_rules();
		parent::tear_down();
	}

	private function empty_rules(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table_names()[0] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function counting( bool $on ): void {
		update_option( 'perfredir_settings', array( 'count_hits' => $on ), false );
	}

	private function rule( string $source, string $target = '/new', int $kind = 301 ): int {
		$id = RuleStore::add( compact( 'source', 'target', 'kind' ) );
		$this->assertIsInt( $id );
		return $id;
	}

	private function visit( string $uri, string $method = 'GET' ): void {
		$this->go_to( 'http://example.test' . $uri );
		$_SERVER['REQUEST_METHOD'] = $method;
		$this->queries             = array();
		$record                    = function ( $sql ) {
			$this->queries[] = (string) $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		RequestHandler::handle();
		remove_filter( 'query', $record );
	}

	/**
	 * The stored count and last use.
	 *
	 * @param int $id Rule id.
	 * @return array{0: int, 1: string|null}
	 */
	private function hits( int $id ): array {
		$rule = RuleStore::get( $id );
		return array( (int) $rule['hits'], $rule['last_hit'] );
	}

	private function updates(): array {
		return array_values(
			array_filter(
				$this->queries,
				static function ( $sql ) {
					return 0 === stripos( ltrim( $sql ), 'UPDATE' );
				}
			)
		);
	}

	public function test_off_a_redirect_writes_nothing(): void {
		$this->counting( false );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->assertTrue( RequestHandler::$rule_applied );
		$this->assertSame( array( 0, null ), $this->hits( $id ) );
		$this->assertSame( array(), $this->updates() );
	}

	public function test_no_setting_saved_counts_nothing(): void {
		delete_option( 'perfredir_settings' );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->assertSame( array(), $this->updates() );
		$this->assertSame( 0, $this->hits( $id )[0] );
	}

	public function test_on_a_get_adds_one_in_one_statement_and_sets_last_hit(): void {
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->assertCount( 1, $this->updates() );
		$this->assertStringContainsString( 'hits = hits + 1', $this->updates()[0] );
		list( $hits, $last ) = $this->hits( $id );
		$this->assertSame( 1, $hits );
		$this->assertNotNull( $last );
		$this->assertLessThanOrEqual( 5, abs( strtotime( $last . ' UTC' ) - time() ) );
	}

	public function test_two_requests_give_two(): void {
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->visit( '/old' );
		$this->assertSame( 2, $this->hits( $id )[0] );
	}

	public function test_a_410_rule_counts(): void {
		$this->counting( true );
		$id = $this->rule( '/gone', '', 410 );
		$this->visit( '/gone' );
		$this->assertSame( 1, $this->hits( $id )[0] );
	}

	public function test_head_does_not_count(): void {
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old', 'HEAD' );
		$this->assertTrue( RequestHandler::$rule_applied );
		$this->assertSame( array(), $this->updates() );
		$this->assertSame( array( 0, null ), $this->hits( $id ) );
	}

	public function test_a_protected_path_counts_nothing(): void {
		$this->counting( true );
		global $wpdb;
		// A rule written straight to the table, as an import from another tool could hold one.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table_names()[0],
			array(
				'lookup_key' => Matcher::key( 'exact', '/wp-login.php' ),
				'source'     => '/wp-login.php',
				'match'      => 'exact',
				'target'     => '/new',
				'kind'       => 301,
				'created'    => current_time( 'mysql', true ),
			)
		);
		$this->visit( '/wp-login.php' );
		$this->assertSame( array(), $this->updates() );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT SUM(hits) FROM ' . Lifecycle::table_names()[0] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_failed_write_still_redirects(): void {
		$this->counting( true );
		$this->rule( '/old' );
		// The UPDATE names a column the table lacks, as a table from before the v0.2 migration would.
		add_filter(
			'query',
			static function ( $sql ) {
				return 0 === strpos( (string) $sql, 'UPDATE' ) ? str_replace( 'last_hit', 'no_such_column', (string) $sql ) : $sql;
			}
		);
		$sent = array();
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$sent ) {
				$sent[] = $location;
				return false;
			},
			1
		);
		$this->visit( '/old' );
		$this->assertSame( array( 'http://example.test/new' ), $sent );
	}

	/**
	 * The constant is set for this one test only.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_kill_switch_counts_nothing(): void {
		define( 'PERFORMANT_REDIRECTS_DISABLE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The plugin's documented kill switch.
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->assertSame( array(), $this->updates() );
		$this->assertSame( 0, $this->hits( $id )[0] );
	}

	public function test_editing_the_target_keeps_the_count(): void {
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$before = $this->hits( $id );
		$this->assertTrue(
			RuleStore::update(
				$id,
				array(
					'source' => '/old',
					'target' => '/elsewhere',
					'kind'   => 302,
				)
			)
		);
		$this->assertSame( $before, $this->hits( $id ) );
		$this->assertSame( 1, $before[0] );
	}

	public function test_editing_the_source_resets_the_count(): void {
		$this->counting( true );
		$id = $this->rule( '/old' );
		$this->visit( '/old' );
		$this->assertTrue(
			RuleStore::update(
				$id,
				array(
					'source' => '/older',
					'target' => '/new',
					'kind'   => 301,
				)
			)
		);
		$this->assertSame( array( 0, null ), $this->hits( $id ) );
	}
}
