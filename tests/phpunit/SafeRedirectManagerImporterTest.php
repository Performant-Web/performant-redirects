<?php
/**
 * SafeRedirectManagerImporter: reads Safe Redirect Manager's rules into the F6 check (SPEC §9).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use Performant\Redirects\SafeRedirectManagerImporter;
use WP_UnitTestCase;

/**
 * Covers src/SafeRedirectManagerImporter.php.
 */
class SafeRedirectManagerImporterTest extends WP_UnitTestCase {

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
	}

	private function rule( string $from, string $to, $code = 301, bool $regex = false, string $status = 'publish' ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'redirect_rule', 'post_status' => $status ) );
		update_post_meta( $id, '_redirect_rule_from', $from );
		update_post_meta( $id, '_redirect_rule_to', $to );
		if ( $code ) {
			update_post_meta( $id, '_redirect_rule_status_code', $code );
		}
		if ( $regex ) {
			update_post_meta( $id, '_redirect_rule_from_regex', 1 );
		}

		return $id;
	}

	private function fixture(): array {
		return array(
			$this->rule( '/old-a', '/new-a', 302 ),
			$this->rule( '/docs/*', '/help/' ),
			$this->rule( '^/p/([0-9]+)$', '/post/$1', 301, true ),
			$this->rule( '/draft', '/n', 301, false, 'draft' ),
			$this->rule( '/no-code', '/n', 0 ),
			$this->rule( '/forbidden', '', 403 ),
			$this->rule( '/mid/*/x', '/n' ),
			$this->rule( '/wp-login.php', '/n' ),
		);
	}

	public function test_rules_map_and_unsupported_rows_are_reported_with_reasons() {
		$ids    = $this->fixture();
		$report = SafeRedirectManagerImporter::check();
		$this->assertSame( array( 'exact', 'wildcard', 'regex' ), array_column( $report['valid'], 'match' ) );
		$this->assertSame( array( 302, 301, 301 ), array_column( $report['valid'], 'kind' ) );
		$reasons = array_column( $report['errors'], 'reason', 'label' );
		$this->assertStringContainsString( 'disabled', $reasons[ 'Safe Redirect Manager id ' . $ids[3] ] );
		$this->assertStringContainsString( 'code none', $reasons[ 'Safe Redirect Manager id ' . $ids[4] ] );
		$this->assertStringContainsString( 'code 403', $reasons[ 'Safe Redirect Manager id ' . $ids[5] ] );
		$this->assertStringContainsString( 'wildcard', $reasons[ 'Safe Redirect Manager id ' . $ids[6] ] );
		$this->assertArrayHasKey( 'Safe Redirect Manager id ' . $ids[7], $reasons, 'A protected source is reported by the check.' );
		$this->assertCount( 5, $report['errors'] );
	}

	public function test_check_saves_nothing_and_leaves_the_rules_unchanged() {
		global $wpdb;
		$ids    = $this->fixture();
		$before = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'redirect_rule' ORDER BY ID", ARRAY_A );
		$meta   = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A );
		SafeRedirectManagerImporter::check();
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( $before, $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'redirect_rule' ORDER BY ID", ARRAY_A ) );
		$this->assertSame( $meta, $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A ) );
		$this->assertCount( 8, $ids );
	}

	public function test_no_rule_posts_means_not_available() {
		$this->assertFalse( SafeRedirectManagerImporter::available() );
		$this->assertWPError( SafeRedirectManagerImporter::check() );
	}
}
