<?php
/**
 * RequestHandler: a rule applies on a 404 only (SPEC §12 P1, F1, F2, F7).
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
 * Covers src/RequestHandler.php.
 */
class RequestHandlerTest extends WP_UnitTestCase {

	/**
	 * Redirects seen: status and location.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $sent = array();

	/**
	 * Status codes sent by status_header().
	 *
	 * @var int[]
	 */
	private array $codes = array();

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' ); // Plain permalinks would make every path the home page.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		update_option( 'home', 'http://example.test' );
		$this->sent                 = array();
		$this->codes                = array();
		RequestHandler::$terminator = '__return_null';
		add_filter(
			'wp_redirect',
			function ( $location, $status ) {
				$this->sent[] = array( (int) $status, (string) $location );
				return false;
			},
			10,
			2
		);
		add_filter(
			'status_header',
			function ( $header, $code ) {
				$this->codes[] = (int) $code;
				return $header;
			},
			1,
			2
		);
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		$_SERVER['REQUEST_METHOD']  = 'GET';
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

	private function rule( string $source, string $target, int $kind = 301 ): void {
		$this->assertNotWPError( RuleStore::add( compact( 'source', 'target', 'kind' ) ) );
	}

	private function visit( string $uri ): void {
		$this->go_to( 'http://example.test' . $uri );
		RequestHandler::handle();
	}

	public function test_a_query_rule_redirects_only_its_own_query_and_drops_extra_pairs() {
		$this->rule( '/page?m=1', '/page' );
		$this->visit( '/page?m=1' );
		$this->visit( '/page' );
		$this->visit( '/page?m=2' );
		$this->assertSame( array( array( 301, 'http://example.test/page' ) ), $this->sent );

		$this->sent = array();
		$this->visit( '/page?m=1&utm_source=x' );
		$this->assertSame( array( array( 301, 'http://example.test/page' ) ), $this->sent );
	}

