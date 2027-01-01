<?php
/**
 * Reads the Safe Redirect Manager plugin's rules into the F6 check (SPEC §9 SafeRedirectManagerImporter).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Read only: nothing of Safe Redirect Manager's is changed. Runs only on the owner's action,
 * never on load. Its rules are posts of the type redirect_rule, with the source, destination,
 * code and regular-expression flag in post meta. The plugin's own default code is 302, so a
 * rule without a usable code is skipped rather than guessed.
 */
final class SafeRedirectManagerImporter {

	/**
	 * Rows read per query.
	 */
	private const PAGE = 500;

	/**
	 * The plugin's post type.
	 */
	private const POST_TYPE = 'redirect_rule';

	/**
	 * The plugin's name, for the Tools tab and messages.
	 *
	 * @return string
	 */
	public static function label(): string {
		return __( 'Safe Redirect Manager', 'performant-redirects' );
	}

	/**
	 * What to say when the plugin's rules are not there.
	 *
	 * @return string
	 */
	public static function missing_message(): string {
		return __( "Safe Redirect Manager's redirects were not found.", 'performant-redirects' );
	}

	/**
	 * Whether any rule post exists. Called only when the owner opens the Tools tab or runs the import.
	 * The plugin's code is never loaded, so the post type is looked for in the posts table.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'trash') LIMIT 1", self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The check's report for the plugin's rules.
	 *
	 * @param bool $replace Whether a duplicate source replaces the existing rule.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function check( bool $replace = false ) {
		if ( ! self::available() ) {
			return new WP_Error( 'perfredir_srm_missing', self::missing_message() );
		}

		return CsvPorter::check_records( self::records(), $replace );
	}

	/**
	 * Every rule as a record, by post id, read in pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function records(): array {
		global $wpdb;
		$out  = array();
		$last = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'trash') AND ID > %d ORDER BY ID ASC LIMIT %d", self::POST_TYPE, $last, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$size = count( $rows );
			if ( $size > 0 ) {
				update_meta_cache( 'post', array_map( 'intval', array_column( $rows, 'ID' ) ) );
			}
			foreach ( $rows as $row ) {
				$last  = (int) $row['ID'];
				$out[] = self::record( $last, (string) $row['post_status'] );
			}
		} while ( self::PAGE === $size );

		return $out;
	}

	/**
	 * One rule as a record.
	 *
	 * @param int    $id     The rule's post id.
	 * @param string $status The post's status.
	 * @return array<string, mixed>
	 */
	private static function record( int $id, string $status ): array {
		$base   = array(
			'line'  => $id,
			/* translators: %d: a rule's id in Safe Redirect Manager. */
			'label' => sprintf( __( 'Safe Redirect Manager id %d', 'performant-redirects' ), $id ),
		);
		$source = (string) get_post_meta( $id, '_redirect_rule_from', true );
		$target = (string) get_post_meta( $id, '_redirect_rule_to', true );
		$code   = (int) get_post_meta( $id, '_redirect_rule_status_code', true );
		$regex  = (bool) get_post_meta( $id, '_redirect_rule_from_regex', true );
		$reason = self::skip_reason( $status, $source, $code, $regex );
		if ( null !== $reason ) {
			return $base + array( 'error' => $reason );
		}

		// A source ending in * is left blank: the check reads it as a wildcard.
		return $base + array( 'cells' => array( $source, $target, (string) $code, $regex ? 'regex' : '' ) );
	}

	/**
	 * Why a rule is not imported, or null when it is.
	 *
	 * @param string $status The post's status.
	 * @param string $source The stored source.
	 * @param int    $code   The stored code, 0 when none.
	 * @param bool   $regex  Whether the source is a regular expression.
	 * @return string|null
	 */
	private static function skip_reason( string $status, string $source, int $code, bool $regex ): ?string {
		if ( 'publish' !== $status ) {
			return __( 'skipped: not supported (disabled)', 'performant-redirects' );
		}
		// The plugin's own default is 302 for a missing code, so no code is not read as 301.
		if ( ! in_array( $code, RuleStore::KINDS, true ) ) {
			/* translators: %s: an HTTP status code. */
			return sprintf( __( 'skipped: not supported (code %s)', 'performant-redirects' ), $code > 0 ? (string) $code : __( 'none', 'performant-redirects' ) );
		}
		if ( ! $regex && ( false !== strpos( $source, '?' ) || substr_count( $source, '*' ) > ( '*' === substr( $source, -1 ) ? 1 : 0 ) ) ) {
			// The plugin matches a query string or a * in the middle in ways we cannot state exactly.
			return __( 'skipped: not supported (query or wildcard)', 'performant-redirects' );
		}

		return null;
	}
}
