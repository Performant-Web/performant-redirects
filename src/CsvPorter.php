<?php
/**
 * CSV export, the import check and batched import (SPEC §9 CsvPorter, F6).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Nothing is stored between calls: the caller sends the CSV to check(), then the valid rows to import() in batches.
 */
final class CsvPorter {

	/**
	 * The most bytes the screen and REST accept.
	 */
	public const MAX_BYTES = 2097152;

	/**
	 * The most rows one import() call takes.
	 */
	public const BATCH = 500;

	/**
	 * The header row.
	 */
	public const HEADER = array( 'source', 'target', 'kind', 'match' );

	/**
	 * Every rule as CSV, oldest first.
	 *
	 * @return string
	 */
	public static function export(): string {
		$out = self::line( self::HEADER );
		foreach ( self::ordered_rules() as $rule ) {
			$out .= self::line( array( $rule['source'], $rule['target'], (string) $rule['kind'], $rule['match'] ) );
		}

		return $out;
	}

	/**
	 * Every rule as the JSON document, oldest first.
	 *
	 * @return string
	 */
	public static function export_json(): string {
		return JsonReader::export( self::ordered_rules() );
	}

	/**
	 * Every stored rule, by id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function ordered_rules(): array {
		$rules = Guard::all_rules();
		usort(
			$rules,
			static function ( $a, $b ) {
				return $a['id'] <=> $b['id'];
			}
		);

		return $rules;
	}

	/**
	 * Reads a CSV and reports what would import. Nothing is saved.
	 *
	 * @param string $csv          The file's contents.
	 * @param bool   $replace      Whether a duplicate source replaces the existing rule.
	 * @param bool   $enforce_size Whether the 2 MB limit applies (WP-CLI turns it off).
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function check( string $csv, bool $replace = false, bool $enforce_size = true ) {
		if ( $enforce_size && strlen( $csv ) > self::MAX_BYTES ) {
			return new WP_Error( 'perfredir_csv_too_big', __( 'That file is over 2 MB. Split it into smaller files.', 'performant-redirects' ) );
		}
		if ( false !== strpos( $csv, "\0" ) || ! preg_match( '//u', $csv ) ) {
			return new WP_Error( 'perfredir_csv_not_text', __( 'That file is not a text file. Export a CSV and try again.', 'performant-redirects' ) );
		}
		$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		if ( JsonReader::looks_like( $csv ) ) {
			$records = JsonReader::records( $csv );
			if ( is_wp_error( $records ) ) {
				return $records;
			}
		} else {
			$records = self::records( $csv );
			$first   = array_shift( $records );
			if ( null === $first || array_map( 'strtolower', array_map( 'trim', $first['cells'] ) ) !== self::HEADER ) {
				return self::failed( 1, __( 'The first line must be: source,target,kind,match', 'performant-redirects' ) );
			}
		}

		return self::check_records( $records, $replace );
	}

	/**
	 * Judges records from any reader (CSV, JSON, Redirection). Nothing is saved.
	 *
	 * @param array<int, array<string, mixed>> $records Records: line, and cells or error; an optional label names the line.
	 * @param bool                             $replace Whether a duplicate source replaces the existing rule.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}
	 */
	public static function check_records( array $records, bool $replace = false ): array {
		$state = self::state();
		$valid = array();
		$bad   = array();
		foreach ( $records as $record ) {
			$row = isset( $record['cells'] ) ? self::read_row( $record['cells'] ) : new WP_Error( 'perfredir_json_rule', $record['error'] ?? '' );
			$why = is_wp_error( $row ) ? $row->get_error_message() : self::judge( $row, $replace, $state );
			if ( null === $why ) {
				$valid[] = $row + array( 'line' => $record['line'] );
				continue;
			}
			$bad[] = array(
				'line'   => $record['line'],
				'reason' => $why,
			) + ( isset( $record['label'] ) ? array( 'label' => $record['label'] ) : array() );
		}

		return array(
			'valid'  => $valid,
			'errors' => $bad,
		);
	}

