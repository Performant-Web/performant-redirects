<?php
/**
 * LogPruner: batched retention prune and Clear log (SPEC §12 P4, F5).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Lifecycle;
use Performant\Redirects\LogPruner;
use WP_UnitTestCase;

/**
 * Covers src/LogPruner.php.
 */
class LogPrunerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install_site();
		$this->table_do( 'DELETE FROM %s' );
		delete_option( 'perfredir_settings' );
		delete_transient( 'perfredir_prune_lock' );
		wp_clear_scheduled_hook( Lifecycle::PRUNE_HOOK );
		wp_clear_scheduled_hook( LogPruner::CLEAR_HOOK );
	}

	private function table_do( string $sql ) {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		return $wpdb->query( sprintf( $sql, $table ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Insert rows in one statement.
	 *
	 * @param int    $count Rows to add.
	 * @param int    $days  How many days ago they were last seen.
	 * @param string $tag   Makes the addresses unique.
	 */
	private function add_rows( int $count, int $days, string $tag ): void {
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

	public function test_prune_deletes_oldest_500_per_step_and_keeps_newer_rows() {
		$this->add_rows( 1200, 40, 'old' );
		$this->add_rows( 10, 1, 'new' );

		LogPruner::prune_step();
		$this->assertSame( 500, LogPruner::$last_deleted );
		$this->assertSame( 710, LogPruner::remaining() );
		$this->assertNotFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );

		$steps = 1;
		while ( LogPruner::remaining() > 10 && $steps < 10 ) {
			LogPruner::prune_step();
			++$steps;
		}
		$this->assertSame( 3, $steps );
		$this->assertSame( 10, LogPruner::remaining() );
		$this->assertSame( 10, (int) get_option( 'perfredir_log_rows' ) );
	}

	public function test_retention_of_7_days_deletes_8_days_and_keeps_6() {
		update_option( 'perfredir_settings', array( 'retention' => 7 ) );
		$this->add_rows( 3, 8, 'gone' );
		$this->add_rows( 2, 6, 'kept' );

		LogPruner::prune_step();

		$this->assertSame( 2, LogPruner::remaining() );
	}

	public function test_clear_deletes_at_most_500_per_step_then_empties_and_unschedules_prune() {
		$this->add_rows( 1200, 1, 'row' );
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Lifecycle::PRUNE_HOOK );

		LogPruner::start_clear();
		$this->assertTrue( LogPruner::is_clearing() );

		$affected = array();
		for ( $left = 5; $left > 0; --$left ) {
			LogPruner::clear_step();
			$affected[] = LogPruner::$last_deleted;
			if ( 0 === LogPruner::remaining() ) {
				break;
			}
		}
		$this->assertSame( array( 500, 500, 200 ), $affected );
		$this->assertSame( 0, LogPruner::remaining() );
		$this->assertSame( 0, (int) get_option( 'perfredir_log_rows' ) );
		$this->assertFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );
		$this->assertFalse( LogPruner::is_clearing() );
	}

	public function test_cancel_clear_keeps_remaining_rows_and_unschedules() {
		$this->add_rows( 1200, 1, 'row' );
		LogPruner::start_clear();
		LogPruner::clear_step();

		LogPruner::cancel_clear();

		$this->assertSame( 700, LogPruner::remaining() );
		$this->assertFalse( wp_next_scheduled( LogPruner::CLEAR_HOOK ) );
	}

	public function test_a_step_exits_while_another_holds_the_lock() {
		$this->add_rows( 5, 1, 'row' );
		set_transient( 'perfredir_prune_lock', time(), 60 );

		LogPruner::clear_step();

		$this->assertSame( 5, LogPruner::remaining() );
		$this->assertTrue( LogPruner::is_clearing(), 'The clear must be scheduled again, or it stops with rows left.' );

		LogPruner::clear_step();

		$this->assertSame( 1, $this->count_scheduled( LogPruner::CLEAR_HOOK ), 'Never two clear events at once.' );
	}

	public function test_a_clear_held_back_by_the_lock_runs_to_the_end_once_released() {
		$this->add_rows( 1200, 1, 'row' );
		set_transient( 'perfredir_prune_lock', time(), 60 );
		LogPruner::clear_step();
		delete_transient( 'perfredir_prune_lock' );

		LogPruner::clear_step();
		LogPruner::clear_step();
		LogPruner::clear_step();

		$this->assertSame( 0, LogPruner::remaining() );
		$this->assertFalse( LogPruner::is_clearing() );
	}

	/**
	 * Number of cron events for a hook.
	 *
	 * @param string $hook Hook name.
	 */
	private function count_scheduled( string $hook ): int {
		$count = 0;
		foreach ( _get_cron_array() as $events ) {
			$count += isset( $events[ $hook ] ) ? count( $events[ $hook ] ) : 0;
		}
		return $count;
	}

	public function test_missing_table_unschedules_and_does_nothing() {
		global $wpdb;
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Lifecycle::PRUNE_HOOK );
		list( , $table ) = Lifecycle::table_names();
		$wpdb->query( "DROP TABLE {$table}" ); // phpcs:ignore WordPress.DB

		LogPruner::prune_step();

		$this->assertFalse( wp_next_scheduled( Lifecycle::PRUNE_HOOK ) );
		Lifecycle::install_site();
	}
}
