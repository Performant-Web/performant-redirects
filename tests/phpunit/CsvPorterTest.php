<?php
/**
 * CsvPorter: export, the import check and batched import.
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Arrays.ArrayDeclarationSpacing

namespace Performant\Redirects\Tests;

use Performant\Redirects\CsvPorter;
use Performant\Redirects\Lifecycle;
use Performant\Redirects\RuleStore;
use WP_UnitTestCase;

/**
 * Covers src/CsvPorter.php. Real tables are used, and dropped after.
 */
class CsvPorterTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::install_site();
	}

	public function tear_down() {
		RuleStore::$cap_override = null;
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

	private function store( string $source, string $target, int $kind = 301 ): int {
		$id = RuleStore::add(
			array(
				'source' => $source,
				'target' => $target,
				'kind'   => $kind,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_export_has_a_header_and_a_row_per_rule_and_escapes_formulas() {
		$this->store( '/a', '/b' );
		$this->store( '/blog/*', '/news/*', 302 );
		$this->store( '/gone', '', 410 );
		$lines = explode( "\n", trim( CsvPorter::export() ) );
		$this->assertCount( 4, $lines );
		$this->assertSame( '"source","target","kind","match"', $lines[0] );
		$this->assertSame( '"/a","/b","301","exact"', $lines[1] );
		$this->assertSame( '"/blog/*","/news/*","302","wildcard"', $lines[2] );
		$this->assertSame( '"/gone","","410","exact"', $lines[3] );
	}

	public function test_a_formula_cell_gets_a_leading_quote() {
		$this->store( '/a', '/b' );
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		$wpdb->update( $table, array( 'target' => '=HYPERLINK("http://x")' ), array( 'source' => '/a' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringContainsString( '"\'=HYPERLINK(""http://x"")"', CsvPorter::export() );
	}

	public function test_check_reports_bad_rows_with_lines_and_saves_nothing() {
		$this->store( '/taken', '/elsewhere' );
		$csv    = "source,target,kind,match\n" .
			"/a,/a2,301,exact\n" .
			"/b,/b2,301,exact\n" .
			"/c,/c2,302,exact\n" .
			"/loop,/loop,301,exact\n" .
			"/wp-admin/x,/y,301,exact\n" .
			"/d,/d2,307,exact\n" .
			"/taken,/new,301,exact\n" .
			"/e,/e2,301,exact\n";
		$result = CsvPorter::check( $csv );
		$this->assertCount( 5, $result['valid'] );
		$this->assertSame( array( 5, 6, 8 ), array_column( $result['errors'], 'line' ) );
		$this->assertStringContainsString( 'loop', $result['errors'][0]['reason'] );
		$this->assertStringContainsString( 'already exists', $result['errors'][2]['reason'] );
		$this->assertSame( 1, RuleStore::count() );
	}

	public function test_a_308_and_a_303_row_round_trip_through_export_and_check() {
		$this->store( '/old-308', '/new-308', 308 );
		$this->store( '/old-303', '/new-303', 303 );
		$exported = CsvPorter::export();
		$this->assertStringContainsString( '"/old-308","/new-308","308","exact"', $exported );
		$this->assertStringContainsString( '"/old-303","/new-303","303","exact"', $exported );
		$result = CsvPorter::check( $exported, true );
		$this->assertSame( array( 308, 303 ), array_column( $result['valid'], 'kind' ) );
		$this->assertSame( array(), $result['errors'] );
	}

	public function test_check_sees_earlier_rows_in_the_same_file() {
		$csv    = "source,target,kind,match\n/a,/b,301,exact\n/b,/a,301,exact\n/a,/z,301,exact\n";
		$result = CsvPorter::check( $csv );
		$this->assertCount( 1, $result['valid'] );
		$this->assertSame( array( 3, 4 ), array_column( $result['errors'], 'line' ) );
	}

	public function test_replace_updates_the_duplicates_target() {
		$this->store( '/taken', '/old' );
		$csv    = "source,target,kind,match\n/taken,/new,301,exact\n";
		$result = CsvPorter::check( $csv, true );
		$this->assertCount( 1, $result['valid'] );
		$done = CsvPorter::import( $result['valid'], true );
		$this->assertSame( 1, $done['replaced'] );
		$this->assertSame( 0, $done['added'] );
		$this->assertSame( 1, RuleStore::count() );
		$this->assertSame( '/new', RuleStore::list( 1 )['rows'][0]['target'] );
	}

	public function test_a_wrong_header_is_one_error() {
		$result = CsvPorter::check( "from,to\n/a,/b\n" );
		$this->assertSame( array(), $result['valid'] );
		$this->assertSame( 1, $result['errors'][0]['line'] );
	}

	public function test_a_big_or_non_text_file_is_refused_before_parsing() {
		$big = CsvPorter::check( str_repeat( 'a', 2 * 1024 * 1024 + 1 ) );
		$this->assertWPError( $big );
		$this->assertSame( 'perfredir_csv_too_big', $big->get_error_code() );
		$nul = CsvPorter::check( "source,target,kind,match\n/a,/b\0,301,exact\n" );
		$this->assertSame( 'perfredir_csv_not_text', $nul->get_error_code() );
		$bad = CsvPorter::check( "source,target,kind,match\n/a,\xFF,301,exact\n" );
		$this->assertSame( 'perfredir_csv_not_text', $bad->get_error_code() );
		$this->assertNotWPError( CsvPorter::check( "source,target,kind,match\n", false, false ) );
	}

	public function test_five_thousand_rows_import_in_ten_batches_and_the_cap_is_an_error() {
		$rows = array();
		for ( $i = 1; $i <= 5000; $i++ ) {
			$rows[] = array(
				'source' => "/old-$i",
				'target' => "/new-$i",
				'kind'   => 301,
			);
		}
		$added = 0;
		foreach ( array_chunk( $rows, 500 ) as $batch ) {
			$done   = CsvPorter::import( $batch, false );
			$added += $done['added'];
			$this->assertSame( array(), $done['errors'] );
		}
		$this->assertSame( 5000, $added );
		$this->assertSame( 5000, RuleStore::count() );

		RuleStore::$cap_override = 5001;
		$done                    = CsvPorter::import(
			array(
				array(
					'source' => '/x1',
					'target' => '/y',
					'kind'   => 301,
					'line'   => 7,
				),
				array(
					'source' => '/x2',
					'target' => '/y',
					'kind'   => 301,
					'line'   => 8,
				),
			),
			false
		);
		$this->assertSame( 1, $done['added'] );
		$this->assertSame( 8, $done['errors'][0]['line'] );
	}

	public function test_a_quoted_newline_still_reports_the_physical_line() {
		$csv    = "source,target,kind,match\n" .
			"/a,/a2,301,exact\n" .
			"/b,\"/b2\n/b3\",301,exact\n" .
			"/wp-admin/x,/y,301,exact\n";
		$result = CsvPorter::check( $csv );
		$this->assertSame( array( 5 ), array_column( $result['errors'], 'line' ) );
	}

	public function test_checking_five_thousand_rows_against_ten_thousand_rules_is_fast() {
		global $wpdb;
		$table  = Lifecycle::table_names()[0];
		$values = array();
		for ( $i = 1; $i <= 10000; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %d, %s)', sha1( "exact|/stored-$i" ), "/stored-$i", 'exact', "/stored-target-$i", 301, '2026-01-01 00:00:00' );
		}
		foreach ( array_chunk( $values, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO `{$table}` (lookup_key, source, `match`, target, kind, created) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		$csv = "source,target,kind,match\n";
		for ( $i = 1; $i <= 5000; $i++ ) {
			$csv .= "/old-$i,/new-$i,301,exact\n";
		}
		$start   = microtime( true );
		$result  = CsvPorter::check( $csv, false, false );
		$elapsed = microtime( true ) - $start;
		fwrite( STDERR, sprintf( "\ncheck() of 5,000 rows against 10,000 rules: %.2f s\n", $elapsed ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertCount( 5000, $result['valid'] );
		$this->assertLessThan( 20, $elapsed );
	}

	public function test_more_than_a_batch_is_refused() {
		$done = CsvPorter::import( array_fill( 0, 501, array( 'source' => '/a' ) ), false );
		$this->assertSame( 0, $done['added'] );
		$this->assertCount( 1, $done['errors'] );
	}

	public function test_export_import_export_round_trips() {
		$this->store( '/a', '/b' );
		$this->store( '/blog/*', 'https://example.org/news/*', 302 );
		$this->store( '/gone', '', 410 );
		$first = CsvPorter::export();
		$this->drop_tables();
		Lifecycle::install_site();
		$checked = CsvPorter::check( $first );
		$this->assertSame( array(), $checked['errors'] );
		$done = CsvPorter::import( $checked['valid'], false );
		$this->assertSame( 3, $done['added'] );
		$this->assertSame( $first, CsvPorter::export() );
	}

	public function test_a_query_rule_round_trips_and_a_bad_query_row_is_reported() {
		$this->store( '/a', '/b' );
		$this->store( '/blog/*', '/news/*', 302 );
		$this->store( '/page?m=1', '/page' );
		$first = CsvPorter::export();
		$this->assertStringContainsString( '"/page?m=1","/page","301","query"', $first );
		$this->drop_tables();
		Lifecycle::install_site();
		$checked = CsvPorter::check( $first );
		$this->assertSame( array(), $checked['errors'] );
		$done = CsvPorter::import( $checked['valid'], false );
		$this->assertSame( 3, $done['added'] );
		$this->assertSame( $first, CsvPorter::export() );

		$this->drop_tables();
		Lifecycle::install_site();
		$bad = CsvPorter::check( "source,target,kind,match\n/ok,/t,301,exact\n/p?a[]=1,/t,301,query\n" );
		$this->assertSame( array( 3 ), array_column( $bad['errors'], 'line' ) );
		$this->assertNotSame( '', $bad['errors'][0]['reason'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_export_has_no_counts_and_import_sets_none() {
		global $wpdb;
		$id = $this->store( '/a', '/b' );
		$wpdb->update( Lifecycle::table_names()[0], array( 'hits' => 7 ), array( 'id' => $id ) );
		$csv = CsvPorter::export();
		$this->assertSame( '"source","target","kind","match"', explode( "\n", trim( $csv ) )[0] );
		$this->assertStringNotContainsString( '7', $csv );
		RuleStore::delete( $id );
		$result = CsvPorter::import( array( array( 'source' => '/a', 'target' => '/b', 'kind' => 301 ) ), false );
		$this->assertSame( 1, $result['added'] );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT hits FROM ' . Lifecycle::table_names()[0] ) ); // phpcs:ignore WordPress.DB
	}

	public function test_pattern_rules_round_trip_with_the_other_kinds() {
		$this->store( '/a', '/b' );
		$this->store( '/blog/*', '/news/*', 302 );
		$this->store( '/page?m=1', '/page' );
		$this->assertIsInt( RuleStore::add( array( 'source' => '/old/(.*)', 'target' => '/new/$1', 'kind' => 301, 'match' => 'regex' ) ) );
		$first = CsvPorter::export();
		$this->assertStringContainsString( ',"regex"', $first );
		$this->drop_tables();
		Lifecycle::install_site();
		$checked = CsvPorter::check( $first );
		$this->assertSame( array(), $checked['errors'] );
		$done = CsvPorter::import( $checked['valid'], false );
		$this->assertSame( 4, $done['added'] );
		$this->assertSame( $first, CsvPorter::export() );
	}

	public function test_a_pattern_row_with_a_back_reference_is_reported_and_nothing_is_saved() {
		$csv     = "source,target,kind,match\n/ok,/t,301,exact\n\"(a)\\1\",/t,301,regex\n";
		$checked = CsvPorter::check( $csv );
		$this->assertSame( array( 3 ), array_column( $checked['errors'], 'line' ) );
		$this->assertNotSame( '', $checked['errors'][0]['reason'] );
		$this->assertSame( 0, RuleStore::count() );
	}

	public function test_the_101st_pattern_row_is_reported_on_its_line() {
		$csv = "source,target,kind,match\n";
		for ( $i = 1; $i <= 101; $i++ ) {
			$csv .= "/p{$i}/(.*),/t,301,regex\n";
		}
		$checked = CsvPorter::check( $csv );
		$this->assertSame( array( 102 ), array_column( $checked['errors'], 'line' ) );
		$this->assertCount( 100, $checked['valid'] );
	}

	public function test_an_unknown_match_value_is_reported_and_a_file_without_match_imports() {
		$bad = CsvPorter::check( "source,target,kind,match\n/a,/b,301,fuzzy\n" );
		$this->assertSame( 'unknown match type', $bad['errors'][0]['reason'] );
		$old = CsvPorter::check( "source,target,kind,match\n/a,/b,301\n/c,/d,301,\n" );
		$this->assertSame( array(), $old['errors'] );
		$this->assertCount( 2, $old['valid'] );
	}

	public function test_json_export_imports_identical_on_an_empty_site(): void {
		foreach ( array( array( '/a', '/x' ), array( '/dir/*', '/y' ), array( '/p?id=1', '/z' ), array( '^/post-(\\d+)$', '/n/$1' ) ) as $pair ) {
			RuleStore::add(
				array(
					'source' => $pair[0],
					'target' => $pair[1],
					'kind'   => 301,
				)
			);
		}
		$json = CsvPorter::export_json();
		$this->assertStringContainsString( '"version": 1', $json );
		$csv = CsvPorter::export();
		$this->drop_tables();
		Lifecycle::install_site();

		$report = CsvPorter::check( $json );
		$this->assertSame( array(), $report['errors'] );
		$this->assertCount( 4, $report['valid'] );
		CsvPorter::import( $report['valid'], false );
		$this->assertSame( $csv, CsvPorter::export() );
		$this->assertSame( $json, CsvPorter::export_json() );
	}

	public function test_json_that_is_invalid_or_version_2_is_refused_with_a_reason(): void {
		$bad = CsvPorter::check( '{"rules": [' );
		$this->assertWPError( $bad );
		$this->assertSame( 'perfredir_json_invalid', $bad->get_error_code() );
		$v2 = CsvPorter::check( '{"version":2,"rules":[]}' );
		$this->assertSame( 'perfredir_json_version', $v2->get_error_code() );
		$none = CsvPorter::check( '{"version":1}' );
		$this->assertSame( 'perfredir_json_rules', $none->get_error_code() );
	}

	public function test_a_bad_json_rule_is_reported_by_its_position(): void {
		$json   = '{"version":1,"rules":[{"source":"/a","target":"/b","kind":301},{"source":"/c","kind":301},{"source":"/wp-admin/x","target":"/t","kind":301}]}';
		$report = CsvPorter::check( $json );
		$this->assertCount( 1, $report['valid'] );
		$this->assertSame( array( 2, 3 ), array_column( $report['errors'], 'line' ) );
		$this->assertStringContainsString( 'rule 2', $report['errors'][0]['reason'] );
	}
}
