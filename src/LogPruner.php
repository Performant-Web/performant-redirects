<?php
/**
 * The 404 log's clean-up: the daily retention prune and "Clear log", in small WP-Cron steps (SPEC §9, P4, F5).
 *
 * @package Performant\Redirects
 */

// Every query here deletes from our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

/**
 * Deletes at most BATCH rows a step, then schedules the next step a minute later while rows remain.
 * The pending cron event is the job's state; there is no option for it.
 */
final class LogPruner {

	/**
	 * Rows deleted per step, so one step never holds the table for long.
	 */
	public const BATCH = 500;

	/**
	 * Hook of the "Clear log" steps.
	 */
	public const CLEAR_HOOK = 'perfredir_clear_log';

	/**
	 * Transient that stops two steps running at once.
	 */
	private const LOCK = 'perfredir_prune_lock';

	/**
	 * Seconds the lock lives if a step dies. A 500-row delete takes far less than the 20 s of STANDARDS §4.4.
	 */
	private const LOCK_TTL = 60;

	/**
	 * Seconds between two steps of one job.
	 */
	private const STEP_DELAY = 60;

	/**
	 * Rows the latest step deleted (the count query after it resets $wpdb->rows_affected).
	 *
	 * @var int
	 */
	public static int $last_deleted = 0;

	/**
	 * Hook the cron callbacks. Nothing runs on a page load.
	 */
	public static function register(): void {
		add_action( Lifecycle::PRUNE_HOOK, array( self::class, 'prune_step' ) );
		add_action( self::CLEAR_HOOK, array( self::class, 'clear_step' ) );
	}

	/**
	 * One step of the retention prune: delete the oldest rows past the retention, oldest first.
	 */
	public static function prune_step(): void {
		$days   = max( 1, (int) NotFoundLog::settings()['retention'] );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		self::run_step(
			'last_seen < %s ORDER BY last_seen ASC, id ASC',
			array( $cutoff ),
			Lifecycle::PRUNE_HOOK
		);
	}

	/**
	 * One step of "Clear log": delete the oldest rows by id.
	 */
	public static function clear_step(): void {
		self::run_step( '1 = 1 ORDER BY id ASC', array(), self::CLEAR_HOOK );
	}

	/**
	 * Delete one batch of the oldest rows past the retention now (WP-CLI `prune`).
	 *
	 * @return int Rows deleted.
	 */
	public static function prune_batch(): int {
		$days   = max( 1, (int) NotFoundLog::settings()['retention'] );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return self::delete_batch( 'last_seen < %s ORDER BY last_seen ASC, id ASC', array( $cutoff ) );
	}

	/**
	 * Delete one batch of the oldest rows now (WP-CLI `log clear`).
	 *
	 * @return int Rows deleted.
	 */
	public static function clear_batch(): int {
		return self::delete_batch( '1 = 1 ORDER BY id ASC', array() );
	}

	/**
	 * Start clearing the whole log. The first step runs on the next cron tick.
	 */
	public static function start_clear(): void {
		if ( ! wp_next_scheduled( self::CLEAR_HOOK ) ) {
			wp_schedule_single_event( time(), self::CLEAR_HOOK );
		}
	}

	/**
	 * Stop a running clear. Rows not yet deleted stay.
	 */
	public static function cancel_clear(): void {
		wp_clear_scheduled_hook( self::CLEAR_HOOK );
	}

	/**
	 * Whether a clear is scheduled.
	 */
	public static function is_clearing(): bool {
		return false !== wp_next_scheduled( self::CLEAR_HOOK );
	}

	/**
	 * Rows in the log now: the progress "Clear log" shows.
	 */
	public static function remaining(): int {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$suppress        = $wpdb->suppress_errors( true );
		$count           = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$wpdb->suppress_errors( $suppress );
		return $count;
	}

	/**
	 * Delete one batch and keep the stored row count right, outside the cron job.
	 *
	 * @param string   $where  A prepared-style WHERE and ORDER BY (our own text).
	 * @param string[] $values Values for the placeholders in $where.
	 * @return int Rows deleted.
	 */
	private static function delete_batch( string $where, array $values ): int {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$sql             = "DELETE FROM {$table} WHERE {$where} LIMIT " . self::BATCH;
		$wpdb->query( array() === $values ? $sql : $wpdb->prepare( $sql, $values ) );
		$deleted = (int) $wpdb->rows_affected;
		update_option( 'perfredir_log_rows', self::remaining(), false );
		return $deleted;
	}

	/**
	 * Delete one batch, keep the count right, and schedule the next step or finish.
	 *
	 * @param string   $where  A prepared-style WHERE and ORDER BY (our own text, never request data).
	 * @param string[] $values Values for the placeholders in $where.
	 * @param string   $hook   The hook to schedule again while rows remain.
	 */
	private static function run_step( string $where, array $values, string $hook ): void {
		global $wpdb;

		if ( array() !== Lifecycle::table_errors() ) {
			wp_clear_scheduled_hook( Lifecycle::PRUNE_HOOK );
			wp_clear_scheduled_hook( self::CLEAR_HOOK );
			return;
		}
		if ( false !== get_transient( self::LOCK ) ) {
			// Each step is one consumed cron event, so a held lock must put this job's next step back.
			// The check keeps the daily prune from stacking a second event on its recurring one.
			if ( false === wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( time() + self::STEP_DELAY, $hook );
			}
			return;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );

		list( , $table ) = Lifecycle::table_names();
		$sql             = "DELETE FROM {$table} WHERE {$where} LIMIT " . self::BATCH;
		$wpdb->query( array() === $values ? $sql : $wpdb->prepare( $sql, $values ) );
		self::$last_deleted = (int) $wpdb->rows_affected;
		$more               = self::BATCH <= self::$last_deleted;

		$total = self::remaining();
		update_option( 'perfredir_log_rows', $total, false );
		delete_transient( self::LOCK );

		if ( 0 === $total ) {
			wp_clear_scheduled_hook( Lifecycle::PRUNE_HOOK ); // SPEC §9: the prune runs while the log has rows.
			wp_clear_scheduled_hook( self::CLEAR_HOOK );
		} elseif ( $more ) {
			wp_schedule_single_event( time() + self::STEP_DELAY, $hook );
		}
	}
}
