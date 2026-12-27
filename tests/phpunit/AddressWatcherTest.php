<?php
/**
 * The automatic redirect when a published post's address changes (SPEC F12, §12 row "v0.2 F12").
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\AddressWatcher;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Saves posts with the watcher hooked, as on an admin, REST, WP-CLI or cron request.
 */
class AddressWatcherTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		AddressWatcher::reset();
		AddressWatcher::$is_cli = true;
		AddressWatcher::register();
		$this->watch( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_action( 'pre_post_update', array( AddressWatcher::class, 'remember' ) );
		remove_action( 'post_updated', array( AddressWatcher::class, 'compare' ) );
		AddressWatcher::$is_cli  = null;
		RuleStore::$cap_override = null;
		unset( $GLOBALS['wp_rest_server'] );
		AddressWatcher::reset();
		parent::tear_down();
	}

	private function watch( bool $on ): void {
		update_option( 'perfredir_settings', array( 'redirect_on_change' => $on ), false );
	}

	private function page( string $slug, array $extra = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'page',
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				$extra
			)
		);
	}

	private function rename( int $id, string $slug ): void {
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => $slug,
			)
		);
	}

	/**
	 * Every rule as "source → target (origin)".
	 *
	 * @return string[]
	 */
	private function rules(): array {
		$out = array();
		foreach ( RuleStore::all() as $rule ) {
			$out[] = $rule['source'] . ' → ' . $rule['target'] . ' (' . $rule['origin'] . ', ' . $rule['kind'] . ')';
		}
		sort( $out );
		return $out;
	}

	private function manual( string $source, string $target ): void {
		$this->assertIsInt(
			RuleStore::add(
				array(
					'source' => $source,
					'target' => $target,
					'kind'   => 301,
				)
			)
		);
	}

	private function skipped_reasons(): array {
		return array_column( (array) get_option( AddressWatcher::SKIPPED_OPTION, array() ), 'reason' );
	}

	public function test_a_slug_change_makes_an_automatic_301(): void {
		$added = array();
		add_action(
			'perfredir_auto_rule_added',
			static function ( $rule ) use ( &$added ) {
				$added[] = $rule;
			}
		);
		$id = $this->page( 'about' );
		$this->rename( $id, 'about-us' );
		$this->assertSame( array( '/about → /about-us (auto, 301)' ), $this->rules() );
		$this->assertCount( 1, $added );
		$this->assertSame( 'auto', $added[0]['origin'] );
	}

	public function test_a_parent_change_makes_a_rule_from_the_old_path(): void {
		$parent = $this->page( 'company' );
		$id     = $this->page( 'team' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_parent' => $parent,
			)
		);
		$this->assertSame( array( '/team → /company/team (auto, 301)' ), $this->rules() );
	}

	public function test_a_category_change_under_a_category_permalink_makes_a_rule(): void {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$news  = self::factory()->category->create( array( 'slug' => 'news' ) );
		$sport = self::factory()->category->create( array( 'slug' => 'sport' ) );
		$id    = self::factory()->post->create(
			array(
				'post_name'     => 'match',
				'post_category' => array( $news ),
			)
		);
		wp_update_post(
			array(
				'ID'            => $id,
				'post_category' => array( $sport ),
			)
		);
		$this->assertSame( array( '/news/match → /sport/match (auto, 301)' ), $this->rules() );
	}

	public function test_unpublished_protected_trashed_unchanged_or_switched_off_make_none(): void {
		foreach ( array( 'draft', 'pending', 'private' ) as $status ) {
			$id = $this->page( 'p-' . $status, array( 'post_status' => $status ) );
			$this->rename( $id, 'q-' . $status );
		}
		$id = $this->page( 'secret', array( 'post_password' => 'pw' ) );
		$this->rename( $id, 'secret-2' );
		$id = $this->page( 'gone' );
		wp_trash_post( $id );
		$id = $this->page( 'same' );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'New title',
			)
		);
		$this->watch( false );
		$id = $this->page( 'off' );
		$this->rename( $id, 'off-2' );

		$this->assertSame( array(), $this->rules() );
		$this->assertSame( array(), $this->skipped_reasons() );
	}

	public function test_the_filter_can_turn_one_post_off(): void {
		add_filter( 'perfredir_watch_post', '__return_false' );
		$this->rename( $this->page( 'about' ), 'about-us' );
		$this->assertSame( array(), $this->rules() );
	}

	public function test_a_protected_old_address_stores_a_reason_and_the_post_saves(): void {
		add_filter(
			'perfredir_is_protected_path',
			static function ( $is_protected, $path ) {
				return $is_protected || '/about' === $path;
			},
			10,
			2
		);
		$id = $this->page( 'about' );
		$this->rename( $id, 'about-us' );
		$this->assertSame( 'about-us', get_post( $id )->post_name );
		$this->assertSame( array(), $this->rules() );
		$this->assertSame( array( 'protected' ), $this->skipped_reasons() );
	}

	public function test_the_front_page_stores_a_reason(): void {
		$id = $this->page( 'home' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		$this->rename( $id, 'home-2' );
		$this->assertSame( array(), $this->rules() );
		$this->assertSame( array( 'front_page' ), $this->skipped_reasons() );
	}

	public function test_a_loop_stores_a_reason_and_keeps_the_owners_rule(): void {
		$this->manual( '/about-us', '/about' );
		$this->rename( $this->page( 'about' ), 'about-us' );
		$this->assertSame( array( '/about-us → /about (manual, 301)' ), $this->rules() );
		$this->assertSame( array( 'loop' ), $this->skipped_reasons() );
		$entry = get_option( AddressWatcher::SKIPPED_OPTION )[0];
		$this->assertSame( array( '/about', '/about-us' ), array( $entry['old'], $entry['new'] ) );
		$this->assertIsInt( $entry['time'] );
	}

	public function test_the_cap_stores_a_reason(): void {
		$this->manual( '/x', '/y' );
		RuleStore::$cap_override = 1;
		$this->rename( $this->page( 'about' ), 'about-us' );
		$this->assertSame( array( '/x → /y (manual, 301)' ), $this->rules() );
		$this->assertSame( array( 'cap' ), $this->skipped_reasons() );
	}

	public function test_an_existing_rule_at_the_old_address_is_kept_without_an_entry(): void {
		$this->manual( '/about', '/elsewhere' );
		$this->rename( $this->page( 'about' ), 'about-us' );
		$this->assertSame( array( '/about → /elsewhere (manual, 301)' ), $this->rules() );
		$this->assertSame( array(), $this->skipped_reasons() );
	}

	public function test_the_skipped_list_keeps_the_newest_twenty(): void {
		add_filter( 'perfredir_is_protected_path', '__return_true' );
		for ( $i = 0; $i < 22; $i++ ) {
			$this->rename( $this->page( 'p' . $i ), 'q' . $i );
		}
		$list = get_option( AddressWatcher::SKIPPED_OPTION );
		$this->assertCount( 20, $list );
		$this->assertSame( '/p21', $list[0]['old'] );
		$this->assertSame( 'off', $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'perfredir_skipped_changes'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_trashing_keeps_the_automatic_rules(): void {
		$id = $this->page( 'about' );
		$this->rename( $id, 'about-us' );
		AddressWatcher::reset();
		wp_trash_post( $id );
		$this->assertSame( array( '/about → /about-us (auto, 301)' ), $this->rules() );
	}

	public function test_changing_back_replaces_the_automatic_rule(): void {
		$id = $this->page( 'about' );
		$this->rename( $id, 'about-us' );
		AddressWatcher::reset(); // A later request.
		$this->rename( $id, 'about' );
		$this->assertSame( array( '/about-us → /about (auto, 301)' ), $this->rules() );
		$this->assertSame( array(), $this->skipped_reasons() );
	}

	public function test_changing_back_never_deletes_an_owner_typed_rule(): void {
		$this->manual( '/about', '/about-us' );
		$this->rename( $this->page( 'about-us' ), 'about' );
		$this->assertSame( array( '/about → /about-us (manual, 301)' ), $this->rules() );
		$this->assertSame( array( 'loop' ), $this->skipped_reasons() );
	}

	/**
	 * WordPress re-parents children with a direct update and fires no post_updated for them (core's
	 * wp_delete_post), so the watcher makes no rule; the automatic rule made by the move stays.
	 */
	public function test_a_moved_page_keeps_its_rule_when_its_parent_is_deleted(): void {
		$parent = $this->page( 'parent' );
		$child  = $this->page( 'child' );
		wp_update_post(
			array(
				'ID'          => $child,
				'post_parent' => $parent,
			)
		);
		$this->assertSame( array( '/child → /parent/child (auto, 301)' ), $this->rules() );
		$this->assertTrue( (bool) wp_delete_post( $parent, true ) );
		$this->assertSame( array( '/child → /parent/child (auto, 301)' ), $this->rules() );
		$this->assertSame( array(), $this->skipped_reasons() );
	}

	public function test_two_changes_in_one_request_redirect_the_first_address_to_the_last(): void {
		$id = $this->page( 'about' );
		$this->rename( $id, 'about-us' );
		$this->rename( $id, 'company' );
		$this->assertSame( array( '/about → /company (auto, 301)' ), $this->rules() );
	}

	public function test_a_rest_save_makes_the_rule(): void {
		$id = $this->page( 'about' );
		do_action( 'rest_api_init', rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, as the REST server fires it.
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$request->set_param( 'slug', 'about-us' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( array( '/about → /about-us (auto, 301)' ), $this->rules() );
	}

	public function test_an_editors_save_in_admin_makes_the_rule(): void {
		set_current_screen( 'edit-page' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->rename( $this->page( 'about' ), 'about-us' );
		$this->assertSame( array( '/about → /about-us (auto, 301)' ), $this->rules() );
		set_current_screen( 'front' );
	}

	public function test_it_registers_only_where_posts_are_saved(): void {
		$uri                    = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to be put back as it was.
		AddressWatcher::$is_cli = false;

		$_SERVER['REQUEST_URI'] = '/about/';
		$this->assertFalse( AddressWatcher::is_saving_context(), 'a front-end page' );
		$_SERVER['REQUEST_URI'] = '/?p=12';
		$this->assertFalse( AddressWatcher::is_saving_context(), 'a plain permalink' );
		$_SERVER['REQUEST_URI'] = '/wp-json-ish/';
		$this->assertFalse( AddressWatcher::is_saving_context(), 'a path that only starts like the prefix' );
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/pages/1';
		$this->assertTrue( AddressWatcher::is_saving_context(), 'REST' );
		$_SERVER['REQUEST_URI'] = '/about/';
		$_GET['rest_route']     = '/wp/v2/pages/1';
		$this->assertTrue( AddressWatcher::is_saving_context(), 'REST with plain permalinks' );
		unset( $_GET['rest_route'] );
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertTrue( AddressWatcher::is_saving_context(), 'cron' );
		remove_filter( 'wp_doing_cron', '__return_true' );
		AddressWatcher::$is_cli = true;
		$this->assertTrue( AddressWatcher::is_saving_context(), 'WP-CLI' );

		$_SERVER['REQUEST_URI'] = $uri;
	}
}
