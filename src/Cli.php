<?php
/**
 * The `wp performant-redirects` command (SPEC §9, F8, F7).
 *
 * @package Performant\Redirects
 */

// The log is read from our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

use WP_CLI;
use WP_Error;

/**
 * Manage redirects and the 404 log from the command line.
 */
final class Cli {

	/**
	 * List redirects, by id.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or count.
	 *
	 * [--search=<text>]
	 * : Only rules whose source or target contains this text.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function list( $args, $assoc_args ): void {
		$rows = array();
		$page = 1;
		do {
			$got  = self::ok( RuleStore::list( $page, LogPruner::BATCH, (string) ( $assoc_args['search'] ?? '' ) ) );
			$rows = array_merge( $rows, $got['rows'] );
			$more = count( $rows ) < $got['total'] && array() !== $got['rows'];
			++$page;
		} while ( $more );
		usort(
			$rows,
			static function ( $a, $b ) {
				return $a['id'] <=> $b['id'];
			}
		);
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'source', 'target', 'kind', 'match' ) );
	}

	/**
	 * Add a redirect.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : A path or a full URL on this site; a path may end in /*, or have ?name=value pairs (quote it).
	 *
	 * [<target>]
	 * : Where it goes. Not needed for 410.
	 *
	 * [--kind=<kind>]
	 * : 301 (default), 302, 303, 307, 308 or 410.
	 *
	 * [--regex]
	 * : Treat <source> as a regular expression (a pattern rule). Quote it.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function add( $args, $assoc_args ): void {
		$input = array(
			'source' => (string) $args[0],
			'target' => (string) ( $args[1] ?? '' ),
			'kind'   => (int) ( $assoc_args['kind'] ?? 301 ),
		);
		if ( ! empty( $assoc_args['regex'] ) ) {
			$input['match'] = 'regex';
		}
		$valid  = self::ok( RuleStore::validate( $input ) );
		$source = (string) $valid['source'];
		$check  = Guard::check( $input );
		if ( in_array( $check['status'], array( 'protected', 'loop', 'too_long' ), true ) ) {
			WP_CLI::error( $check['message'] );
		}
		$id = self::ok( RuleStore::add( $input ) );
		if ( 'chain' === $check['status'] ) {
			WP_CLI::warning( $check['message'] );
		}
		$live = Guard::live_page_warning( $source );
		if ( null !== $live ) {
			WP_CLI::warning( $live );
		}
		WP_CLI::success( "Added redirect {$id}." );
	}

	/**
	 * Delete redirects. Works when PERFORMANT_REDIRECTS_DISABLE is set.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Rule ids.
	 *
	 * [--all]
	 * : Delete every rule.
	 *
	 * [--yes]
	 * : Do not ask before --all.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function delete( $args, $assoc_args ): void {
		if ( ! empty( $assoc_args['all'] ) ) {
			WP_CLI::confirm( 'Delete every redirect?', $assoc_args );
			$args = array_column( self::ok( RuleStore::all() ), 'id' );
		}
		$missing = 0;
		$deleted = 0;
		foreach ( $args as $id ) {
			$done = RuleStore::delete( (int) $id );
			if ( is_wp_error( $done ) && 'perfredir_not_found' !== $done->get_error_code() ) {
				WP_CLI::error( $done->get_error_message() );
			}
			if ( is_wp_error( $done ) ) {
				WP_CLI::warning( "No redirect {$id}." );
				++$missing;
				continue;
			}
			++$deleted;
		}
		WP_CLI::success( "Deleted {$deleted} redirect(s)." );
		if ( $missing ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Import redirects from a CSV or JSON file (source,target,kind,match).
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : The CSV or JSON file. Not needed with --from.
	 *
	 * [--from=<plugin>]
	 * : Read another plugin's rules instead of a file. One of the slugs in ImportSources ("redirection", "wp-301-redirects", "simple-301-redirects" or "safe-redirect-manager"), read only.
	 *
	 * [--dry-run]
	 * : Report what would happen and save nothing.
	 *
	 * [--replace]
	 * : A rule at the same source replaces the stored one.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function import( $args, $assoc_args ): void {
		self::need_tables();
		$replace = ! empty( $assoc_args['replace'] );
		if ( isset( $assoc_args['from'] ) ) {
			$class = ImportSources::get( (string) $assoc_args['from'] );
			if ( null === $class ) {
				WP_CLI::error( ImportSources::unknown_message() );
				return;
			}
			$report = self::ok( $class::check( $replace ) );
		} else {
			// A directory is readable, but file_get_contents() on it warns; only a regular file is read.
			$csv = isset( $args[0] ) && is_file( $args[0] ) && is_readable( $args[0] ) ? (string) file_get_contents( $args[0] ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( null === $csv ) {
				WP_CLI::error( 'Cannot read ' . ( $args[0] ?? 'a file' ) . '.' );
				return;
			}
			$report = self::ok( CsvPorter::check( $csv, $replace, false ) );
		}
		$errors = $report['errors'];
		if ( array() !== $errors ) {
			WP_CLI\Utils\format_items( 'table', self::labelled( $errors ), array( 'line', 'reason' ) );
		}
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::log( count( $report['valid'] ) . ' row(s) would import.' );
			array() === $errors ? null : WP_CLI::halt( 1 );
			return;
		}
		$bar   = WP_CLI\Utils\make_progress_bar( 'Importing', count( $report['valid'] ) );
		$count = 0;
		foreach ( array_chunk( $report['valid'], CsvPorter::BATCH ) as $batch ) {
			$done   = CsvPorter::import( $batch, $replace );
			$count += $done['added'] + $done['replaced'];
			$errors = array_merge( $errors, $done['errors'] );
			$size   = count( $batch );
			for ( $i = 0; $i < $size; $i++ ) {
				$bar->tick();
			}
		}
		$bar->finish();
		WP_CLI::success( "Imported {$count} redirect(s)." );
		array() === $errors ? null : WP_CLI::halt( 1 );
	}

	/**
	 * Error rows with a label (such as "Redirection id 42") in place of the line number.
	 *
	 * @param array<int, array<string, mixed>> $errors The report's errors.
	 * @return array<int, array<string, mixed>>
	 */
	private static function labelled( array $errors ): array {
		foreach ( $errors as $i => $error ) {
			$errors[ $i ]['line'] = $error['label'] ?? $error['line'];
		}

		return $errors;
	}

