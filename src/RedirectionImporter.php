<?php
/**
 * Reads the Redirection plugin's rules table into the F6 check (SPEC §9 RedirectionImporter).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Read only: nothing in Redirection's table or options is changed. Runs only on the owner's action,
 * never on load. The rows it returns go through CsvPorter::check_records(), like a CSV.
 */
final class RedirectionImporter {

	/**
	 * Rows read per query.
	 */
	private const PAGE = 500;

	/**
	 * Redirection's rules table name.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'redirection_items';
	}

	/**
	 * The plugin's name, for the Tools tab and messages.
	 *
	 * @return string
	 */
	public static function label(): string {
		return __( 'Redirection', 'performant-redirects' );
	}

	/**
	 * What to say when the plugin's table is not there.
	 *
	 * @return string
	 */
	public static function missing_message(): string {
		return __( "Redirection's table was not found.", 'performant-redirects' );
	}

	/**
	 * Whether the table exists. Called only when the owner opens the Tools tab or runs the import.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		global $wpdb;
		$table = self::table();

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The check's report for Redirection's rules.
	 *
	 * @param bool $replace Whether a duplicate source replaces the existing rule.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function check( bool $replace = false ) {
		if ( ! self::available() ) {
			return new WP_Error( 'perfredir_redirection_missing', self::missing_message() );
		}

		return CsvPorter::check_records( self::records(), $replace );
	}

	/**
	 * Every row as a record, by id, read in pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function records(): array {
		global $wpdb;
		$out  = array();
		$last = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, regex, status, action_type, action_code, action_data, match_type FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', self::table(), $last, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$size = count( $rows );
			foreach ( $rows as $row ) {
				$last  = (int) $row['id'];
				$out[] = self::record( $row );
			}
		} while ( self::PAGE === $size );

		return $out;
	}

	/**
	 * One row as a record.
	 *
	 * @param array<string, mixed> $row A row of the table.
	 * @return array<string, mixed>
	 */
	private static function record( array $row ): array {
		$id     = (int) $row['id'];
		$base   = array(
			'line'  => $id,
			/* translators: %d: a rule's id in Redirection. */
			'label' => sprintf( __( 'Redirection id %d', 'performant-redirects' ), $id ),
		);
		$reason = self::skip_reason( $row );
		if ( null !== $reason ) {
			return $base + array( 'error' => $reason );
		}
		$code = (int) $row['action_code'];

		return $base + array(
			'cells' => array(
				(string) $row['url'],
				(string) $row['action_data'],
				(string) $code,
				$row['regex'] ? 'regex' : '',
			),
		);
	}

	/**
	 * Why a row is not imported, or null when it is.
	 *
	 * @param array<string, mixed> $row A row of the table.
	 * @return string|null
	 */
	private static function skip_reason( array $row ): ?string {
		if ( 'enabled' !== $row['status'] ) {
			return __( 'skipped: not supported (disabled)', 'performant-redirects' );
		}
		if ( 'url' !== $row['action_type'] ) {
			/* translators: %s: Redirection's action type. */
			return sprintf( __( 'skipped: not supported (action %s)', 'performant-redirects' ), (string) $row['action_type'] );
		}
		if ( 'url' !== $row['match_type'] ) {
			/* translators: %s: Redirection's match type. */
			return sprintf( __( 'skipped: not supported (match %s)', 'performant-redirects' ), (string) $row['match_type'] );
		}
		$code = (int) $row['action_code'];
		// The kinds come from the store, so the importer and the store cannot drift apart.
		if ( ! in_array( $code, RuleStore::KINDS, true ) ) {
			/* translators: %d: an HTTP status code. */
			return sprintf( __( 'skipped: not supported (code %d)', 'performant-redirects' ), $code );
		}

		return null;
	}
}