	/**
	 * Saves up to 500 rows that check() accepted.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows from check()'s "valid".
	 * @param bool                             $replace Whether a duplicate source replaces the existing rule.
	 * @return array{added: int, replaced: int, errors: array<int, array{line: int, reason: string}>}
	 */
	public static function import( array $rows, bool $replace ): array {
		$result = array(
			'added'    => 0,
			'replaced' => 0,
			'errors'   => array(),
		);
		if ( count( $rows ) > self::BATCH ) {
			/* translators: %d: the most rows one batch takes. */
			$result['errors'][] = self::error( 0, sprintf( __( 'Send at most %d rows at a time.', 'performant-redirects' ), self::BATCH ) );

			return $result;
		}
		$state = self::state();
		foreach ( array_values( $rows ) as $index => $input ) {
			$line = isset( $input['line'] ) ? (int) $input['line'] : $index + 1;
			$row  = RuleStore::validate( (array) $input );
			$why  = is_wp_error( $row ) ? $row->get_error_message() : self::judge( $row, $replace, $state, false );
			if ( null !== $why ) {
				$result['errors'][] = self::error( $line, $why );
				continue;
			}
			$twin  = isset( $state['keys'][ $row['lookup_key'] ] ) ? $state['keys'][ $row['lookup_key'] ] : 0;
			$saved = self::save( $row, $twin );
			if ( is_wp_error( $saved ) ) {
				$result['errors'][] = self::error( $line, $saved->get_error_message() );
				continue;
			}
			$twin ? ++$result['replaced'] : ++$result['added'];
			self::remember( $state, $row, $saved );
		}

		return $result;
	}

	/**
	 * Adds a rule, or updates the one it replaces.
	 *
	 * @param array<string, mixed> $row  A validated row.
	 * @param int                  $twin The id of the rule at the same address, or 0.
	 * @return int|WP_Error The rule's id.
	 */
	private static function save( array $row, int $twin ) {
		$input = array(
			'source' => $row['source'],
			'target' => $row['target'],
			'kind'   => $row['kind'],
			'match'  => $row['match'],
		);
		if ( ! $twin ) {
			return RuleStore::add( $input );
		}
		$done = RuleStore::update( $twin, $input );

		return is_wp_error( $done ) ? $done : $twin;
	}

	/**
	 * Why a validated row cannot go in, or null when it can. A good row is added to $state for the rows after it.
	 *
	 * @param array<string, mixed> $row     A validated row.
	 * @param bool                 $replace Whether a duplicate replaces.
	 * @param array<string, mixed> $state   Stored rules, by id, and their ids by key.
	 * @param bool                 $track   Whether to add the row to $state (the check does; import() does after saving).
	 * @return string|null
	 */
	private static function judge( array $row, bool $replace, array &$state, bool $track = true ): ?string {
		$twin = isset( $state['keys'][ $row['lookup_key'] ] ) ? $state['keys'][ $row['lookup_key'] ] : 0;
		if ( $twin && ( ! $replace || $twin < 0 ) ) {
			return $twin < 0
				? __( 'This address is already earlier in the file.', 'performant-redirects' )
				: __( 'already exists', 'performant-redirects' );
		}
		if ( 'regex' === $row['match'] && ! isset( $state['regex'][ $row['lookup_key'] ] ) && count( $state['regex'] ) >= PatternList::MAX ) {
			return __( 'At most 100 pattern rules. Delete one or use a wildcard rule.', 'performant-redirects' );
		}
		$verdict = Guard::check( $row, $twin ? $twin : null, $state['index'] );
		if ( in_array( $verdict['status'], array( 'loop', 'protected', 'too_long' ), true ) ) {
			return $verdict['message'];
		}
		if ( $track ) {
			self::remember( $state, $row, $state['next']-- );
		}

		return null;
	}

	/**
	 * Records a rule in the in-memory copy, in place of the one at the same address.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param array<string, mixed> $row   A validated row.
	 * @param int                  $id    Its id (negative while only checked).
	 */
	private static function remember( array &$state, array $row, int $id ): void {
		if ( isset( $state['keys'][ $row['lookup_key'] ] ) ) {
			$state['index']->remove( $state['keys'][ $row['lookup_key'] ] );
		}
		$state['keys'][ $row['lookup_key'] ] = $id;
		unset( $state['regex'][ $row['lookup_key'] ] );
		if ( 'regex' === $row['match'] ) {
			$state['regex'][ $row['lookup_key'] ] = true;
		}
		$state['index']->add( array( 'id' => $id ) + $row );
	}

