<?php
/**
 * RedirectionImporter: reads Redirection's table into the F6 check (SPEC §9).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\RedirectionImporter;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/RedirectionImporter.php.
 */
class RedirectionImporterTest extends WP_UnitTestCase {

	/**
	 * Redirection's table name.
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
		$this->table = $wpdb->prefix . 'redirection_items';
		$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" );
		parent::tear_down();
	}

	private function create( array $rows ): void {
		global $wpdb;
		$wpdb->query( "CREATE TABLE {$this->table} ( id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, regex tinyint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL DEFAULT 'url', action_code int unsigned NOT NULL DEFAULT 301, action_data mediumtext, match_type varchar(20) NOT NULL DEFAULT 'url', PRIMARY KEY (id) )" );
		foreach ( $rows as $row ) {
			$wpdb->insert( $this->table, $row );
		}
	}

	private function fixture(): array {
		return array(
			array( 'url' => '/old-a', 'action_data' => '/new-a' ),
			array( 'url' => '/old-q?m=1', 'action_data' => '/new-q', 'action_code' => 302 ),
			array( 'url' => '^/blog/([0-9]+)/?$', 'regex' => 1, 'action_data' => '/news' ),
			array( 'url' => '/old-308', 'action_data' => '/n', 'action_code' => 308 ),
			array( 'url' => '/old-off', 'action_data' => '/n', 'status' => 'disabled' ),
			array( 'url' => '/old-err', 'action_type' => 'error', 'action_code' => 404 ),
			array( 'url' => '^/(a)\\1$', 'regex' => 1, 'action_data' => '/x' ),
			array( 'url' => '/gone', 'action_code' => 410, 'action_data' => '' ),
			array( 'url' => '/old-303', 'action_data' => '/see-other', 'action_code' => 303 ),
			array( 'url' => '/old-304', 'action_data' => '/n', 'action_code' => 304 ),
		);
	}

	public function test_rows_map_and_unsupported_rows_are_reported_with_reasons() {
		$this->create( $this->fixture() );
		$report = RedirectionImporter::check();
		$this->assertSame( array( 'exact', 'query', 'regex', 'exact', 'exact', 'exact' ), array_column( $report['valid'], 'match' ) );
		$this->assertSame( array( 301, 302, 301, 308, 410, 303 ), array_column( $report['valid'], 'kind' ) );
		$reasons = array_column( $report['errors'], 'reason', 'label' );
		$this->assertStringContainsString( 'code 304', $reasons['Redirection id 10'] );
		$this->assertStringContainsString( 'disabled', $reasons['Redirection id 5'] );
		$this->assertStringContainsString( 'action error', $reasons['Redirection id 6'] );
		$this->assertArrayHasKey( 'Redirection id 7', $reasons, 'A back-reference pattern is refused.' );
		$this->assertCount( 4, $report['errors'] );
	}

	public function test_check_saves_nothing_and_leaves_redirections_table_unchanged() {
		global $wpdb;
		$this->create( $this->fixture() );
		$sum = $wpdb->get_row( "CHECKSUM TABLE {$this->table}", ARRAY_A );
		RedirectionImporter::check();
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( $sum, $wpdb->get_row( "CHECKSUM TABLE {$this->table}", ARRAY_A ) );
	}

	public function test_no_table_means_not_available() {
		$this->assertFalse( RedirectionImporter::available() );
		$this->assertWPError( RedirectionImporter::check() );
	}

	public function test_an_existing_table_is_available() {
		$this->create( array() );
		$this->assertTrue( RedirectionImporter::available() );
		$this->assertSame( array(), RedirectionImporter::check()['valid'] );
	}
}
