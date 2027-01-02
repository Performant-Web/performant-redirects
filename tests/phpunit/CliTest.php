<?php
/**
 * Cli: the wp performant-redirects command (SPEC §12 F8, F7).
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment, WordPress.NamingConventions.PrefixAllGlobals

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.Arrays.ArrayDeclarationSpacing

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

	public function test_list_prints_rules_by_id_and_keeps_only_the_search_matches() {
		RuleStore::add( array( 'source' => '/blog-a', 'target' => '/b1', 'kind' => 301 ) );
		RuleStore::add( array( 'source' => '/shop', 'target' => '/b2', 'kind' => 301 ) );
		RuleStore::add( array( 'source' => '/blog-c', 'target' => '/b3', 'kind' => 301 ) );

		$this->assertSame( 0, $this->run_cli( 'list', array(), array( 'search' => 'blog', 'format' => 'json' ) ) );
		list( $format, $rows ) = WP_CLI::$tables[0];
		$this->assertSame( 'json', $format );
		$this->assertSame( array( '/blog-a', '/blog-c' ), array_column( $rows, 'source' ) );
		$this->assertLessThan( (int) $rows[1]['id'], (int) $rows[0]['id'], 'Rows come by id, oldest first.' );
	}

	public function test_list_count_format_passes_every_row_to_the_counter() {
		RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		RuleStore::add( array( 'source' => '/c', 'target' => '/d', 'kind' => 301 ) );

		$this->assertSame( 0, $this->run_cli( 'list', array(), array( 'format' => 'count' ) ) );
		$this->assertSame( 'count', WP_CLI::$tables[0][0] );
		$this->assertCount( 2, WP_CLI::$tables[0][1] );
	}

	public function test_export_writes_csv_to_stdout_and_to_a_file() {
		RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );

		$this->assertSame( 0, $this->run_cli( 'export' ) );
		$stdout = WP_CLI::$out;
		$lines  = explode( "\n", trim( $stdout ) );
		$this->assertSame( array( 'source', 'target', 'kind', 'match' ), str_getcsv( $lines[0], ',', '"', '' ) );
		$this->assertSame( array( '/a', '/b', '301', 'exact' ), str_getcsv( $lines[1], ',', '"', '' ) );

		WP_CLI::reset();
		$file = wp_tempnam( 'csv' );
		$this->assertSame( 0, $this->run_cli( 'export', array( $file ) ) );
		$written = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $file );
		$this->assertSame( $stdout, $written );
	}

	private function add_log_rows_seen( int $count, int $days, string $tag ): void {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$seen            = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$values          = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$path     = "/{$tag}-{$i}";
			$values[] = $wpdb->prepare( '(%s, %s, 1, %s, %s)', sha1( $path ), $path, $seen, $seen );
		}
		$wpdb->query( "INSERT INTO {$table} (address_key, address, hits, first_seen, last_seen) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
	}

	public function test_prune_deletes_old_rows_in_batches_and_keeps_new_ones() {
		$this->add_log_rows_seen( 600, 40, 'old' );
		$this->add_log_rows_seen( 10, 1, 'new' );

		$this->assertSame( 0, $this->run_cli( 'prune' ) );
		$this->assertSame( 10, \Performant\Redirects\LogPruner::remaining() );
		$this->assertSame( 'Deleted 600 log row(s).', $this->last_message( 'success' ) );
		$this->assertSame( 2, WP_CLI::$bars[0]->ticks, 'Two batches: 500, then 100.' );
	}

	public function test_add_410_stores_a_gone_rule_without_a_target() {
		$this->assertSame( 0, $this->run_cli( 'add', array( '/gone' ), array( 'kind' => '410' ) ) );
		$rules = RuleStore::all();
		$this->assertCount( 1, $rules );
		$this->assertSame( 410, $rules[0]['kind'] );
		$this->assertSame( '', $rules[0]['target'] );
	}

	public function test_import_refuses_a_directory_or_missing_path_without_a_php_warning() {
		$this->assertSame( 1, $this->run_cli( 'import', array( get_temp_dir() ) ) );
		$this->assertStringContainsString( 'Cannot read', $this->last_message( 'error' ) );
		$this->assertSame( 1, $this->run_cli( 'import', array( '/nonexistent/perfredir.csv' ) ) );
		$this->assertStringContainsString( 'Cannot read', $this->last_message( 'error' ) );
	}

	public function test_export_and_import_name_a_missing_table() {
		global $wpdb;
		list( $rules ) = Lifecycle::table_names();
		$file          = wp_tempnam( 'csv' );
		file_put_contents( $file, "source,target,kind,match\n/a,/b,301,exact\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$wpdb->query( "DROP TABLE {$rules}" ); // phpcs:ignore WordPress.DB
		try {
			$this->assertSame( 1, $this->run_cli( 'export' ) );
			$this->assertStringContainsString( 'Missing table', $this->last_message( 'error' ) );
			$this->assertSame( 1, $this->run_cli( 'import', array( $file ) ) );
			$this->assertStringContainsString( 'Missing table', $this->last_message( 'error' ) );
		} finally {
			Lifecycle::install_site();
			wp_delete_file( $file );
		}
	}

	public function test_add_stores_a_query_rule_and_refuses_an_empty_query() {
		$this->assertSame( 0, $this->run_cli( 'add', array( '/page?m=1', '/page' ), array( 'kind' => '301' ) ) );
		$rules = RuleStore::all();
		$this->assertSame( 'query', $rules[0]['match'] );
		$this->assertSame( '/page?m=1', $rules[0]['source'] );
		$this->assertSame( 1, $this->run_cli( 'add', array( '/page?', '/x' ) ) );
		$this->assertNotSame( '', $this->last_message( 'error' ) );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_hits_reset_zeroes_counts() {
		global $wpdb;
		$id = RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		$wpdb->update( Lifecycle::table_names()[0], array( 'hits' => 4, 'last_hit' => '2026-01-01 00:00:00' ), array( 'id' => $id ) );
		$this->assertSame( 0, $this->run_cli( 'hits', array( 'reset' ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT hits FROM ' . Lifecycle::table_names()[0] . ' WHERE id = ' . (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_hits_reset_clears_last_hit() {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$id    = RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		$wpdb->update( $table, array( 'hits' => 4, 'last_hit' => '2026-01-01 00:00:00' ), array( 'id' => $id ) );
		$this->run_cli( 'hits', array( 'reset' ) );
		$this->assertNull( $wpdb->get_var( "SELECT last_hit FROM {$table} WHERE id = " . (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_hits_with_an_unknown_argument_errors_and_changes_nothing() {
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$id    = RuleStore::add( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) );
		$wpdb->update( $table, array( 'hits' => 4, 'last_hit' => '2026-01-01 00:00:00' ), array( 'id' => $id ) );
		$this->assertSame( 1, $this->run_cli( 'hits', array( 'bogus' ) ) );
		$this->assertSame( 4, (int) $wpdb->get_var( "SELECT hits FROM {$table} WHERE id = " . (int) $id ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '2026-01-01 00:00:00', $wpdb->get_var( "SELECT last_hit FROM {$table} WHERE id = " . (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_add_regex_stores_a_pattern_rule_and_refuses_a_bad_one() {
		$this->assertSame( 0, $this->run_cli( 'add', array( '/old/(.*)', '/new/$1' ), array( 'regex' => true ) ) );
		$rules = RuleStore::all();
		$this->assertSame( 'regex', $rules[0]['match'] );
		$this->assertSame( 1, $this->run_cli( 'add', array( '(a+)+', '/x' ), array( 'regex' => true ) ) );
		$this->assertNotSame( '', $this->last_message( 'error' ) );
	}

	public function test_list_shows_a_pattern_rule_with_match_regex() {
		$this->assertSame( 0, $this->run_cli( 'add', array( '/old/(.*)', '/new/$1' ), array( 'regex' => true ) ) );
		$this->assertSame( 0, $this->run_cli( 'list', array(), array( 'format' => 'json' ) ) );
		list( , $rows ) = WP_CLI::$tables[0];
		$this->assertSame( 'regex', $rows[0]['match'] );
	}

	public function test_export_json_prints_the_document_and_import_reads_json_dry_run() {
		RuleStore::add(
			array(
				'source' => '/a',
				'target' => '/b',
				'kind'   => 301,
			)
		);
		$this->run_cli( 'export', array(), array( 'format' => 'json' ) );
		$out = WP_CLI::$out;
		$this->assertStringContainsString( '"source": "/a"', $out );

		$file = wp_tempnam( 'json' );
		file_put_contents( $file, '{"version":1,"rules":[{"source":"/n1","target":"/n2","kind":301,"match":"exact"}]}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$code = $this->run_cli( 'import', array( $file ), array( 'dry-run' => true ) );
		wp_delete_file( $file );
		$this->assertSame( 0, $code );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_import_from_redirection_dry_run_reports_and_saves_nothing() {
		global $wpdb;
		$table = $wpdb->prefix . 'redirection_items';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$this->assertSame( 1, $this->run_cli( 'import', array(), array( 'from' => 'redirection', 'dry-run' => true ) ) );
		$this->assertSame( "Redirection's table was not found.", $this->last_message( 'error' ) );
		$wpdb->query( "CREATE TABLE {$table} ( id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, regex tinyint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL DEFAULT 'url', action_code int unsigned NOT NULL DEFAULT 301, action_data mediumtext, match_type varchar(20) NOT NULL DEFAULT 'url', PRIMARY KEY (id) )" );
		try {
			$wpdb->insert( $table, array( 'url' => '/old', 'action_data' => '/new' ) );
			$this->assertSame( 0, $this->run_cli( 'import', array(), array( 'from' => 'redirection', 'dry-run' => true ) ) );
			$this->assertSame( 0, RuleStore::count() );
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}

	public function test_import_from_wp_301_redirects_dry_run_reports_and_saves_nothing() {
		global $wpdb;
		$table = $wpdb->prefix . 'redirects';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$this->assertSame( 1, $this->run_cli( 'import', array(), array( 'from' => 'wp-301-redirects', 'dry-run' => true ) ) );
		$this->assertSame( "WP 301 Redirects's redirects were not found.", $this->last_message( 'error' ) );
		$wpdb->query( "CREATE TABLE {$table} ( id mediumint(9) NOT NULL AUTO_INCREMENT, url_from VARCHAR(1024) NOT NULL DEFAULT '', url_to VARCHAR(1024) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL DEFAULT '301', type VARCHAR(12) NOT NULL DEFAULT 'url', count mediumint(9) NOT NULL DEFAULT 0, UNIQUE KEY id (id) )" );
		try {
			$wpdb->insert( $table, array( 'url_from' => '/old', 'url_to' => '/new' ) );
			$this->assertSame( 0, $this->run_cli( 'import', array(), array( 'from' => 'wp-301-redirects', 'dry-run' => true ) ) );
			$this->assertSame( 0, RuleStore::count() );
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}

	public function test_import_from_simple_301_redirects_dry_run_reports_and_saves_nothing() {
		delete_option( '301_redirects' );
		$this->assertSame( 1, $this->run_cli( 'import', array(), array( 'from' => 'simple-301-redirects', 'dry-run' => true ) ) );
		$this->assertSame( "Simple 301 Redirects's redirects were not found.", $this->last_message( 'error' ) );
		update_option( '301_redirects', array( '/old' => '/new' ) );
		$this->assertSame( 0, $this->run_cli( 'import', array(), array( 'from' => 'simple-301-redirects', 'dry-run' => true ) ) );
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( array( '/old' => '/new' ), get_option( '301_redirects' ) );
	}

	public function test_import_from_safe_redirect_manager_dry_run_reports_and_saves_nothing() {
		$this->assertSame( 1, $this->run_cli( 'import', array(), array( 'from' => 'safe-redirect-manager', 'dry-run' => true ) ) );
		$this->assertSame( "Safe Redirect Manager's redirects were not found.", $this->last_message( 'error' ) );
		$id = self::factory()->post->create( array( 'post_type' => 'redirect_rule', 'post_status' => 'publish' ) );
		update_post_meta( $id, '_redirect_rule_from', '/old' );
		update_post_meta( $id, '_redirect_rule_to', '/new' );
		update_post_meta( $id, '_redirect_rule_status_code', 301 );
		$this->assertSame( 0, $this->run_cli( 'import', array(), array( 'from' => 'safe-redirect-manager', 'dry-run' => true ) ) );
		$this->assertSame( 0, RuleStore::count() );
		$this->assertSame( '/old', get_post_meta( $id, '_redirect_rule_from', true ) );
	}

	public function test_import_from_an_unknown_source_names_the_valid_slugs() {
		$this->assertSame( 1, $this->run_cli( 'import', array(), array( 'from' => 'nope', 'dry-run' => true ) ) );
		$this->assertSame( 'Unknown source. Use one of: redirection, wp-301-redirects, simple-301-redirects, safe-redirect-manager.', $this->last_message( 'error' ) );
	}
}
