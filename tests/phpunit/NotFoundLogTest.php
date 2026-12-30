<?php
/**
 * NotFoundLog: one upsert per 404 address, ignore list, cap, referrer host (SPEC §12 P7, F4, F5).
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
 * Covers src/NotFoundLog.php.
 */
class NotFoundLogTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' ); // Plain permalinks would make every path the home page.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		$this->truncate();
		update_option( 'home', 'http://example.test' );
		RequestHandler::$terminator = '__return_null';
		add_filter( 'wp_redirect', '__return_false' );
		unset( $_SERVER['HTTP_REFERER'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		NotFoundLog::$cap_override  = null;
		unset( $_SERVER['HTTP_REFERER'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	private function truncate(): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Request a URL the way WordPress does, running both front-end callbacks in order.
	 *
	 * @param string $url The full URL.
	 */
	private function visit( string $url ): void {
		$this->go_to( $url );
		RequestHandler::handle();
		NotFoundLog::handle();
	}

	private function rows(): array {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function test_logs_path_without_query_and_counts_up() {
		$this->visit( 'http://example.test/missing?x=secret' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/missing', $rows[0]['address'] );
		$this->assertSame( '1', $rows[0]['hits'] );
		$this->assertNotEmpty( $rows[0]['first_seen'] );

		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$wpdb->query( "UPDATE {$table} SET last_seen = '2000-01-01 00:00:00'" ); // phpcs:ignore WordPress.DB
		$this->visit( 'http://example.test/missing' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '2', $rows[0]['hits'] );
		$this->assertGreaterThan( '2000-01-01 00:00:00', $rows[0]['last_seen'] );
	}

	public function test_referrer_host_only_and_kept_when_missing() {
		$_SERVER['HTTP_REFERER'] = 'https://example.org/some/page?id=7';
		$this->visit( 'http://example.test/missing' );
		$this->assertSame( 'example.org', $this->rows()[0]['referrer_host'] );

		unset( $_SERVER['HTTP_REFERER'] );
		$this->visit( 'http://example.test/missing' );
		$this->assertSame( 'example.org', $this->rows()[0]['referrer_host'] );

		$this->truncate();
		$_SERVER['HTTP_REFERER'] = 'not a url';
		$this->visit( 'http://example.test/other' );
		$this->assertNull( $this->rows()[0]['referrer_host'] );
	}

	public function test_an_ip_address_referrer_host_is_stored_as_received() {
		$_SERVER['HTTP_REFERER'] = 'http://192.0.2.10/page';
		$this->visit( 'http://example.test/missing' );
		$this->assertSame( '192.0.2.10', $this->rows()[0]['referrer_host'] );
	}

	public function test_a_very_long_referrer_host_is_cut_at_191_characters() {
		$host                    = str_repeat( 'a', 300 ) . '.example.org';
		$_SERVER['HTTP_REFERER'] = 'https://' . $host . '/page';
		$this->visit( 'http://example.test/missing' );
		$this->assertSame( substr( $host, 0, 191 ), $this->rows()[0]['referrer_host'] );
	}

	public function test_row_holds_no_personal_data() {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$columns         = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( 'id', 'address_key', 'address', 'referrer_host', 'hits', 'first_seen', 'last_seen' ), $columns );

		$_SERVER['HTTP_USER_AGENT'] = 'SecretBot';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		$_COOKIE['secret']          = 'cookie-value';
		$this->visit( 'http://example.test/missing' );
		$this->assertStringNotContainsString( 'SecretBot', wp_json_encode( $this->rows() ) );
		$this->assertStringNotContainsString( '203.0.113.9', wp_json_encode( $this->rows() ) );
		$this->assertStringNotContainsString( 'cookie-value', wp_json_encode( $this->rows() ) );
		unset( $_COOKIE['secret'] );
	}

	public function test_long_paths_are_cut_but_never_merge() {
		$base = '/' . str_repeat( 'a', 300 );
		$this->visit( 'http://example.test' . $base . '1' );
		$this->visit( 'http://example.test' . $base . '2' );
		$rows = $this->rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( 255, strlen( $rows[0]['address'] ) );
	}

	public function test_ignored_requests_write_nothing() {
		$this->visit( 'http://example.test/missing.jpg' );
		$this->visit( 'http://example.test/robots.txt' );
		$this->visit( 'http://example.test/apple-touch-icon-precomposed' );
		add_filter(
			'perfredir_ignore_path',
			static function ( $ignored, $path ) {
				return '/skip-me' === $path ? true : $ignored;
			},
			10,
			2
		);
		$this->visit( 'http://example.test/skip-me' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->visit( 'http://example.test/posted' );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_log_can_be_switched_off() {
		add_filter( 'perfredir_log_enabled', '__return_false' );
		$this->visit( 'http://example.test/missing' );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_redirected_and_gone_addresses_are_not_logged() {
		RuleStore::add(
			array(
				'source' => '/old',
				'target' => '/new',
				'kind'   => 301,
			)
		);
		RuleStore::add(
			array(
				'source' => '/gone',
				'target' => '',
				'kind'   => 410,
			)
		);
		$this->visit( 'http://example.test/old' );
		$this->visit( 'http://example.test/gone' );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_old_post_slug_redirect_writes_no_row() {
		$id = self::factory()->post->create( array( 'post_name' => 'first-name' ) );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'second-name',
			)
		);
		$this->go_to( 'http://example.test/first-name/' );

		// WordPress's guess ends in wp_redirect() and then exit. A filter that throws stops it at the same point, so the request never reaches our callback.
		$location = null;
		add_filter(
			'wp_redirect',
			static function ( $to ) use ( &$location ) {
				$location = $to;
				throw new \RuntimeException( 'redirected' );
			},
			1
		);
		try {
			do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, run here so its callbacks run in the real order.
		} catch ( \RuntimeException $stop ) {
			$this->assertSame( 'redirected', $stop->getMessage() );
		}
		$this->assertSame( get_permalink( $id ), $location );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_log_callback_runs_after_wordpress_old_slug_guess() {
		$this->assertSame( 11, has_action( 'template_redirect', array( NotFoundLog::class, 'handle' ) ) );
		$this->assertSame( 10, has_action( 'template_redirect', 'wp_old_slug_redirect' ) );
	}

	public function test_full_log_adds_no_row_but_counts_up() {
		NotFoundLog::$cap_override = 2;
		$this->visit( 'http://example.test/a' );
		$this->visit( 'http://example.test/b' );
		$this->visit( 'http://example.test/c' );
		$this->visit( 'http://example.test/a' );
		$rows = $this->rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( '2', $rows[0]['hits'] );
	}

	public function test_missing_table_is_silent() {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$wpdb->query( "ALTER TABLE {$table} RENAME TO {$table}_gone" ); // phpcs:ignore WordPress.DB
		try {
			$this->visit( 'http://example.test/missing' );
		} finally {
			// DDL commits outside the test transaction, so the table must come back even when an assertion fails.
			$wpdb->query( "ALTER TABLE {$table}_gone RENAME TO {$table}" ); // phpcs:ignore WordPress.DB
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_first_row_schedules_the_prune_event() {
		wp_clear_scheduled_hook( 'perfredir_prune' );
		$this->visit( 'http://example.test/missing' );
		$this->assertNotFalse( wp_next_scheduled( 'perfredir_prune' ) );
	}

	public function test_two_writes_for_one_new_address_make_one_row_with_two_hits() {
		global $wpdb;
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfredir_prune' ); // Already scheduled, so the first row does not end with an options UPDATE.
		NotFoundLog::record( '/two-bots', null );
		$this->assertStringStartsWith( 'INSERT INTO', $wpdb->last_query );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $wpdb->last_query );
		NotFoundLog::record( '/two-bots', null );
		$this->assertStringStartsWith( 'INSERT INTO', $wpdb->last_query );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $wpdb->last_query );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '2', $rows[0]['hits'] );
	}
}
