<?php
/**
 * Reads the WP 301 Redirects plugin's rules table into the F6 check (SPEC §9 Wp301RedirectsImporter).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Read only: nothing in WP 301 Redirects's table is changed. Runs only on the owner's action,
 * never on load. The rows it returns go through CsvPorter::check_records(), like a CSV.
 */
final class Wp301RedirectsImporter {

	/**
	 * Rows read per query.
	 */
	private const PAGE = 500;

	/**
	 * The plugin's rules table name.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'redirects';
	}

	/**
	 * The plugin's name, for the Tools tab and messages.
	 *
	 * @return string
	 */
	public static function label(): string {
		return __( 'WP 301 Redirects', 'performant-redirects' );
	}

	/**
	 * What to say when the plugin's table is not there.
	 *
	 * @return string
	 */
	public static function missing_message(): string {
		return __( "WP 301 Redirects's redirects were not found.", 'performant-redirects' );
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
	 * The check's report for the plugin's rules.
	 *
	 * @param bool $replace Whether a duplicate source replaces the existing rule.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function check( bool $replace = false ) {
		if ( ! self::available() ) {
			return new WP_Error( 'perfredir_wp301redirects_missing', self::missing_message() );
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
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, url_from, url_to, status, type FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', self::table(), $last, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
			/* translators: %d: a rule's id in WP 301 Redirects. */
			'label' => sprintf( __( 'WP 301 Redirects id %d', 'performant-redirects' ), $id ),
		);
		$reason = self::skip_reason( $row );
		if ( null !== $reason ) {
			return $base + array( 'error' => $reason );
		}
		// The plugin's own default is 301, so an empty status is 301.
		$code = '' === trim( (string) $row['status'] ) ? 301 : (int) $row['status'];

		// The match is left blank: the check reads a source ending in * as a wildcard.
		return $base + array(
			'cells' => array( (string) $row['url_from'], (string) $row['url_to'], (string) $code, '' ),
		);
	}

	/**
	 * Why a row is not imported, or null when it is.
	 *
	 * @param array<string, mixed> $row A row of the table.
	 * @return string|null
	 */
	private static function skip_reason( array $row ): ?string {
		$status = trim( (string) $row['status'] );
		if ( 'inactive' === $status ) {
			return __( 'skipped: not supported (disabled)', 'performant-redirects' );
		}
		if ( 'url' !== $row['type'] ) {
			// A "post" rule stores a post id, which only the plugin could turn into an address.
			/* translators: %s: WP 301 Redirects's rule type. */
			return sprintf( __( 'skipped: not supported (type %s)', 'performant-redirects' ), (string) $row['type'] );
		}
		$code = '' === $status ? 301 : (int) $status;
		// The kinds come from the store, so the importer and the store cannot drift apart.
		if ( ! in_array( $code, RuleStore::KINDS, true ) ) {
			/* translators: %s: an HTTP status code. */
			return sprintf( __( 'skipped: not supported (code %s)', 'performant-redirects' ), $status );
		}

		return null;
	}
}