	/**
	 * Export every redirect as CSV or JSON.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to write it. Default: standard output.
	 *
	 * [--format=<format>]
	 * : csv (default) or json.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function export( $args, $assoc_args = array() ): void {
		self::need_tables();
		$csv = isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ? CsvPorter::export_json() : CsvPorter::export();
		if ( ! isset( $args[0] ) ) {
			WP_CLI::out( $csv );
			return;
		}
		if ( false === file_put_contents( $args[0], $csv ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			WP_CLI::error( "The file {$args[0]} cannot be written." );
		}
		WP_CLI::success( "Exported to {$args[0]}." );
	}

	/**
	 * Show the 404 log, most hits first, or clear it with `log clear`.
	 *
	 * ## OPTIONS
	 *
	 * [<clear>]
	 * : "clear" deletes the whole log.
	 *
	 * [--limit=<n>]
	 * : Rows to show. Default 20.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 *
	 * [--yes]
	 * : Do not ask before clearing.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function log( $args, $assoc_args ): void {
		self::need_tables();
		if ( 'clear' === ( $args[0] ?? '' ) ) {
			WP_CLI::confirm( 'Delete the whole 404 log?', $assoc_args );
			self::run_batches( 'Clearing the log', array( LogPruner::class, 'clear_batch' ) );
			return;
		}
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$limit           = max( 1, (int) ( $assoc_args['limit'] ?? 20 ) );
		$rows            = $wpdb->get_results(
			$wpdb->prepare( 'SELECT address, hits, referrer_host, first_seen, last_seen FROM %i ORDER BY hits DESC, id ASC LIMIT %d', $table, $limit ),
			ARRAY_A
		);
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), (array) $rows, array( 'address', 'hits', 'referrer_host', 'first_seen', 'last_seen' ) );
	}

	/**
	 * Reset every rule's hit count with `hits reset`.
	 *
	 * ## OPTIONS
	 *
	 * <reset>
	 * : "reset" sets every count to 0 and every last-used date to never.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function hits( $args ): void {
		self::need_tables();
		if ( 'reset' !== ( $args[0] ?? '' ) ) {
			WP_CLI::error( 'Use: wp performant-redirects hits reset' );
		}
		$total = self::ok( RuleStore::count() );
		$bar   = WP_CLI\Utils\make_progress_bar( 'Resetting counts', (int) ceil( $total / HitCounter::BATCH ) );
		$next  = 0;
		do {
			$next = HitCounter::reset_batch( $next );
			$bar->tick();
		} while ( null !== $next );
		$bar->finish();
		WP_CLI::success( 'Counts reset.' );
	}

	/**
	 * Delete log rows older than the retention.
	 */
	public function prune(): void {
		self::need_tables();
		self::run_batches( 'Pruning the log', array( LogPruner::class, 'prune_batch' ) );
	}

	/**
	 * Run a delete step until it deletes less than a full batch.
	 *
	 * @param string   $label Progress bar label.
	 * @param callable $step  Returns the rows deleted.
	 */
	private static function run_batches( string $label, callable $step ): void {
		$bar   = WP_CLI\Utils\make_progress_bar( $label, (int) ceil( LogPruner::remaining() / LogPruner::BATCH ) );
		$total = 0;
		do {
			$deleted = (int) $step();
			$total  += $deleted;
			$bar->tick();
		} while ( LogPruner::BATCH <= $deleted );
		$bar->finish();
		WP_CLI::success( "Deleted {$total} log row(s)." );
	}

	/**
	 * Stop with the cause and the fix when a table is missing.
	 */
	private static function need_tables(): void {
		$missing = Lifecycle::table_errors();
		if ( array() !== $missing ) {
			WP_CLI::error( 'Missing table: ' . implode( ', ', $missing ) . '. Deactivate and activate the plugin to create it.' );
		}
	}

	/**
	 * A value, or the error's message as a WP-CLI error (exit 1).
	 *
	 * @param mixed $value A result that may be a WP_Error.
	 * @return mixed
	 */
	private static function ok( $value ) {
		if ( $value instanceof WP_Error ) {
			WP_CLI::error( $value->get_error_message() );
		}
		return $value;
	}
}
