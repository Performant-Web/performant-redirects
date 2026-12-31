<?php
/**
 * RulesScreen: the save and list handlers and the page.
 *
 * @package Performant\Redirects
 */

// Test code: raw superglobals and the kill-switch constant are the point.
// phpcs:disable WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Arrays.ArrayDeclarationSpacing

namespace Performant\Redirects\Tests;

use Performant\Redirects\AddressWatcher;
use Performant\Redirects\Guard;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\Normalizer;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/RulesScreen.php and src/RulesTable.php.
 */
class RulesScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-redirects' );
	}

	public function tear_down() {
		RuleStore::$cap_override = null;
		$_GET                    = array();
		$_POST                   = array();
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function add( string $source, string $target ): int {
		$id = RuleStore::add(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	private function save( string $source, string $target, int $kind = 301 ): array {
		return RulesScreen::save(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => $kind,
			)
		);
	}

	private function page(): string {
		ob_start();
		RulesScreen::render();
		return (string) ob_get_clean();
	}

	public function test_save_stores_a_301() {
		$notice = $this->save( '/old', '/new' );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 1, RuleStore::count() );
		$this->assertSame( 301, RuleStore::list( 1 )['rows'][0]['kind'] );
	}

	public function test_loop_is_refused_with_the_chain() {
		$this->add( '/b', '/a' );
		$notice = $this->save( '/a', '/b' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( '/a → /b → /a', $notice['message'] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_wp_admin_is_refused() {
		$notice = $this->save( '/wp-admin', '/new' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_live_page_warning() {
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_status' => 'publish',
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		$notice = $this->save( '/about', '/new' );
		$this->assertSame( 'warning', $notice['type'] );
		$this->assertStringContainsString( 'WordPress already has a page here', $notice['message'] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_cap_is_refused_with_the_export_link() {
		RuleStore::$cap_override = 1;
		$this->add( '/one', '/x' );
		$notice = $this->save( '/two', '/y' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'the most this plugin keeps. Delete some, or export them first.', $notice['message'] );
		$this->assertStringContainsString( '/export', $notice['link'][0] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_missing_nonce_and_editor_write_nothing() {
		add_filter(
			'wp_die_handler',
			static function () {
				return static function () {
					throw new \RuntimeException( 'died' );
				};
			}
		);
		$_POST = array(
			'source' => '/old',
			'target' => '/new',
			'kind'   => 301,
		);
		try {
			RulesScreen::handle_save();
			$this->fail( 'A missing nonce must stop the request.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['perfredir_nonce'] = wp_create_nonce( RulesScreen::NONCE );
		try {
			RulesScreen::handle_save();
			$this->fail( 'An editor must be refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_flatten_points_a_to_c() {
		$a = $this->add( '/a', '/b' );
		$this->add( '/b', '/c' );
		RulesScreen::list_action( array( 'perfredir_do' => 'flatten:' . $a ) );
		$this->assertSame( '/c', RuleStore::get( $a )['target'] );
	}

	public function test_delete_and_bulk_delete() {
		$a = $this->add( '/a', '/x' );
		$b = $this->add( '/b', '/y' );
		$c = $this->add( '/c', '/z' );
		RulesScreen::list_action( array( 'perfredir_do' => 'delete:' . $a ) );
		$this->assertNull( RuleStore::get( $a ) );
		RulesScreen::list_action(
			array(
				'action' => 'delete',
				'ids'    => array( $b, $c ),
			)
		);
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_page_shows_chain_and_kill_switch() {
		$this->add( '/a', '/b' );
		$this->add( '/b', '/c' );
		define( 'PERFORMANT_REDIRECTS_DISABLE', true );
		$html = $this->page();
		$this->assertStringContainsString( 'Chain: /a → /b → /c', $html );
		$this->assertStringContainsString( 'Point /a to /c', $html );
		$this->assertStringContainsString( 'All rules are switched off by', $html );
		$this->assertStringContainsString( 'Browsers remember a 301', $html );
	}

	public function test_empty_state() {
		$this->assertStringContainsString( 'No redirects yet. Add one, or import a CSV.', $this->page() );
	}

	public function test_page_with_10000_rules_runs_at_most_12_queries() {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$rows  = array();
		for ( $i = 1; $i <= 10000; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s, %s, 'exact', %s, 301, %s)", \Performant\Redirects\Matcher::key( 'exact', "/p{$i}" ), "/p{$i}", "/q{$i}", '2026-01-01 00:00:00' );
		}
		foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO `{$table}` (lookup_key, source, `match`, target, kind, created) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		$before = $wpdb->num_queries;
		$html   = $this->page();
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
		$this->assertStringContainsString( '/p10000', $html );
	}

	public function test_the_list_shows_exact_with_query_for_a_query_rule() {
		$this->add( '/page?m=1', '/page' );
		$this->assertStringContainsString( 'Exact, with query', $this->page() );
	}

	private function add_automatic( string $source, string $target ): int {
		$checked = RuleStore::validate(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
			)
		);
		$id      = RuleStore::insert( $checked, 'auto' );
		$this->assertIsInt( $id );
		return $id;
	}

	private function skip_entries( array $reasons ): void {
		$entries = array();
		foreach ( $reasons as $i => $reason ) {
			$entries[] = array(
				'reason' => $reason,
				'old'    => '/old-' . $i,
				'new'    => '/new-' . $i,
				'time'   => time(),
			);
		}
		update_option( AddressWatcher::SKIPPED_OPTION, $entries, false );
	}

	public function test_an_automatic_rule_is_labelled_added_automatically() {
		$this->add_automatic( '/about', '/about-us' );
		$this->add( '/typed', '/elsewhere' );
		$html = $this->page();
		$this->assertSame( 1, substr_count( $html, '<span class="perfredir-auto">Added automatically</span>' ) );
	}

	public function test_the_added_automatically_view_lists_only_automatic_rules() {
		$this->add_automatic( '/auto-source', '/auto-target' );
		$this->add( '/typed-source', '/typed-target' );
		$_GET['origin'] = 'auto';
		$html           = $this->page();
		$this->assertStringContainsString( '/auto-source', $html );
		$this->assertStringNotContainsString( '/typed-source', $html );
	}

	public function test_the_all_view_lists_both_kinds() {
		$this->add_automatic( '/auto-source', '/auto-target' );
		$this->add( '/typed-source', '/typed-target' );
		$html = $this->page();
		$this->assertStringContainsString( '/auto-source', $html );
		$this->assertStringContainsString( '/typed-source', $html );
	}

	public function test_one_skipped_change_shows_its_reason_on_the_rules_tab() {
		$this->skip_entries( array( 'loop' ) );
		$this->assertStringContainsString( '1 address change was not redirected: it would make a loop', $this->page() );
	}

	public function test_several_skipped_changes_list_the_newest_five() {
		$this->skip_entries( array( 'front_page', 'protected', 'loop', 'front_page', 'protected', 'loop', 'front_page' ) );
		$html = $this->page();
		$this->assertStringContainsString( '7 address changes were not redirected', $html );
		$this->assertStringContainsString( '/old-0 → /new-0: it is the front page', $html );
		$this->assertStringContainsString( '/old-4 → /new-4', $html );
		$this->assertStringNotContainsString( '/old-5', $html );
	}

	public function test_a_cap_skip_links_to_the_export() {
		$this->skip_entries( array( 'cap' ) );
		$html = $this->page();
		$this->assertStringContainsString( 'the 10,000-redirect limit is reached', $html );
		$this->assertStringContainsString( 'tab=tools', $html );
	}

	public function test_dismiss_removes_the_skipped_line() {
		$this->skip_entries( array( 'protected' ) );
		AddressWatcher::clear_skipped();
		$this->assertStringNotContainsString( 'not redirected', $this->page() );
		$this->assertFalse( get_option( AddressWatcher::SKIPPED_OPTION, false ) );
	}

	public function test_no_skipped_entries_shows_no_line() {
		$this->assertStringNotContainsString( 'not redirected', $this->page() );
	}

	public function test_an_editor_gets_no_access_to_the_rules_tab() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( 'WPDieException' );
		$this->page();
	}

	public function test_saving_as_a_regular_expression_stores_match_regex() {
		$notice = RulesScreen::save( array( 'source' => '/old/(.*)', 'target' => '/new/$1', 'kind' => 301, 'match' => 'regex' ) );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 'regex', RuleStore::list( 1 )['rows'][0]['match'] );
		$html = $this->page();
		$this->assertStringContainsString( '<span class="perfredir-pattern">Pattern</span>', $html );
	}

	public function test_a_refused_pattern_shows_the_reason_and_the_typed_values_escaped() {
		$notice = RulesScreen::save( array( 'source' => '/a/(b)\\1"><i>', 'target' => '/x"><b>', 'kind' => 301, 'match' => 'regex' ) );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 0, RuleStore::count() );
		set_transient( 'perfredir_notice_' . get_current_user_id(), $notice, 120 );
		$_GET['typed'] = '1';
		$html          = $this->page();
		$this->assertStringContainsString( esc_html( $notice['message'] ), $html );
		$this->assertStringContainsString( 'value="/x&quot;&gt;&lt;b&gt;"', $html );
		$this->assertStringNotContainsString( '<i>', $html );
		$this->assertMatchesRegularExpression( '/value="regex"\s+checked/', $html );
	}

	private function set_counting( bool $on ): void {
		update_option( 'perfredir_settings', array( 'count_hits' => $on ), false );
	}

	private function set_hits( int $id, int $hits, ?string $last ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table_names()[0], array( 'hits' => $hits, 'last_hit' => $last ), array( 'id' => $id ) );
	}

	public function test_counting_off_shows_not_counting_and_no_never_used_link() {
		$this->add( '/a', '/b' );
		$this->set_counting( false );
		$page = $this->page();
		$this->assertStringContainsString( 'Not counting', $page );
		$this->assertStringNotContainsString( 'Never used', $page );
	}

	public function test_counting_on_shows_counts_and_dates() {
		$used = $this->add( '/used', '/b' );
		$this->add( '/unused', '/b' );
		$this->set_hits( $used, 7, '2026-01-02 03:04:00' );
		$this->set_counting( true );
		$page = $this->page();
		$this->assertMatchesRegularExpression( '/' . preg_quote( 'data-colname="Used"', '/' ) . '[^>]*>\s*0\s*</', $page, 'The unused rule shows 0.' );
		$this->assertStringNotContainsString( 'Not counting', $page );
		$this->assertStringContainsString( 'Never', $page );
		$this->assertStringContainsString( '>7<', $page );
		$this->assertStringContainsString( 'Never used', $page );
	}

	public function test_never_used_filter_lists_only_zero_hit_rules() {
		$used   = $this->add( '/used', '/b' );
		$unused = $this->add( '/unused', '/b' );
		$this->set_hits( $used, 3, '2026-01-02 03:04:00' );
		$this->set_counting( true );
		$_GET['never_used'] = '1';
		$page               = $this->page();
		$this->assertSame( 1, substr_count( $page, 'name="ids[]"' ), 'One row is listed.' );
		$this->assertStringContainsString( 'value="' . $unused . '"', $page );
		$this->assertStringNotContainsString( 'value="' . $used . '"', $page );
	}

	public function test_reset_counts_without_javascript_resets_the_first_500_by_id() {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		for ( $i = 1; $i <= 501; $i++ ) {
			$wpdb->insert( $table, array( 'source' => "/s{$i}", 'target' => '/t', 'kind' => 301, 'match' => 'exact', 'lookup_key' => "k{$i}", 'hits' => 5, 'last_hit' => '2026-01-01 00:00:00', 'created' => '2026-01-01 00:00:00' ) ); // phpcs:ignore WordPress.DB
		}
		$ids    = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$table} ORDER BY id ASC" ) ); // phpcs:ignore WordPress.DB
		$result = RulesScreen::list_action( array( 'action' => 'reset_counts' ) );
		$this->assertSame( 'Counts reset for the first 500 redirects. Turn on JavaScript to reset them all.', $result['message'] );
		$left = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$table} WHERE hits <> 0 ORDER BY id ASC" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( $ids[500] ), $left, 'Only the 501st rule keeps its count.' );
	}

	public function test_markup_in_a_source_or_target_prints_as_text() {
		$this->add( '/old', '/new' );
		global $wpdb;
		$wpdb->update( Lifecycle::table_names()[0], array( 'source' => '/a"><script>x</script>', 'target' => '/b"><b>y</b>' ), array( 'source' => '/old' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A stored value, as if it got past the form.
		$page = $this->page();
		$this->assertStringNotContainsString( '<script>x', $page );
		$this->assertStringNotContainsString( '<b>y</b>', $page );
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $page );
		$this->assertStringContainsString( '&lt;b&gt;y&lt;/b&gt;', $page );
	}

	public function test_a_hostile_source_is_stored_only_in_its_normalized_form() {
		$notice = $this->save( '/a"><script>x</script>', '/b' );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 'Saved.', $notice['message'] );
		$rows = RuleStore::list( 1 )['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( Normalizer::path( '/a"><script>x</script>' ), $rows[0]['source'] );
	}

	public function test_a_javascript_target_is_refused_and_stores_nothing() {
		$notice = $this->save( '/a', 'javascript:alert(1)' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 'The target must be a full web address or a path starting with a slash.', $notice['message'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_a_protected_source_is_refused_and_stores_nothing() {
		$notice = $this->save( '/wp-login.php', '/b' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 'WordPress needs this address, so it cannot be redirected.', $notice['message'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_a_kind_outside_the_set_is_refused_and_stores_nothing() {
		$notice = $this->save( '/a', '/b', 200 );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( 'Choose 301, 302, 303, 307, 308 or 410.', $notice['message'] );
		$this->assertSame( 0, RuleStore::count() );
	}
}