	/**
	 * The stored rules in memory, so a big file does not query for every row.
	 *
	 * @return array{index: RuleIndex, keys: array<string, int>, regex: array<string, bool>, next: int}
	 */
	private static function state(): array {
		$state = array(
			'index' => new RuleIndex(),
			'keys'  => array(),
			'regex' => array(),
			'next'  => -1,
		);
		foreach ( Guard::all_rules() as $rule ) {
			$state['index']->add( $rule );
			$state['keys'][ $rule['lookup_key'] ] = $rule['id'];
			if ( 'regex' === $rule['match'] ) {
				$state['regex'][ $rule['lookup_key'] ] = true;
			}
		}

		return $state;
	}

	/**
	 * One CSV line's cells as a validated row, or the reason it is not one.
	 *
	 * @param string[] $cells The cells.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function read_row( array $cells ) {
		if ( count( $cells ) < 3 ) {
			return new WP_Error( 'perfredir_csv_columns', __( 'Expected source, target, kind and match.', 'performant-redirects' ) );
		}
		$cells = array_map(
			static function ( $cell ) {
				return trim( (string) preg_replace( "/^'(?=[=+\\-@])/", '', trim( (string) $cell ) ) );
			},
			$cells
		);
		$match = isset( $cells[3] ) ? strtolower( $cells[3] ) : '';
		if ( '' !== $match && ! in_array( $match, array( 'exact', 'wildcard', 'query', 'regex' ), true ) ) {
			return new WP_Error( 'perfredir_csv_match', __( 'unknown match type', 'performant-redirects' ) );
		}
		$row = RuleStore::validate(
			array(
				'source' => $cells[0],
				'target' => $cells[1],
				'kind'   => $cells[2],
				'match'  => $match,
			)
		);
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( '' !== $match && $match !== $row['match'] ) {
			return new WP_Error( 'perfredir_csv_match', __( 'The match column must be exact, wildcard for a source ending in /*, or query for a source with ?name=value', 'performant-redirects' ) );
		}

		return $row;
	}

	/**
	 * Splits a CSV into records with the line each starts on.
	 *
	 * @param string $csv The text.
	 * @return array<int, array{line: int, cells: string[]}>
	 */
	private static function records( string $csv ): array {
		// An in-memory stream, not a file: fgetcsv is the one parser that keeps a quoted newline inside its cell.
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$handle = fopen( 'php://memory', 'r+' );
		$out    = array();
		if ( false === $handle ) {
			return $out;
		}
		fwrite( $handle, $csv );
		rewind( $handle );
		$line  = 1;
		$pos   = 0;
		$cells = fgetcsv( $handle, 0, ',', '"', '' );
		while ( false !== $cells ) {
			$end = (int) ftell( $handle );
			if ( array( null ) !== $cells ) {
				$out[] = array(
					'line'  => $line,
					'cells' => array_map( 'strval', $cells ),
				);
			}
			$line += substr_count( $csv, "\n", $pos, $end - $pos );
			$pos   = $end;
			$cells = fgetcsv( $handle, 0, ',', '"', '' );
		}
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $out;
	}

	/**
	 * One CSV line, with a leading quote on a cell a spreadsheet would run as a formula.
	 *
	 * @param string[] $cells The cells.
	 * @return string
	 */
	public static function line( array $cells ): string {
		$cells = array_map(
			static function ( $cell ) {
				$cell = (string) $cell;
				if ( '' !== $cell && false !== strpos( '=+-@', $cell[0] ) ) {
					$cell = "'" . $cell;
				}
				return '"' . str_replace( '"', '""', $cell ) . '"';
			},
			$cells
		);

		return implode( ',', $cells ) . "\n";
	}

	/**
	 * A report with one error and nothing valid.
	 *
	 * @param int    $line   The line.
	 * @param string $reason Why.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array{line: int, reason: string}>}
	 */
	private static function failed( int $line, string $reason ): array {
		return array(
			'valid'  => array(),
			'errors' => array( self::error( $line, $reason ) ),
		);
	}

	/**
	 * One error entry.
	 *
	 * @param int    $line   The line.
	 * @param string $reason Why.
	 * @return array{line: int, reason: string}
	 */
	private static function error( int $line, string $reason ): array {
		return array(
			'line'   => $line,
			'reason' => $reason,
		);
	}
}
