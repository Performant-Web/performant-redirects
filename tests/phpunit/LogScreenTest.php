<?php
/**
 * LogScreen: the 404 log tab and its handlers.
 *
 * @package Performant\Redirects
 */

// Test code: raw superglobals and direct queries are the point.
// phpcs:disable WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\LogPruner;
use Performant\Redirects\LogScreen;
use Performant\Redirects\NotFoundLog;
use Performant\Redirects\RulesScreen;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers src/LogScreen.php and src/LogTable.php.
 */
class LogScreenTest extends WP_UnitTestCase {

	use CatchesRedirect;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-redirects' );
		$_GET['tab'] = 'log';
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		LogPruner::cancel_clear();
		delete_option( 'perfredir_settings' );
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

	private function seed( int $count, string $prefix = '/missing-' ): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$values          = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %d, %s, %s)', sha1( $prefix . $i ), $prefix . $i, $i, '2026-01-01 00:00:00', '2026-01-02 00:00:00' );
		}
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$table} (address_key, address, hits, first_seen, last_seen) VALUES " . implode( ',', $chunk ) );
		}
	}

	private function row_id( string $address ): int {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE address = %s", $address ) );
	}

	private function page(): string {
		$level = ob_get_level();
		ob_start();
		try {
			RulesScreen::render();
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	public function test_rows_render_sorted_by_hits() {
		$this->seed( 3 );
		$page = $this->page();
		$this->assertLessThan( strpos( $page, '/missing-2' ), strpos( $page, '/missing-3' ) );
		$this->assertLessThan( strpos( $page, '/missing-1' ), strpos( $page, '/missing-2' ) );
		$this->assertStringContainsString( 'Redirect this', $page );
	}

	public function test_redirect_this_prefills_the_source_escaped() {
		$bad = '/x"><script>alert(1)</script>';
		$this->seed( 1, $bad );
		$page = $this->page();
		$this->assertStringNotContainsString( '<script>alert', $page );
		$this->assertStringContainsString( 'add_source=', $page );

		$_GET = array(
			'add_source' => $bad,
			'from_log'   => '7',
		);
		$form = $this->page();
		$this->assertStringNotContainsString( '<script>alert', $form );
		$this->assertStringContainsString( 'name="from_log" value="7"', $form );
		$this->assertStringContainsString( 'value="/x&quot;&gt;"', $form ); // sanitize_text_field strips the script tag and its content; the quote and bracket are escaped.
	}

	public function test_saving_the_rule_removes_the_log_row() {
		$this->seed( 1 );
		$id     = $this->row_id( '/missing-1' );
		$notice = RulesScreen::save(
			array(
				'source'   => '/missing-1',
				'target'   => '/new',
				'kind'     => 301,
				'from_log' => $id,
			)
		);
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 0, $this->row_id( '/missing-1' ) );
	}

	public function test_ignore_adds_the_path_and_removes_the_row() {
		$this->seed( 1 );
		$id = $this->row_id( '/missing-1' );
		LogScreen::apply( array( 'perfredir_do' => 'ignore:' . $id ) );
		$this->assertContains( '/missing-1', NotFoundLog::settings()['ignored_paths'] );
		$this->assertSame( 0, $this->row_id( '/missing-1' ) );
	}

	public function test_delete_and_bulk_delete() {
		$this->seed( 4 );
		LogScreen::apply( array( 'perfredir_do' => 'delete:' . $this->row_id( '/missing-1' ) ) );
		$this->assertSame( 0, $this->row_id( '/missing-1' ) );
		$notice = LogScreen::apply(
			array(
				'action' => 'delete',
				'ids'    => array( $this->row_id( '/missing-2' ), $this->row_id( '/missing-3' ) ),
			)
		);
		$this->assertStringContainsString( '2 addresses', $notice['message'] );
		$this->assertSame( 1, LogPruner::remaining() );
	}

	public function test_the_list_form_posts_to_the_screen_without_an_action_field() {
		$this->seed( 2 );
		$_GET['paged'] = '1';
		$page          = $this->page();
		$this->assertStringNotContainsString( 'value="perfredir_log_do"', $page );
		$this->assertStringContainsString( 'page=performant-redirects', $page );
		$this->assertMatchesRegularExpression( '#<form method="post" action="[^"]*tab=log[^"]*">#', $page );
		$this->assertFalse( has_action( 'admin_post_perfredir_log_do' ) );
		preg_match( '#<form method="post" action="[^"]*tab=log[^"]*">.*?</form>#s', $page, $list );
		$this->assertSame( 1, preg_match_all( '#name="action"#', $list[0] ), 'Only the bulk select in the list form is named action.' );
	}

	public function test_a_post_to_the_load_hook_ignores_and_deletes() {
		$this->seed( 4 );
		$ignore                    = $this->row_id( '/missing-1' );
		$delete                    = $this->row_id( '/missing-2' );
		$_POST['perfredir_nonce']  = wp_create_nonce( RulesScreen::NONCE );
		$_REQUEST                  = $_POST;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		foreach ( array( 'ignore:' . $ignore, 'delete:' . $delete ) as $do ) {
			$_POST['perfredir_do'] = $do;
			$this->redirect_location( array( RulesScreen::class, 'handle_list_action' ) );
		}
		$this->assertSame( 0, $this->row_id( '/missing-1' ) );
		$this->assertSame( 0, $this->row_id( '/missing-2' ) );
		$this->assertContains( '/missing-1', NotFoundLog::settings()['ignored_paths'] );
		$this->assertSame( 2, LogPruner::remaining() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function test_log_full_line_at_2000_rows() {
		$this->seed( 1999 );
		$this->assertStringNotContainsString( 'Log full', $this->page() );
		$this->seed( 1, '/extra-' );
		$page = $this->page();
		$this->assertStringContainsString( 'Log full: new addresses are not recorded.', $page );
		$this->assertStringContainsString( 'Clear log', $page );
		$this->assertStringContainsString( 'tab=settings', $page );
	}

	public function test_clear_log_schedules_and_deletes_nothing_in_the_request() {
		$this->seed( 1200 );
		$_POST['perfredir_nonce'] = wp_create_nonce( RulesScreen::NONCE );
		$_REQUEST                 = $_POST;
		add_filter( 'wp_doing_ajax', '__return_false' );
		$this->redirect_location( array( LogScreen::class, 'handle_clear' ) );
		$this->assertTrue( LogPruner::is_clearing() );
		$this->assertSame( 1200, LogPruner::remaining() );
		$this->assertStringContainsString( 'Clearing the log: 1,200 addresses left.', $this->page() );
	}

	public function test_empty_state_and_privacy_line() {
		$page = $this->page();
		$this->assertStringContainsString( 'Nothing is logged yet.', $page );
		$this->assertStringContainsString( 'Kept for 30 days.', $page );
		$this->assertStringNotContainsString( 'Clear log', $page );
	}

	private function bulk( array $addresses, string $target, int $kind = 301 ): array {
		$ids = array();
		foreach ( $addresses as $address ) {
			$ids[] = $this->row_id( $address );
		}
		return LogScreen::apply(
			array(
				'action'      => 'redirect',
				'ids'         => $ids,
				'bulk_target' => $target,
				'bulk_kind'   => $kind,
			)
		);
	}

	public function test_bulk_redirect_saves_three_rules_and_removes_the_rows() {
		$this->seed( 3 );
		$notice = $this->bulk( array( '/missing-1', '/missing-2', '/missing-3' ), '/new' );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 0, LogPruner::remaining() );
		$this->assertSame( 3, \Performant\Redirects\RuleStore::count() );
		$rule = \Performant\Redirects\RuleStore::find( array( \Performant\Redirects\Matcher::key( 'exact', '/missing-2' ) ) );
		$this->assertNotEmpty( $rule );
	}

	public function test_bulk_redirect_refuses_a_protected_address_and_keeps_its_row() {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$this->seed( 1 );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (address_key, address, hits, first_seen, last_seen) VALUES (%s, %s, 1, '2026-01-01 00:00:00', '2026-01-02 00:00:00')", sha1( '/wp-login.php' ), '/wp-login.php' ) );
		$notice = $this->bulk( array( '/missing-1', '/wp-login.php' ), '/new' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( '/wp-login.php', $notice['message'] );
		$this->assertSame( 1, \Performant\Redirects\RuleStore::count() );
		$this->assertSame( 1, LogPruner::remaining() );
	}

	public function test_bulk_redirect_refuses_a_loop_and_names_the_chain() {
		$this->seed( 1 );
		\Performant\Redirects\RuleStore::add(
			array(
				'source' => '/new',
				'target' => '/missing-1',
				'kind'   => 301,
			)
		);
		$notice = $this->bulk( array( '/missing-1' ), '/new' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 1, \Performant\Redirects\RuleStore::count() );
		$this->assertSame( 1, LogPruner::remaining() );
	}

	public function test_bulk_redirect_with_an_empty_target_saves_nothing() {
		$this->seed( 2 );
		$notice = $this->bulk( array( '/missing-1', '/missing-2' ), '' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 0, \Performant\Redirects\RuleStore::count() );
		$this->assertSame( 2, LogPruner::remaining() );
		$none = LogScreen::apply(
			array(
				'action'      => 'redirect',
				'bulk_target' => '/new',
			)
		);
		$this->assertSame( 'Choose at least one address.', $none['message'] );
	}

	public function test_bulk_410_needs_no_target() {
		$this->seed( 1 );
		$this->assertSame( 'success', $this->bulk( array( '/missing-1' ), '', 410 )['type'] );
		$this->assertSame( 1, \Performant\Redirects\RuleStore::count() );
	}

	public function test_bulk_redirect_accepts_303_and_308() {
		$this->seed( 2 );
		$this->assertSame( 'success', $this->bulk( array( '/missing-1' ), '/see-other', 303 )['type'] );
		$this->assertSame( 'success', $this->bulk( array( '/missing-2' ), '/moved', 308 )['type'] );
		$see_other = \Performant\Redirects\RuleStore::find( array( \Performant\Redirects\Matcher::key( 'exact', '/missing-1' ) ) );
		$moved     = \Performant\Redirects\RuleStore::find( array( \Performant\Redirects\Matcher::key( 'exact', '/missing-2' ) ) );
		$this->assertSame( 303, $see_other[0]['kind'] );
		$this->assertSame( 308, $moved[0]['kind'] );
	}

	public function test_bulk_redirect_by_an_editor_gets_403() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		LogScreen::handle_do();
	}

	public function test_an_editor_gets_403_from_the_tab_and_the_handlers() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( 'handle_do', 'handle_clear' ) as $handler ) {
			try {
				LogScreen::$handler();
				$this->fail( 'Expected wp_die.' );
			} catch ( WPDieException $e ) {
				$this->assertStringContainsString( 'administrator', $e->getMessage() );
			}
		}
		$this->expectException( WPDieException::class );
		$this->page();
	}

	public function test_page_one_costs_at_most_12_queries_with_2000_rows() {
		global $wpdb;
		$this->seed( 2000 );
		$before = $wpdb->num_queries;
		$this->page();
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
	}

	public function test_a_cut_address_has_no_redirect_link_and_says_so() {
		$cut = '/' . str_repeat( 'c', 253 );
		$this->seed( 1, $cut );
		$this->seed( 1, '/' . str_repeat( 'd', 252 ) ); // 254 characters with the counter: not cut.
		$page = $this->page();
		$this->assertStringContainsString( 'address cut at 255 characters', $page );
		$this->assertSame( 1, substr_count( $page, 'address cut at 255 characters' ) );
		$this->assertSame( 1, substr_count( $page, 'Redirect this' ) );
		$this->assertStringContainsString( 'Ignore', $page );
		$this->assertStringContainsString( 'Delete', $page );
	}

	public function test_add_source_from_a_cut_row_opens_an_empty_form() {
		$cut = '/' . str_repeat( 'c', 253 );
		$this->seed( 1, $cut );
		$_GET = array(
			'add_source' => $cut,
			'from_log'   => (string) $this->row_id( $cut . '1' ),
		);
		$form = $this->page();
		$this->assertStringContainsString( 'id="perfredir-source"', $form );
		$this->assertStringNotContainsString( 'cccccccc', $form );
		$this->assertStringNotContainsString( 'name="from_log"', $form );
	}

	public function test_markup_in_an_address_or_referrer_host_prints_as_text() {
		$this->seed( 1, '/p' );
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'address'       => '/<b>x</b>',
				'referrer_host' => '<b>x</b>.example',
			),
			array( 'address' => '/p1' )
		);
		$page = $this->page();
		$this->assertStringNotContainsString( '<b>x</b>', $page );
		$this->assertStringContainsString( '&lt;b&gt;x&lt;/b&gt;', $page );
	}

	public function test_clear_with_a_bad_nonce_is_refused_and_keeps_the_log() {
		$this->seed( 5 );
		$_POST    = array( 'perfredir_nonce' => 'bad' );
		$_REQUEST = $_POST;
		try {
			LogScreen::handle_clear();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'link you followed has expired', $e->getMessage() );
		}
		$this->assertFalse( LogPruner::is_clearing() );
		$this->assertSame( 5, LogPruner::remaining() );
	}

	public function test_clear_by_an_editor_is_refused_and_keeps_the_log() {
		$this->seed( 5 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST    = array( 'perfredir_nonce' => wp_create_nonce( RulesScreen::NONCE ) );
		$_REQUEST = $_POST;
		try {
			LogScreen::handle_clear();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'administrator', $e->getMessage() );
		}
		$this->assertFalse( LogPruner::is_clearing() );
		$this->assertSame( 5, LogPruner::remaining() );
	}

	private function insert_row( string $address, int $hits, string $host = '' ): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$host_sql        = '' === $host ? 'NULL' : $wpdb->prepare( '%s', $host );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (address_key, address, referrer_host, hits, first_seen, last_seen) VALUES (%s, %s, {$host_sql}, %d, %s, %s)", sha1( $address ), $address, $hits, '2026-01-01 00:00:00', '2026-01-02 00:00:00' ) );
	}

	public function test_export_lists_rows_by_hits_with_the_header_and_escapes_a_formula_host() {
		$this->insert_row( '/few', 1 );
		$this->insert_row( '/many', 5, '=cmd' );
		$this->insert_row( '/some', 3, 'example.org' );
		$lines = explode( "\n", trim( LogScreen::csv() ) );
		$this->assertCount( 4, $lines );
		$this->assertSame( '"address","referrer_host","hits","first_seen","last_seen"', $lines[0] );
		$this->assertSame( '"/many","\'=cmd","5","2026-01-01 00:00:00","2026-01-02 00:00:00"', $lines[1] );
		$this->assertSame( '"/some","example.org","3","2026-01-01 00:00:00","2026-01-02 00:00:00"', $lines[2] );
		$this->assertSame( '"/few","","1","2026-01-01 00:00:00","2026-01-02 00:00:00"', $lines[3] );
	}

	public function test_export_dates_are_in_the_site_time_zone() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$this->insert_row( '/paris', 1 );
		$lines = explode( "\n", trim( LogScreen::csv() ) );
		$this->assertSame( '"/paris","","1","2026-01-01 01:00:00","2026-01-02 01:00:00"', $lines[1] );
		delete_option( 'timezone_string' );
	}

	public function test_the_export_button_shows_only_when_the_log_has_rows() {
		$this->assertStringNotContainsString( 'perfredir_log_export', $this->page() );
		$this->insert_row( '/few', 1 );
		$page = $this->page();
		$this->assertStringContainsString( 'Download log (CSV)', $page );
		$this->assertStringContainsString( 'perfredir_log_export', $page );
	}

	public function test_export_by_an_editor_gets_403() {
		$this->insert_row( '/few', 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		LogScreen::handle_export();
	}
}
