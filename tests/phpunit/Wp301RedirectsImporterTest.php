<?php
/**
 * Wp301RedirectsImporter: reads WP 301 Redirects's table into the F6 check (SPEC §9).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use Performant\Redirects\Wp301RedirectsImporter;
use WP_UnitTestCase;

/**
 * Covers src/Wp301RedirectsImporter.php.
 */
class Wp301RedirectsImporterTest extends WP_UnitTestCase {

	/**
	 * The plugin's table name.
	 *
	 * @var string
	 */
	private $table;

	public function set_up() {
		parent::set_up();
		// A real table: SHOW TABLES does not list the temporary ones the suite makes.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
		$this->table = $wpdb->prefix . 'redirects';
		$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" );
		parent::tear_down();
	}

	private function create( array $rows ): void {
		global $wpdb;
		$wpdb->query( "CREATE TABLE {$this->table} ( id mediumint(9) NOT NULL AUTO_INCREMENT, url_from VARCHAR(1024) NOT NULL DEFAULT '', url_to VARCHAR(1024) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL DEFAULT '301', type VARCHAR(12) NOT NULL DEFAULT 'url', count mediumint(9) NOT NULL DEFAULT 0, UNIQUE KEY id (id) )" );
		foreach ( $rows as $row ) {
			$wpdb->insert( $this->table, $row );
		}
	}

	private function fixture(): array {
		return array(
			array( 'url_from' => '/old-a', 'url_to' => '/new-a' ),
			array( 'url_from' => '/old-b', 'url_to' => '/new-b', 'status' => '302' ),
			array( 'url_from' => '/docs/*', 'url_to' => '/help/' ),
			array( 'url_from' => '/old-off', 'url_to' => '/n', 'status' => 'inactive' ),
			array( 'url_from' => '/old-post', 'url_to' => '12', 'type' => 'post' ),
			array( 'url_from' => '/old-404', 'url_to' => '', 'status' => '404' ),
			array( 'url_from' => '/wp-login.php', 'url_to' => '/n' ),
		);
	}

	public function test_rows_map_and_unsupported_rows_are_reported_with_reasons() {
		$this->create( $this->fixture() );
		$report = Wp301RedirectsImporter::check();
		$this->assertSame( array( 'exact', 'exact', 'wildcard' ), array_column( $report['valid'], 'match' ) );
		$this->assertSame( array( 301, 302, 301 ), array_column( $report['valid'], 'kind' ) );
		$reasons = array_column( $report['errors'], 'reason', 'label' );
		$this->assertStringContainsString( 'disabled', $reasons['WP 301 Redirects id 4'] );
		$this->assertStringContainsString( 'type post', $reasons['WP 301 Redirects id 5'] );
		$this->assertStringContainsString( 'code 404', $reasons['WP 301 Redirects id 6'] );
		$this->assertArrayHasKey( 'WP 301 Redirects id 7', $reasons, 'A protected source is reported by the check.' );
		$this->assertCount( 4, $report['errors'] );
	}

	public function test_check_saves_nothing_and_leaves_the_table_unchanged() {
		global $wpdb;
		$this->create( $this->fixture() );
		$sum = $wpdb->get_row( "CHECKSUM TABLE {$this->table}", ARRAY_A );
		Wp301RedirectsImporter::check();
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( $sum, $wpdb->get_row( "CHECKSUM TABLE {$this->table}", ARRAY_A ) );
	}

	public function test_no_table_means_not_available() {
		$this->assertFalse( Wp301RedirectsImporter::available() );
		$this->assertWPError( Wp301RedirectsImporter::check() );
	}

	public function test_an_empty_table_has_nothing_to_import() {
		$this->create( array() );
		$this->assertTrue( Wp301RedirectsImporter::available() );
		$this->assertSame( array(), Wp301RedirectsImporter::check()['valid'] );
	}
}
