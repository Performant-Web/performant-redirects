<?php
/**
 * Cli: the wp performant-redirects command (SPEC §12 F8, F7).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

use Performant\Redirects\Cli;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_CLI;
use WP_UnitTestCase;

require_once __DIR__ . '/WpCliStub.php';

/**
 * Covers src/Cli.php.
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		global $wpdb;
		foreach ( Lifecycle::table_names() as $table ) {
			$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB
		}
		WP_CLI::reset();
		delete_transient( 'perfredir_prune_lock' );
	}

	/**
	 * Run a command; return the exit code it ended with (0 for a normal end).
	 */
	private function run_cli( string $method, array $args = array(), array $assoc = array() ): int {
		try {
			( new Cli() )->$method( $args, $assoc );
		} catch ( CliExit $e ) {
			return $e->getCode();
		}
		return 0;
	}

	private function last_message( string $type ): string {
		foreach ( array_reverse( WP_CLI::$messages ) as $m ) {
			if ( $type === $m[0] ) {
				return $m[1];
			}
		}
		return '';
	}

	public function test_add_stores_the_rule() {
		$this->assertSame( 0, $this->run_cli( 'add', array( '/a', '/b' ), array( 'kind' => '301' ) ) );
		$rules = RuleStore::all();
		$this->assertCount( 1, $rules );
		$this->assertSame( '/a', $rules[0]['source'] );
		$this->assertSame( 301, $rules[0]['kind'] );
	}

	public function test_add_refuses_protected_and_loops_with_exit_1() {
		$this->assertSame( 1, $this->run_cli( 'add', array( '/wp-admin', '/x' ) ) );
		$this->assertNotSame( '', $this->last_message( 'error' ) );
		$this->assertSame( 1, $this->run_cli( 'add', array( '/loop', '/loop' ) ) );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_import_dry_run_reports_bad_rows_and_saves_nothing() {
		$csv  = "source,target,kind,match\n/a1,/t1,301,exact\n/a2,/t2,301,exact\n/loop,/loop,301,exact\n/wp-admin/x,/t,301,exact\n/bad,,301,exact\n";
		$file = wp_tempnam( 'csv' );
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$code = $this->run_cli( 'import', array( $file ), array( 'dry-run' => true ) );
		wp_delete_file( $file );

		$this->assertSame( 1, $code );
		$this->assertSame( array( 4, 5, 6 ), array_column( WP_CLI::$tables[0][1], 'line' ) );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_import_of_a_large_file_has_no_2_mb_limit() {
		$csv = "source,target,kind,match\n";
		for ( $i = 1; $i <= 9000; $i++ ) {
			$csv .= '/old-' . str_repeat( 'x', 240 ) . "-$i,/new-$i,301,exact\n";
		}
		$this->assertGreaterThan( 2 * 1024 * 1024, strlen( $csv ) );
		$file = wp_tempnam( 'csv' );
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$code = $this->run_cli( 'import', array( $file ) );
		wp_delete_file( $file );

		$this->assertSame( 0, $code );
		$this->assertSame( 9000, RuleStore::count() );
	}

	public function test_delete_reports_a_missing_id_with_exit_1() {
		$id = RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		$this->assertSame( 1, $this->run_cli( 'delete', array( (string) $id, '99999' ) ) );
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( 1, $this->run_cli( 'delete', array(), array( 'all' => true ) ), 'Without --yes it asks first.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_delete_all_works_with_the_kill_switch() {
		define( 'PERFORMANT_REDIRECTS_DISABLE', true );
		Lifecycle::install_site();
		RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		$this->assertSame( 0, $this->run_cli( 'delete', array(), array( 'all' => true, 'yes' => true ) ) );
		$this->assertSame( 0, RuleStore::count() );
	}

	private function add_log_rows( int $count ): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$now             = gmdate( 'Y-m-d H:i:s' );
		$values          = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %d, %s, %s)', sha1( "/p$i" ), "/p$i", $i, $now, $now );
		}
		$wpdb->query( "INSERT INTO {$table} (address_key, address, hits, first_seen, last_seen) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
	}

	public function test_log_gives_the_top_rows_by_hits() {
		$this->add_log_rows( 50 );
		$this->assertSame( 0, $this->run_cli( 'log', array(), array( 'limit' => '20', 'format' => 'json' ) ) );
		list( $format, $rows ) = WP_CLI::$tables[0];
		$this->assertSame( 'json', $format );
		$this->assertCount( 20, $rows );
		$this->assertSame( 50, (int) $rows[0]['hits'] );
		$this->assertSame( 31, (int) $rows[19]['hits'] );
	}

	public function test_log_clear_deletes_1200_rows_in_three_batches() {
		$this->add_log_rows( 1200 );
		$this->assertSame( 0, $this->run_cli( 'log', array( 'clear' ), array( 'yes' => true ) ) );
		$this->assertSame( 3, WP_CLI::$bars[0]->ticks );
		$this->assertSame( 0, \Performant\Redirects\LogPruner::remaining() );
	}
}