	public function test_pair_order_is_ignored_and_a_repeated_name_does_not_match() {
		$this->rule( '/page?a=1&b=2', '/dest' );
		$this->visit( '/page?b=2&a=1' );
		$this->assertCount( 1, $this->sent );
		$this->sent = array();
		$this->visit( '/page?b=2&a=1&a=2' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_the_query_rule_beats_the_plain_rule_and_the_plain_rule_keeps_its_requests() {
		$this->rule( '/page', '/plain' );
		$this->rule( '/page?m=1', '/with-query' );
		$this->visit( '/page?m=1' );
		$this->assertSame( 'http://example.test/with-query', $this->sent[0][1] );
		$this->sent = array();
		$this->visit( '/page' );
		$this->assertSame( 'http://example.test/plain', $this->sent[0][1] );
		$this->sent = array();
		$this->visit( '/page?m=2' );
		$this->assertSame( 'http://example.test/plain?m=2', $this->sent[0][1] );
	}

	public function test_a_rule_with_more_pairs_wins() {
		$this->rule( '/page?a=1', '/one' );
		$this->rule( '/page?a=1&b=2', '/two' );
		$this->visit( '/page?a=1&b=2' );
		$this->assertSame( 'http://example.test/two', $this->sent[0][1] );
	}

	public function test_a_post_is_untouched() {
		$this->rule( '/page?m=1', '/page' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->visit( '/page?m=1' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_the_log_row_for_an_unmatched_query_holds_the_path_only() {
		global $wpdb;
		$this->visit( '/page?m=2' );
		\Performant\Redirects\NotFoundLog::handle();
		$log  = Lifecycle::table_names()[1];
		$rows = $wpdb->get_col( "SELECT address FROM `{$log}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( '/page' ), $rows );
	}

	public function test_each_kind_redirects_with_its_status() {
		foreach ( array( 301, 302, 303, 307, 308 ) as $kind ) {
			$this->sent = array();
			$this->rule( '/old-' . $kind, '/new-page', $kind );
			$this->visit( '/old-' . $kind );
			$this->assertSame( array( array( $kind, 'http://example.test/new-page' ) ), $this->sent );
		}
	}

	public function test_410_sends_gone_and_no_location() {
		$this->rule( '/gone', '', 410 );
		$this->visit( '/gone' );
		$this->assertSame( array(), $this->sent );
		$this->assertContains( 410, $this->codes );
	}

	/**
	 * A theme's 404 template calls status_header( 404 ) after template_redirect; the 410 must survive it.
	 */
	public function test_410_survives_a_theme_resetting_the_status_to_404() {
		$this->rule( '/gone', '', 410 );
		$this->visit( '/gone' );
		$final = $this->theme_status_header( 404 );
		$this->assertSame( 'HTTP/1.1 410 Gone', $final );
	}

	/**
	 * Without a 410 rule the filter is never added, so a plain 404 keeps its own text.
	 */
	public function test_plain_404_is_left_alone_when_no_410_rule_applies() {
		$this->visit( '/no-rule-here' );
		$final = $this->theme_status_header( 404 );
		$this->assertSame( 'HTTP/1.1 404 Not Found', $final );
	}

	/**
	 * Calls status_header() as a theme would and returns the header after every filter has run.
	 *
	 * @param int $code The status a theme sends.
	 * @return string The final header line.
	 */
	private function theme_status_header( int $code ): string {
		$final   = '';
		$capture = function ( $header ) use ( &$final ) {
			$final = (string) $header;
			return $header;
		};
		add_filter( 'status_header', $capture, 100, 2 );
		status_header( $code );
		remove_filter( 'status_header', $capture, 100 );
		return $final;
	}

	public function test_case_and_trailing_slash_match() {
		$this->rule( '/Old-Page', '/new-page' );
		$this->visit( '/old-page/' );
		$this->assertSame( 'http://example.test/new-page', $this->sent[0][1] );
	}

	public function test_wildcard_and_query_string() {
		$this->rule( '/blog/*', '/news/*' );
		$this->visit( '/blog/2020/a-post?a=1' );
		$this->assertSame( 'http://example.test/news/2020/a-post?a=1', $this->sent[0][1] );
	}

	public function test_subdirectory_install() {
		update_option( 'home', 'http://example.test/shop' );
		$this->rule( '/old', '/new' );
		$this->go_to( 'http://example.test/shop/old' );
		RequestHandler::handle();
		$this->assertSame( 'http://example.test/shop/new', $this->sent[0][1] );
	}

	public function test_post_gets_the_normal_404() {
		$this->rule( '/old-page', '/new-page' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->visit( '/old-page' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_protected_source_written_straight_into_the_table_does_nothing() {
		global $wpdb;
		$this->rule( '/placeholder', '/x' );
		$table = Lifecycle::table_names()[0];
		$row   = $wpdb->get_row( "SELECT * FROM `{$table}` LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'source'     => '/wp-login.php',
				'lookup_key' => Matcher::key( 'exact', '/wp-login.php' ),
			),
			array( 'id' => $row['id'] )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->visit( '/wp-login.php' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_rule_applies_on_the_very_next_request() {
		$this->visit( '/fresh' );
		$this->assertSame( array(), $this->sent );
		$this->rule( '/fresh', '/there' );
		$this->visit( '/fresh' );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * The kill switch stops every rule.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_kill_switch() {
		define( 'PERFORMANT_REDIRECTS_DISABLE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The plugin's own constant.
		$this->rule( '/old-page', '/new-page' );
		$this->visit( '/old-page' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_odd_characters_redirect_from_their_request_forms() {
		$cases = array(
			'/a b' => '/a%20b',
			'/a+b' => '/a+b',
			'/a&b' => '/a%26b',
			'/a.'  => '/a.',
		);
		foreach ( $cases as $source => $request ) {
			$this->sent = array();
			$this->rule( $source, '/landed' );
			$this->visit( $request );
			$this->assertSame( array( array( 301, 'http://example.test/landed' ) ), $this->sent, $source );
		}
	}

	public function test_a_plus_source_does_not_match_a_space() {
		$this->rule( '/a+b', '/landed' );
		$this->visit( '/a%20b' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_target_query_is_kept_and_the_request_query_is_not_added() {
		$this->rule( '/old', '/new?ref=x' );
		$this->visit( '/old?utm=y' );
		$this->assertSame( array( array( 301, 'http://example.test/new?ref=x' ) ), $this->sent );
	}

	public function test_a_rule_whose_source_became_a_page_answers_the_page() {
		$this->rule( '/later', '/elsewhere' );
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'later',
			)
		);
		$this->visit( '/later' );
		$this->assertFalse( is_404() );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_language_prefix_is_part_of_the_source() {
		$this->rule( '/fr/old', '/fr/new' );
		$this->visit( '/fr/old' );
		$this->assertSame( array( array( 301, 'http://example.test/fr/new' ) ), $this->sent );
		$this->sent = array();
		$this->visit( '/old' );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Runs the 404 log for the request just made, then returns every logged address.
	 *
	 * @return string[]
	 */
	private function logged_addresses(): array {
		global $wpdb;
		\Performant\Redirects\NotFoundLog::handle();
		$log = Lifecycle::table_names()[1];
		return $wpdb->get_col( "SELECT address FROM `{$log}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public function test_plus_and_percent20_both_match_a_space_in_a_query_rule() {
		$this->rule( '/page?q=a b', '/dest' );
		$this->visit( '/page?q=a+b' );
		$this->visit( '/page?q=a%20b' );
		$this->assertSame(
			array(
				array( 301, 'http://example.test/dest' ),
				array( 301, 'http://example.test/dest' ),
			),
			$this->sent
		);
		$this->sent = array();
		$this->visit( '/page?q=ab' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_query_request_never_logs_its_query_string() {
		$this->rule( '/page?q=a b', '/dest' );
		$this->visit( '/page?q=a+b' );
		$this->assertSame( array(), $this->logged_addresses(), 'a redirected request is not logged' );
		$this->visit( '/page?q=ab' );
		$this->assertSame( array( '/page' ), $this->logged_addresses(), 'an unmatched request logs its path only' );
	}

	public function test_an_empty_query_value_matches_only_the_empty_value() {
		$this->rule( '/page?a=', '/dest' );
		$this->visit( '/page?a=' );
		$this->assertSame( array( array( 301, 'http://example.test/dest' ) ), $this->sent );
		$this->sent = array();
		$this->visit( '/page?a=1' );
		$this->visit( '/page' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_an_empty_query_value_request_never_logs_its_query_string() {
		$this->rule( '/page?a=', '/dest' );
		$this->visit( '/page?a=' );
		$this->assertSame( array(), $this->logged_addresses(), 'a redirected request is not logged' );
		$this->visit( '/page?a=1' );
		$this->assertSame( array( '/page' ), $this->logged_addresses(), 'an unmatched request logs its path only' );
		$this->visit( '/page' );
		$this->assertSame( array( '/page' ), $this->logged_addresses(), 'the next unmatched request counts on the same path row' );
	}

	private function pattern( string $source, string $target ): void {
		$added = RuleStore::add(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
				'match'  => 'regex',
			)
		);
		$this->assertNotWPError( $added );
	}

	public function test_a_pattern_redirects_a_404_with_its_groups() {
		$this->pattern( '/old/(\d+)/(.*)', '/new/$1/$2' );
		$this->visit( '/old/2020/x' );
		$this->assertSame( array( array( 301, 'http://example.test/new/2020/x' ) ), $this->sent );
	}

	public function test_an_exact_rule_beats_a_pattern_for_the_same_path() {
		$this->pattern( '/old/(.*)', '/pattern' );
		$this->rule( '/old/x', '/exact' );
		$this->visit( '/old/x' );
		$this->assertSame( array( array( 301, 'http://example.test/exact' ) ), $this->sent );
	}

	public function test_a_post_is_not_touched_by_a_pattern() {
		$this->pattern( '/old/(.*)', '/new/$1' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->visit( '/old/x' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_pattern_matching_the_login_does_nothing() {
		$this->pattern( '/(.*)', '/new/$1' );
		$this->visit( '/wp-login.php' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_catastrophic_pattern_ends_in_the_404_without_a_php_warning() {
		$this->pattern( '/(a|aa)*b', '/new' );
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Records any notice the match writes.
		set_error_handler(
			static function ( $no, $text ) use ( &$warnings ) {
				$warnings[] = $text;
				return true;
			}
		);
		$this->visit( '/' . str_repeat( 'a', 5000 ) . 'bx' );
		restore_error_handler();
		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), $warnings );
	}

	/**
	 * The two examples in readme.txt's permalink FAQ, saved as a site owner would save them.
	 */
	public function test_the_readme_day_and_name_example_redirects_an_old_permalink() {
		$this->pattern( '/(\d{4})/(\d{2})/(\d{2})/([^/]+)', '/$4' );
		$this->visit( '/2020/05/17/hello-world' );
		$this->assertSame( array( array( 301, home_url( '/hello-world' ) ) ), $this->sent );
	}

	public function test_the_readme_month_and_name_example_redirects_an_old_permalink() {
		$this->pattern( '/(\d{4})/(\d{2})/([^/]+)', '/$3' );
		$this->visit( '/2020/05/hello-world' );
		$this->assertSame( array( array( 301, home_url( '/hello-world' ) ) ), $this->sent );
	}
}
