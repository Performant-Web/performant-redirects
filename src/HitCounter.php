<?php
/**
 * Counts how often each rule is used, when the owner turns it on (SPEC §9 HitCounter, F10).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * One UPDATE per redirected GET, and nothing at all with the setting off. Adds no hook: RequestHandler calls it.
 */
final class HitCounter {

	/**
	 * The key in `perfredir_settings`, and the column RuleStore::find() returns it as.
	 */
	public const SETTING = 'count_hits';

	/**
	 * Count one use of a rule RequestHandler is about to apply.
	 *
	 * The flag arrives on the row from RuleStore::find(), read in the same query as the rule,
	 * so the setting costs no query of its own (SPEC §10).
	 *
	 * @param array<string, mixed> $rule The rule, as RuleStore::find() returned it.
	 */
	public static function count( array $rule ): void {
		if ( empty( $rule[ self::SETTING ] ) || empty( $rule['id'] ) || self::is_head() ) {
			return;
		}
		global $wpdb;
		$table = Lifecycle::table_names()[0];
		// A failed write (an old table without the columns) must never stop the redirect or show an error.
		$was = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table; one write with no read first.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', $table, current_time( 'mysql', true ), (int) $rule['id'] ) );
		$wpdb->suppress_errors( $was );
	}

	/**
	 * Whether the owner has turned counting on. For the admin screens; the front end never calls it.
	 */
	public static function is_on(): bool {
		$saved = get_option( 'perfredir_settings', array() );

		return is_array( $saved ) && ! empty( $saved[ self::SETTING ] );
	}

	/**
	 * The LIKE pattern that finds the setting, saved as true, in the stored option. RuleStore::find uses it
	 * inside its own query, where the setting reads 1 when on and 0 when off.
	 */
	public static function flag_needle(): string {
		global $wpdb;
		// The option is stored serialised; a saved true reads `s:10:"count_hits";b:1;`.
		return '%' . $wpdb->esc_like( serialize( self::SETTING ) . 'b:1;' ) . '%'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches how WordPress stores the option.
	}

	/**
	 * Rules reset per step (CORE C5: no request updates more than this many rows).
	 */
	public const BATCH = 500;

	/**
	 * Zero the counts of the next BATCH rules by id, from an offset in that order.
	 *
	 * @param int $offset Rules already done.
	 * @return int|null The offset for the next step, or null when no rules are left.
	 */
	public static function reset_batch( int $offset ): ?int {
		global $wpdb;
		$table  = Lifecycle::table_names()[0];
		$offset = max( 0, $offset );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table; the ids come from our own query.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $table, self::BATCH, $offset ) );
		if ( array() === $ids ) {
			return null;
		}
		$ids = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 0, last_hit = NULL WHERE FIND_IN_SET(id, %s)', $table, $ids ) );
		// phpcs:enable

		return self::BATCH <= substr_count( $ids, ',' ) + 1 ? $offset + self::BATCH : null;
	}

	/**
	 * A HEAD request is never counted (SPEC F10).
	 */
	private static function is_head(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		return 'HEAD' === $method;
	}
}
