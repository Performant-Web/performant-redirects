<?php
/**
 * Guard: protected paths, loops, chains, flatten and the live-page warning.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Guard;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/Guard.php.
 */
class GuardTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
	}

	public function tear_down() {
		remove_all_filters( 'perfredir_is_protected_path' );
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

	private function store( string $source, string $target ): int {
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

	private function check( string $source, string $target ): array {
		return Guard::check(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => 301,
			)
		);
	}

	public function test_protected_paths() {
		foreach ( array( '/wp-admin', '/wp-admin/options.php', '/wp-admin/admin-ajax.php', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php', '/wp-json', '/wp-json/wp/v2/posts', '/' ) as $path ) {
			$this->assertTrue( Guard::is_protected( $path ), $path );
			$this->assertSame( 'protected', $this->check( $path, '/x' )['status'], $path );
		}
		$this->assertFalse( Guard::is_protected( '/wp-administrator' ) );
		$this->assertFalse( Guard::is_protected( '/about' ) );
	}

	public function test_static_front_page_and_wildcards_that_cover_protected_paths() {
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'welcome',
				'post_status' => 'publish',
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->assertTrue( Guard::is_protected( '/welcome' ) );
		$this->assertSame( 'protected', $this->check( '/*', '/x' )['status'] );
		$this->assertSame( 'protected', $this->check( '/wp-admin/*', '/x' )['status'] );
		$this->assertSame( 'ok', $this->check( '/blog/*', '/news/*' )['status'] );
	}

	public function test_filter_can_add_a_protected_path() {
		add_filter(
			'perfredir_is_protected_path',
			static function ( $is_protected, $path ) {
				return $is_protected || '/shop/cart' === $path;
			},
			10,
			2
		);
		$this->assertTrue( Guard::is_protected( '/shop/cart' ) );
		$this->assertSame( 'protected', $this->check( '/shop/cart', '/x' )['status'] );
	}

	public function test_loops() {
		$this->assertSame( 'loop', $this->check( '/a', '/a' )['status'] );
		$this->store( '/a', '/b' );
		$loop = $this->check( '/b', '/a' );
		$this->assertSame( 'loop', $loop['status'] );
		$this->assertSame( array( '/b', '/a', '/b' ), $loop['chain'] );
		$this->assertSame( 'This would loop: /b → /a → /b', $loop['message'] );
		$this->assertSame( 'loop', $this->check( '/x/*', '/x/y/*' )['status'] );
	}

	public function test_chain_and_flatten() {
		$a = $this->store( '/a', '/b' );
		$this->assertSame( 'ok', $this->check( '/z', '/y' )['status'] );
		$this->assertSame( 'chain', $this->check( '/b', '/c' )['status'] );

		$this->store( '/b', '/c' );
		$this->assertSame( array( $a => array( '/a', '/b', '/c' ) ), Guard::chains() );
		$this->assertTrue( Guard::flatten( $a ) );
		$this->assertSame( '/c', RuleStore::get( $a )['target'] );
		$this->assertSame( array(), Guard::chains() );
	}

	public function test_too_long() {
		for ( $i = 1; $i <= 11; $i++ ) {
			$this->store( '/s' . $i, '/s' . ( $i + 1 ) );
		}
		$this->assertSame( 'too_long', $this->check( '/s0', '/s1' )['status'] );
	}

	public function test_live_page_warning() {
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_status' => 'publish',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'soon',
				'post_status' => 'draft',
			)
		);
		$this->assertStringContainsString( 'WordPress already has a page here', (string) Guard::live_page_warning( '/about' ) );
		$this->assertNull( Guard::live_page_warning( '/soon' ) );
		$this->assertNull( Guard::live_page_warning( '/nothing' ) );
	}
}
