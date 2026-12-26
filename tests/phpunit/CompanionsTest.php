<?php
/**
 * Companions: detection of other redirect plugins and the pre-fill address.
 *
 * @package Performant\Redirects
 */

// Test code: raw superglobals are the point.
// phpcs:disable WordPress.Security, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Companions;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RulesScreen;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/Companions.php.
 */
class CompanionsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-redirects' );
	}

	public function tear_down() {
		Companions::$known_override = null;
		$_GET                       = array();
		parent::tear_down();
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

	public function test_a_detected_symbol_is_named_and_the_line_shows() {
		Companions::$known_override = array( 'Stub Redirects' => array( 'class', 'WP_UnitTestCase' ) );
		$this->assertSame( array( 'Stub Redirects' ), Companions::others() );
		$this->assertStringContainsString( 'Another plugin also redirects on this site (Stub Redirects)', $this->page() );
	}

	public function test_a_defined_constant_is_named_and_the_line_shows() {
		if ( ! defined( 'PERFREDIR_TEST_COMPANION_VERSION' ) ) {
			define( 'PERFREDIR_TEST_COMPANION_VERSION', '1.0' );
		}
		Companions::$known_override = array( 'Stub Constant Redirects' => array( 'constant', 'PERFREDIR_TEST_COMPANION_VERSION' ) );
		$this->assertSame( array( 'Stub Constant Redirects' ), Companions::others() );
		$this->assertStringContainsString( 'Another plugin also redirects on this site (Stub Constant Redirects)', $this->page() );
	}

	public function test_no_symbol_no_line() {
		Companions::$known_override = array( 'Stub Redirects' => array( 'constant', 'PERFREDIR_NO_SUCH_CONSTANT' ) );
		$this->assertSame( array(), Companions::others() );
		$this->assertStringNotContainsString( 'also redirects', $this->page() );
	}

	public function test_prefill_fills_the_form_escaped() {
		$_GET['add_source'] = '/old"><script>alert(1)</script>';
		$_GET['add_target'] = '/new';
		$html               = $this->page();
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( 'value="/new"', $html );
		$this->assertStringContainsString( 'value="/old', $html );
	}

	public function test_prefill_is_cut_at_the_limits() {
		$_GET['add_source'] = str_repeat( 'a', 1500 );
		$_GET['add_target'] = str_repeat( 'b', 2500 );
		$fill               = Companions::prefill();
		$this->assertSame( 1000, strlen( $fill['source'] ) );
		$this->assertSame( 2000, strlen( $fill['target'] ) );
	}

	public function test_opening_the_prefill_address_writes_no_rule() {
		$_GET['add_source'] = '/old';
		$_GET['add_target'] = '/new';
		$this->page();
		$this->assertSame( array(), RuleStore::all() );
	}

	public function test_an_editor_gets_403() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['add_source'] = '/old';
		$this->expectException( 'WPDieException' );
		$this->page();
	}
}
