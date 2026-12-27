<?php
/**
 * Multisite: rules, log and settings are per site; a subdirectory site is matched by its own path;
 * network activation and deactivation (SPEC §11, §12; STANDARDS §5.5).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\AddressWatcher;
use Performant\Redirects\HitCounter;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\NotFoundLog;
use Performant\Redirects\RequestHandler;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\RuleStore;
use Performant\Redirects\Schema;
use WP_UnitTestCase;

/**
 * Covers the per-site behaviour of src/Lifecycle.php, src/RequestHandler.php and src/NotFoundLog.php on a network.
 * Every test is skipped on a single site; bin/check --gate runs this file in the multisite PHPUnit run.
 */
class MultisiteTest extends WP_UnitTestCase {

	/**
	 * Redirects seen on the current site: status and location.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $sent = array();

	/**
	 * Every blog this test uses, the main site first. Their tables are dropped after each test.
	 *
	 * @var int[]
	 */
	private array $blogs = array();

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --gate runs the multisite suite.' );
		}
		$this->set_permalink_structure( '/%postname%/' ); // Plain permalinks would make every path the home page.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->blogs                = array( get_current_blog_id() );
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
		$this->prepare( get_current_blog_id() );
	}

	public function tear_down() {
		RequestHandler::$terminator = null;
		$_SERVER['REQUEST_METHOD']  = 'GET';
		remove_action( 'pre_post_update', array( AddressWatcher::class, 'remember' ) );
		remove_action( 'post_updated', array( AddressWatcher::class, 'compare' ) );
		AddressWatcher::$is_cli = null;
		AddressWatcher::reset();
		if ( is_multisite() ) {
			foreach ( $this->blogs as $blog_id ) {
				$this->on(
					$blog_id,
					function () {
						$this->drop_site_tables();
					}
				);
			}
		}
		parent::tear_down();
	}

	/**
	 * A new site on the network, with its own tables not yet created.
	 *
	 * @return int The blog ID.
	 */
	private function make_site(): int {
		$blog_id       = (int) self::factory()->blog->create();
		$this->blogs[] = $blog_id;
		return $blog_id;
	}

	/**
	 * Creates this site's tables and sets its home address (under the test host, with an optional folder).
	 *
	 * @param int    $blog_id The blog ID.
	 * @param string $folder  The install folder, such as "/site2", or "" for the root.
	 */
	private function prepare( int $blog_id, string $folder = '' ): void {
		$this->on(
			$blog_id,
			function () use ( $folder ) {
				Lifecycle::install_site();
				update_option( 'home', 'http://example.test' . $folder );
			}
		);
	}

	/**
	 * Runs a callback on another blog and returns its result.
	 *
	 * @param int      $blog_id The blog ID.
	 * @param callable $run     What to run there.
	 * @return mixed
	 */
	private function on( int $blog_id, callable $run ) {
		switch_to_blog( $blog_id );
		try {
			return $run();
		} finally {
			restore_current_blog();
		}
	}

	private function drop_site_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function rule( string $source, string $target, int $kind = 301 ): void {
		$this->assertNotWPError( RuleStore::add( compact( 'source', 'target', 'kind' ) ) );
	}

	/**
	 * Runs the redirect handler for a request on the current site.
	 *
	 * @param string $uri The request, path and query, under the test host.
	 */
	private function visit( string $uri ): void {
		$this->sent = array();
		$this->go_to( 'http://example.test' . $uri );
		RequestHandler::handle();
	}

	private function log_rows( int $blog_id ): int {
		return (int) $this->on(
			$blog_id,
			function () {
				global $wpdb;
				list( , $log ) = Lifecycle::table_names();
				return $wpdb->get_var( "SELECT COUNT(*) FROM `{$log}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}
		);
	}

	public function test_a_rule_on_one_site_does_not_apply_on_another() {
		$second = $this->make_site();
		$this->prepare( $second );
		$main = get_current_blog_id();

		$this->on(
			$second,
			function () {
				$this->rule( '/old', '/new' );
			}
		);
		$this->on(
			$second,
			function () {
				$this->visit( '/old' );
				$this->assertSame( array( array( 301, 'http://example.test/new' ) ), $this->sent, 'The rule applies on its own site.' );
			}
		);
		$this->visit( '/old' );
		$this->assertSame( array(), $this->sent, 'The same address on the main site is not redirected.' );

		$this->rule( '/only-here', '/main-page' );
		$this->on(
			$second,
			function () {
				$this->visit( '/only-here' );
				$this->assertSame( array(), $this->sent, 'A rule on the main site does not apply on the second site.' );
			}
		);
		$this->assertSame( $main, get_current_blog_id() );
	}

	public function test_a_404_is_logged_on_its_own_site_only() {
		$second = $this->make_site();
		$this->prepare( $second );

		$this->on(
			$second,
			function () {
				NotFoundLog::record( '/missing', null );
			}
		);

		$this->assertSame( 1, $this->log_rows( $second ) );
		$this->assertSame( 0, $this->log_rows( get_current_blog_id() ) );
	}

	public function test_log_settings_and_row_count_are_per_site() {
		$second = $this->make_site();
		$this->prepare( $second );

		$this->on(
			$second,
			function () {
				update_option( 'perfredir_settings', array( 'retention' => 7 ) );
				update_option( 'perfredir_log_rows', 5 );
			}
		);

		$this->assertSame( 30, NotFoundLog::settings()['retention'], 'The main site keeps its own retention.' );
		$this->assertSame( 0, (int) get_option( 'perfredir_log_rows', 0 ), 'The main site keeps its own row count.' );
		$this->on(
			$second,
			function () {
				$this->assertSame( 7, NotFoundLog::settings()['retention'] );
				$this->assertSame( 5, (int) get_option( 'perfredir_log_rows', 0 ) );
			}
		);
	}

	public function test_a_subdirectory_site_is_matched_by_its_own_path() {
		$shop = $this->make_site();
		$this->prepare( $shop, '/site2' );

		$this->on(
			$shop,
			function () {
				$this->rule( '/old', '/new' );
			}
		);
		$this->rule( '/site2/old', '/wrong' );

		$this->on(
			$shop,
			function () {
				$this->visit( '/site2/old' );
				$this->assertSame(
					array( array( 301, 'http://example.test/site2/new' ) ),
					$this->sent,
					'The site\'s own path is stripped, so its rule /old applies; the main site\'s /site2/old is not consulted.'
				);
			}
		);
	}

	public function test_network_activation_creates_tables_on_every_site_and_deactivation_keeps_them() {
		$second = $this->make_site();
		$third  = $this->make_site();
		$sites  = array( get_current_blog_id(), $second, $third );
		foreach ( $sites as $blog_id ) {
			$this->on(
				$blog_id,
				function () {
					$this->drop_site_tables();
				}
			);
		}

		Lifecycle::activate( true );
		foreach ( $sites as $blog_id ) {
			$this->assertSame( array(), $this->on( $blog_id, array( Lifecycle::class, 'table_errors' ) ), "Tables on blog {$blog_id}." );
		}

		foreach ( $sites as $blog_id ) {
			$this->on(
				$blog_id,
				function () {
					wp_schedule_event( time() + 60, 'daily', Lifecycle::PRUNE_HOOK );
				}
			);
		}

		Lifecycle::deactivate( true );
		foreach ( $sites as $blog_id ) {
			$this->on(
				$blog_id,
				function () {
					$this->assertFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );
					$this->assertSame( array(), Lifecycle::table_errors(), 'Deactivation keeps the tables.' );
				}
			);
		}
	}

	public function test_no_network_wide_list_is_stored() {
		$second = $this->make_site();
		$this->prepare( $second );
		$this->on(
			$second,
			function () {
				update_option( 'perfredir_settings', array( 'retention' => 7 ) );
			}
		);

		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'perfredir_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', (string) $count, 'Rules, log and settings are per site; nothing is kept in site meta (SPEC §11).' );
	}

	private function add_rule( string $source, string $target ): int {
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

	private function hits_on( int $blog_id, int $rule_id ): int {
		return (int) $this->on(
			$blog_id,
			function () use ( $rule_id ) {
				$rule = RuleStore::get( $rule_id );
				return (int) $rule['hits'];
			}
		);
	}

	/**
	 * Every rule on a site as "source → target (origin, kind)".
	 *
	 * @param int $blog_id The blog ID.
	 * @return string[]
	 */
	private function rules_on( int $blog_id ): array {
		return $this->on(
			$blog_id,
			function () {
				$out = array();
				foreach ( (array) RuleStore::all() as $rule ) {
					$out[] = $rule['source'] . ' → ' . $rule['target'] . ' (' . $rule['origin'] . ', ' . $rule['kind'] . ')';
				}
				return $out;
			}
		);
	}

	/**
	 * Sets the current site's permalinks and turns its address watcher on, as the owner would.
	 */
	private function watch_this_site(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'perfredir_settings', array( 'redirect_on_change' => true ), false );
	}

	public function test_hit_counts_belong_to_the_site_that_was_visited() {
		$second = $this->make_site();
		$this->prepare( $second );
		$main        = get_current_blog_id();
		$main_rule   = $this->add_rule( '/old', '/new' );
		$second_rule = $this->on(
			$second,
			function () {
				return $this->add_rule( '/old', '/new' );
			}
		);

		$this->on(
			$second,
			function () {
				update_option( 'perfredir_settings', array( 'count_hits' => true ), false );
				$this->visit( '/old' );
			}
		);
		$this->visit( '/old' );

		$this->assertSame( 1, $this->hits_on( $second, $second_rule ), 'The visited site counts its own use.' );
		$this->assertSame( 0, $this->hits_on( $main, $main_rule ), 'The other site, with counting off, counts nothing.' );
	}

	public function test_a_changed_address_makes_a_rule_only_on_a_site_that_watches_it() {
		$second = $this->make_site();
		$this->prepare( $second );
		$main = get_current_blog_id();
		$this->on( $second, array( $this, 'watch_this_site' ) );
		AddressWatcher::$is_cli = true;
		AddressWatcher::register();

		// The slugs WordPress actually assigned: a slug already used on the site gets a suffix.
		$slugs = $this->on(
			$second,
			function () {
				$id  = self::factory()->post->create(
					array(
						'post_type'   => 'page',
						'post_name'   => 'about',
						'post_status' => 'publish',
					)
				);
				$old = get_post( $id )->post_name;
				wp_update_post(
					array(
						'ID'        => $id,
						'post_name' => 'about-us',
					)
				);
				return array( $old, get_post( $id )->post_name );
			}
		);
		$this->on(
			$main,
			function () {
				$id = self::factory()->post->create(
					array(
						'post_type'   => 'page',
						'post_name'   => 'contact',
						'post_status' => 'publish',
					)
				);
				wp_update_post(
					array(
						'ID'        => $id,
						'post_name' => 'contact-us',
					)
				);
			}
		);

		$this->assertSame( array( sprintf( '/%s → /%s (auto, 301)', $slugs[0], $slugs[1] ) ), $this->rules_on( $second ), 'The watching site makes its own automatic rule.' );
		$this->assertSame( array(), $this->rules_on( $main ), 'The site with the watcher off makes none.' );
	}

	public function test_the_v02_settings_are_stored_and_read_per_site() {
		$second = $this->make_site();
		$this->prepare( $second );
		$this->on(
			$second,
			function () {
				update_option(
					'perfredir_settings',
					array(
						'count_hits'         => true,
						'redirect_on_change' => true,
					),
					false
				);
			}
		);

		$this->assertFalse( HitCounter::is_on(), 'The main site keeps counting off.' );
		$main = (array) get_option( 'perfredir_settings', array() );
		$this->assertEmpty( $main['count_hits'] ?? null, 'The main site has no count_hits.' );
		$this->assertEmpty( $main['redirect_on_change'] ?? null, 'The main site has no redirect_on_change.' );
		$this->on(
			$second,
			function () {
				$this->assertTrue( HitCounter::is_on(), 'The second site counts.' );
				$settings = get_option( 'perfredir_settings' );
				$this->assertTrue( $settings['count_hits'] );
				$this->assertTrue( $settings['redirect_on_change'] );
			}
		);
	}

	public function test_a_site_added_to_a_network_with_the_plugin_gets_the_v02_columns_and_version() {
		$plugin = plugin_basename( PERFREDIR_FILE );
		$before = get_site_option( 'active_sitewide_plugins', array() );
		update_site_option( 'active_sitewide_plugins', array_merge( (array) $before, array( $plugin => time() ) ) );
		try {
			$new = $this->make_site();
		} finally {
			update_site_option( 'active_sitewide_plugins', $before );
		}

		$this->on(
			$new,
			function () {
				$this->assertSame( array(), Lifecycle::table_errors(), 'Both tables exist on the new site.' );
				$this->assertTrue( Schema::rules_columns_present( Lifecycle::table_names()[0] ), 'hits, last_hit and origin exist.' );
				$this->assertSame( '3', get_option( Lifecycle::VERSION_OPTION ) );
			}
		);
	}

	/**
	 * Puts the current site's rules table back to the v0.1 shape, at version '1'.
	 */
	private function downgrade_to_v1(): void {
		global $wpdb;
		$rules = Lifecycle::table_names()[0];
		$wpdb->query( "ALTER TABLE `{$rules}` DROP COLUMN hits, DROP COLUMN last_hit, DROP COLUMN origin" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		update_option( Lifecycle::VERSION_OPTION, '1', false );
	}

	public function test_a_v01_site_is_upgraded_when_its_own_rules_screen_opens() {
		$second = $this->make_site();
		$this->prepare( $second );
		$main = get_current_blog_id();
		$this->on( $main, array( $this, 'downgrade_to_v1' ) );
		$this->on( $second, array( $this, 'downgrade_to_v1' ) );

		$this->on(
			$second,
			function () {
				Lifecycle::maybe_upgrade_on_our_screen();
				$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ), 'Not our screen: nothing runs.' );
				$this->assertFalse( Schema::rules_columns_present( Lifecycle::table_names()[0] ) );
			}
		);

		$this->on(
			$second,
			function () {
				$_GET['page'] = RulesScreen::SLUG;
				try {
					Lifecycle::maybe_upgrade_on_our_screen();
				} finally {
					unset( $_GET['page'] );
				}
				$this->assertSame( '3', get_option( Lifecycle::VERSION_OPTION ) );
				$this->assertTrue( Schema::rules_columns_present( Lifecycle::table_names()[0] ) );
			}
		);

		$this->on(
			$main,
			function () {
				$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ), 'The main site is upgraded only by its own screen.' );
				$this->assertFalse( Schema::rules_columns_present( Lifecycle::table_names()[0] ) );
			}
		);
	}
}
