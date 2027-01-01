<?php
/**
 * Simple301Importer: reads Simple 301 Redirects's option into the F6 check (SPEC §9).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use Performant\Redirects\Simple301Importer;
use WP_UnitTestCase;

/**
 * Covers src/Simple301Importer.php.
 */
class Simple301ImporterTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real tables, as the other importer tests use.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
		delete_option( '301_redirects' );
		delete_option( '301_redirects_wildcard' );
	}

	private function fixture(): array {
		return array(
			'/old-a'        => '/new-a',
			'old-b/'        => 'https://example.org/new-b',
			'/docs/*'       => '/help/',
			'/mid/*/x'      => '/n',
			'/wp-login.php' => '/n',
		);
	}

	public function test_rules_map_and_unsupported_rows_are_reported_with_reasons() {
		update_option( '301_redirects', $this->fixture() );
		update_option( '301_redirects_wildcard', 'true' );
		$report = Simple301Importer::check();
		$this->assertSame( array( 'exact', 'exact', 'wildcard' ), array_column( $report['valid'], 'match' ) );
		$this->assertSame( array( 301, 301, 301 ), array_column( $report['valid'], 'kind' ) );
		$reasons = array_column( $report['errors'], 'reason', 'label' );
		$this->assertStringContainsString( 'wildcard', $reasons['Simple 301 Redirects id 4'] );
		$this->assertArrayHasKey( 'Simple 301 Redirects id 5', $reasons, 'A protected source is reported by the check.' );
		$this->assertCount( 2, $report['errors'] );
	}

	public function test_a_star_is_skipped_while_the_wildcard_switch_is_off() {
		update_option( '301_redirects', array( '/docs/*' => '/help/' ) );
		$report = Simple301Importer::check();
		$this->assertSame( array(), $report['valid'] );
		$this->assertStringContainsString( 'wildcard', $report['errors'][0]['reason'] );
	}

	public function test_check_saves_nothing_and_leaves_the_options_unchanged() {
		update_option( '301_redirects', $this->fixture() );
		update_option( '301_redirects_wildcard', 'true' );
		Simple301Importer::check();
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( $this->fixture(), get_option( '301_redirects' ) );
		$this->assertSame( 'true', get_option( '301_redirects_wildcard' ) );
	}

	public function test_no_option_means_not_available() {
		$this->assertFalse( Simple301Importer::available() );
		$this->assertWPError( Simple301Importer::check() );
	}

	public function test_an_empty_option_has_nothing_to_import() {
		update_option( '301_redirects', array() );
		$this->assertTrue( Simple301Importer::available() );
		$this->assertSame( array(), Simple301Importer::check()['valid'] );
	}
}
