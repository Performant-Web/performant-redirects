<?php
/**
 * ToolsTab and SettingsTab: export, the no-JS check, settings, and who may use them.
 *
 * @package Performant\Redirects
 */

// Test code: raw superglobals and direct queries are the point.
// phpcs:disable WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\SettingsTab;
use Performant\Redirects\ToolsTab;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers src/ToolsTab.php and src/SettingsTab.php.
 */
class ToolsAndSettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$_FILES   = array();
		delete_option( 'perfredir_settings' );
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}

	public function test_export_sends_the_csv_with_an_escaped_formula_cell(): void {
		RuleStore::add(
			array(
				'source' => '/old',
				'target' => '/new',
				'kind'   => 301,
			)
		);
		global $wpdb;
		$wpdb->update( Lifecycle::table_names()[0], array( 'target' => '=cmd' ), array( 'source' => '/old' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A stored value a rule form would refuse.
		$_POST['perfredir_nonce']    = wp_create_nonce( RulesScreen::NONCE );
		$_REQUEST['perfredir_nonce'] = $_POST['perfredir_nonce'];
		ToolsTab::$terminator        = '__return_null';
		ob_start();
		try {
			ToolsTab::handle_export();
			$out = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			ToolsTab::$terminator = null;
		}
		$this->assertStringStartsWith( '"source","target","kind","match"', $out );
		$this->assertStringContainsString( "'=cmd", $out );
		$this->assertStringNotContainsString( ',=cmd', $out );
	}

	public function test_check_reports_numbered_bad_lines_and_saves_nothing(): void {
		$file = wp_tempnam( 'perfredir' );
		file_put_contents( $file, "source,target,kind,match\n/a,/b,301,exact\n,/x,301,exact\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$report = ToolsTab::check_file( $file, false );
		wp_delete_file( $file );
		$this->assertSame( 1, $report['valid'] );
		$this->assertSame( 3, $report['errors'][0]['line'] );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table_names()[0] ) );
	}

	public function test_settings_save_stores_the_form_without_autoload(): void {
		SettingsTab::save(
			array(
				'retention'          => '90',
				'ignored'            => ".PDF\n/private\n/tmp/*\n",
				'keep_data'          => '1',
				'redirect_on_change' => '1',
			)
		);
		$saved = get_option( 'perfredir_settings' );
		$this->assertTrue( $saved['redirect_on_change'] );
		$this->assertSame( 90, $saved['retention'] );
		$this->assertSame( array( 'pdf' ), $saved['ignored_extensions'] );
		$this->assertSame( array( '/private', '/tmp/*' ), $saved['ignored_paths'] );
		$this->assertTrue( $saved['keep_data'] );
		$this->assertSame( 'off', $this->autoload() );
	}

	public function test_the_watcher_setting_is_off_unless_ticked_and_shown_on_the_tab(): void {
		SettingsTab::save( array( 'retention' => '30' ) );
		$this->assertFalse( get_option( 'perfredir_settings' )['redirect_on_change'] );
		ob_start();
		SettingsTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="redirect_on_change"', $html );
		$this->assertStringContainsString( 'When a published post or page changes its address, add a redirect from the old address', $html );
	}

	public function test_the_count_hits_checkbox_saves_true_and_false_and_is_shown(): void {
		SettingsTab::save( array( 'count_hits' => '1' ) );
		$this->assertTrue( get_option( 'perfredir_settings' )['count_hits'] );
		ob_start();
		SettingsTab::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="count_hits" value="1"\s+checked/', $html );
		$this->assertStringContainsString( 'Count how often each rule is used', $html );

		SettingsTab::save( array( 'retention' => '30' ) );
		$this->assertFalse( get_option( 'perfredir_settings' )['count_hits'] );
		$this->assertSame( 'off', $this->autoload() );
	}

	public function test_a_user_without_manage_options_cannot_turn_counting_on(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST = array( 'count_hits' => '1' );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function () {
					throw new \RuntimeException( 'die' );
				};
			},
			99
		);
		try {
			SettingsTab::handle();
			$this->fail( 'No die.' );
		} catch ( \RuntimeException $e ) {
			$saved = get_option( 'perfredir_settings', array() );
			$this->assertTrue( empty( $saved['count_hits'] ) );
		} finally {
			$_POST = array();
		}
	}

	public function test_a_retention_outside_the_set_is_stored_as_30(): void {
		SettingsTab::save( array( 'retention' => '45' ) );
		$this->assertSame( 30, get_option( 'perfredir_settings' )['retention'] );
	}

	public function test_an_empty_list_ignores_nothing(): void {
		SettingsTab::save( array( 'ignored' => '' ) );
		$saved = get_option( 'perfredir_settings' );
		$this->assertSame( array(), $saved['ignored_extensions'] );
		$this->assertSame( array(), $saved['ignored_paths'] );
	}

	/**
	 * Each handler refuses an editor with a 403, from its own capability check.
	 *
	 * @dataProvider handlers
	 * @param callable $handler A handler.
	 */
	public function test_an_editor_gets_403( $handler ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$status = null;
		add_filter(
			'wp_die_handler',
			static function () use ( &$status ) {
				return static function ( $message, $title, $args ) use ( &$status ) {
					$status = $args['response'] ?? null;
					throw new \RuntimeException( (string) $message );
				};
			},
			99
		);
		try {
			$handler();
			$this->fail( 'No die.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, $status );
			$this->assertStringContainsString( 'administrator', $e->getMessage() );
		}
	}

	public function test_a_no_js_check_shows_the_bad_line_and_saves_nothing(): void {
		$file = wp_tempnam( 'perfredir' );
		file_put_contents( $file, "source,target,kind,match\n/a,/b,301,exact\n,/x,301,exact\n/c,/d,301,exact\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$_FILES['file']              = array( 'tmp_name' => $file );
		$_POST['perfredir_nonce']    = wp_create_nonce( RulesScreen::NONCE );
		$_REQUEST['perfredir_nonce'] = $_POST['perfredir_nonce'];
		// RulesScreen::finish() redirects and exits; the redirect filter ends the test before the exit.
		add_filter(
			'wp_redirect',
			static function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		try {
			ToolsTab::handle_check();
			$this->fail( 'Expected the redirect after the check.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			wp_delete_file( $file );
		}
		$report = get_transient( 'perfredir_check_' . get_current_user_id() );
		$this->assertSame( 2, $report['valid'] );
		$this->assertSame( 3, $report['errors'][0]['line'] );
		$this->assertSame( 0, RuleStore::count() );

		ob_start();
		ToolsTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '2 rows can be imported.', $html );
		$this->assertStringContainsString( '<td>3</td><td>' . esc_html( $report['errors'][0]['reason'] ) . '</td>', $html );
		$this->assertSame( 0, RuleStore::count() );
	}

	/**
	 * The handlers.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function handlers(): array {
		return array(
			'export'   => array( array( ToolsTab::class, 'handle_export' ) ),
			'check'    => array( array( ToolsTab::class, 'handle_check' ) ),
			'settings' => array( array( SettingsTab::class, 'handle' ) ),
		);
	}

	private function autoload(): string {
		global $wpdb;
		return (string) $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'perfredir_settings'" );
	}

	public function test_the_check_report_prints_markup_in_a_reason_as_text(): void {
		// No reason echoes the CSV line today, so the report is built with markup in it to test the print site.
		$report = array(
			'valid'  => 0,
			'errors' => array(
				array(
					'line'   => 2,
					'reason' => '<script>x</script> <b>y</b>',
				),
			),
		);
		set_transient( 'perfredir_check_' . get_current_user_id(), $report, 300 );
		ob_start();
		ToolsTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '&lt;script&gt;x', $html );
		$this->assertStringContainsString( '&lt;b&gt;y&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertStringNotContainsString( '<b>y</b>', $html );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_settings_handler_with_a_bad_nonce_is_refused_and_changes_nothing(): void {
		update_option( 'perfredir_settings', array( 'retention' => 7 ), false );
		$_POST    = array( 'perfredir_nonce' => 'bad', 'retention' => '90', 'count_hits' => '1' );
		$_REQUEST = $_POST;
		try {
			SettingsTab::handle();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'link you followed has expired', $e->getMessage() );
		}
		$this->assertSame( array( 'retention' => 7 ), get_option( 'perfredir_settings' ) );
	}

	public function test_settings_handler_refuses_an_editor_and_changes_nothing(): void {
		update_option( 'perfredir_settings', array( 'retention' => 7 ), false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST    = array( 'perfredir_nonce' => wp_create_nonce( RulesScreen::NONCE ), 'retention' => '90' );
		$_REQUEST = $_POST;
		try {
			SettingsTab::handle();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'administrator', $e->getMessage() );
		}
		$this->assertSame( array( 'retention' => 7 ), get_option( 'perfredir_settings' ) );
	}

	public function test_settings_save_keeps_markup_as_text_and_resets_an_out_of_range_number(): void {
		SettingsTab::save( array( 'retention' => '99999', 'ignored' => "/<script>x</script>\n.<b>y</b>" ) );
		$saved = get_option( 'perfredir_settings' );
		$this->assertSame( 30, $saved['retention'] );
		// The handler keeps list text as typed; the screen escapes it (next test).
		$this->assertSame( array( '/<script>x</script>', '/.<b>y</b>' ), $saved['ignored_paths'] );
		$this->assertSame( array(), $saved['ignored_extensions'] );
	}

	public function test_the_settings_screen_prints_stored_values_escaped(): void {
		update_option( 'perfredir_settings', array( 'ignored_paths' => array( '/a"><script>x</script>' ), 'ignored_extensions' => array( '.<b>y</b>' ) ), false );
		ob_start();
		SettingsTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $html );
		$this->assertStringContainsString( '&lt;b&gt;y&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertStringNotContainsString( '<b>y</b>', $html );
	}

	public function test_export_with_a_bad_nonce_is_refused_and_sends_no_file(): void {
		RuleStore::add( array( 'source' => '/old', 'target' => '/new', 'kind' => 301 ) );
		$_POST                = array( 'perfredir_nonce' => 'bad' );
		$_REQUEST             = $_POST;
		ToolsTab::$terminator = '__return_null';
		ob_start();
		try {
			ToolsTab::handle_export();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'link you followed has expired', $e->getMessage() );
		} finally {
			$out                  = (string) ob_get_clean();
			ToolsTab::$terminator = null;
		}
		$this->assertSame( '', $out );
	}

	public function test_export_refuses_an_editor_and_sends_no_file(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST                = array( 'perfredir_nonce' => wp_create_nonce( RulesScreen::NONCE ) );
		$_REQUEST             = $_POST;
		ToolsTab::$terminator = '__return_null';
		ob_start();
		try {
			ToolsTab::handle_export();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'administrator', $e->getMessage() );
		} finally {
			$out                  = (string) ob_get_clean();
			ToolsTab::$terminator = null;
		}
		$this->assertSame( '', $out );
	}

	public function test_export_with_format_json_sends_application_json(): void {
		RuleStore::add(
			array(
				'source' => '/old',
				'target' => '/new',
				'kind'   => 301,
			)
		);
		$_POST                = array(
			'perfredir_nonce' => wp_create_nonce( RulesScreen::NONCE ),
			'format'          => 'json',
		);
		$_REQUEST             = $_POST;
		ToolsTab::$terminator = '__return_null';
		ob_start();
		try {
			ToolsTab::handle_export();
			$out = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			ToolsTab::$terminator = null;
		}
		$this->assertSame( 1, json_decode( $out, true )['version'] );
		$this->assertStringContainsString( '"/old"', $out );
	}

	public function test_the_redirection_box_shows_only_with_its_table_and_the_old_action_works(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$table = $wpdb->prefix . 'redirection_items';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		ob_start();
		ToolsTab::render();
		$this->assertStringNotContainsString( 'Import from Redirection', (string) ob_get_clean() );

		$wpdb->query( "CREATE TABLE {$table} ( id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, regex tinyint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL DEFAULT 'url', action_code int unsigned NOT NULL DEFAULT 301, action_data mediumtext, match_type varchar(20) NOT NULL DEFAULT 'url', PRIMARY KEY (id) )" );
		try {
			$wpdb->insert( $table, array( 'url' => '/old', 'action_data' => '/new' ) );
			ob_start();
			ToolsTab::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'Import from Redirection', $html );
			$this->assertStringContainsString( 'value="perfredir_check_source"', $html );

			$_POST['perfredir_nonce']    = wp_create_nonce( RulesScreen::NONCE );
			$_REQUEST['perfredir_nonce'] = $_POST['perfredir_nonce'];
			add_filter(
				'wp_redirect',
				static function () {
					throw new \RuntimeException( 'redirected' );
				}
			);
			try {
				ToolsTab::handle_check_redirection();
				$this->fail( 'Expected the redirect after the check.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'redirected', $e->getMessage() );
			}
			$report = get_transient( 'perfredir_check_' . get_current_user_id() );
			$this->assertSame( 1, $report['valid'] );
			$this->assertSame( 0, RuleStore::count() );
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}
}
