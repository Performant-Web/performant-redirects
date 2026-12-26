<?php
/**
 * The REST routes for the 404 log (SPEC §9 RestApi, F4, F5).
 *
 * @package Performant\Redirects
 */

// Every query here reads or deletes our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Part of RestApi: list, clear, delete and ignore. "Clear" only schedules LogPruner's steps.
 */
final class RestApiLog {

	/**
	 * Add the log routes.
	 *
	 * @param callable $can The permission callback.
	 */
	public static function routes( callable $can ): void {
		register_rest_route(
			RestApi::NAMESPACE,
			'/log',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_rows' ),
					'permission_callback' => $can,
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 50,
						),
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'orderby'  => array(
							'type'    => 'string',
							'enum'    => array( 'hits', 'last_seen' ),
							'default' => 'hits',
						),
						'order'    => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'desc',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'clear' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/log/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'delete_row' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/log/(?P<id>\d+)/ignore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'ignore_row' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * GET /log.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_rows( WP_REST_Request $request ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();

		$where = '';
		if ( '' !== (string) $request['search'] ) {
			$where = $wpdb->prepare( 'WHERE address LIKE %s', '%' . $wpdb->esc_like( (string) $request['search'] ) . '%' );
		}
		$column   = 'last_seen' === $request['orderby'] ? 'last_seen' : 'hits';
		$dir      = 'asc' === $request['order'] ? 'ASC' : 'DESC';
		$per_page = (int) $request['per_page'];
		$offset   = ( (int) $request['page'] - 1 ) * $per_page;
		$rows     = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, address, referrer_host, hits, first_seen, last_seen FROM {$table} {$where} ORDER BY {$column} {$dir}, id ASC LIMIT %d OFFSET %d", $per_page, $offset ),
			ARRAY_A
		);
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		$all      = '' === $where ? $total : LogPruner::remaining();
		$clearing = LogPruner::is_clearing();

		foreach ( $rows as &$row ) {
			$row['id']   = (int) $row['id'];
			$row['hits'] = (int) $row['hits'];
		}
		unset( $row );

		return new WP_REST_Response(
			array(
				'rows'      => $rows,
				'total'     => $total,
				'full'      => NotFoundLog::MAX_ROWS <= $all,
				'clearing'  => $clearing,
				'remaining' => $clearing ? $all : 0,
			)
		);
	}

	/**
	 * DELETE /log. Deletes nothing itself (F5): it schedules the 500-row steps.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function clear() {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		LogPruner::start_clear();

		return new WP_REST_Response(
			array(
				'clearing'  => true,
				'remaining' => LogPruner::remaining(),
			),
			202
		);
	}

	/**
	 * DELETE /log/{id}.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_row( WP_REST_Request $request ) {
		$gone = self::remove( (int) $request['id'] );
		if ( $gone instanceof WP_Error ) {
			return $gone;
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => (int) $request['id'],
			)
		);
	}

	/**
	 * POST /log/{id}/ignore: stop logging the address and drop its row.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function ignore_row( WP_REST_Request $request ) {
		$address = self::ignore( (int) $request['id'] );
		if ( $address instanceof WP_Error ) {
			return $address;
		}

		return new WP_REST_Response( array( 'ignored' => $address ) );
	}

	/**
	 * Add a row's address to the ignore list and drop the row.
	 *
	 * @param int $id The row.
	 * @return string|WP_Error The address.
	 */
	public static function ignore( int $id ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$address         = $wpdb->get_var( $wpdb->prepare( "SELECT address FROM {$table} WHERE id = %d", $id ) );
		if ( null === $address ) {
			return self::not_found();
		}

		$saved   = get_option( 'perfredir_settings', array() );
		$saved   = is_array( $saved ) ? $saved : array();
		$ignored = NotFoundLog::settings()['ignored_paths'];
		if ( ! in_array( $address, $ignored, true ) ) {
			$ignored[] = $address;
		}
		$saved['ignored_paths'] = array_values( $ignored );
		update_option( 'perfredir_settings', $saved );
		self::remove( $id );

		return $address;
	}

	/**
	 * Delete one row and keep the stored count right.
	 *
	 * @param int $id The row.
	 * @return true|WP_Error
	 */
	public static function remove( int $id ) {
		$missing = self::missing_table();
		if ( $missing ) {
			return $missing;
		}
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$deleted         = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		if ( ! $deleted ) {
			return self::not_found();
		}
		update_option( 'perfredir_log_rows', LogPruner::remaining(), false );

		return true;
	}

	/**
	 * The 503 for a missing log table.
	 *
	 * @return WP_Error|null
	 */
	private static function missing_table(): ?WP_Error {
		list( , $table ) = Lifecycle::table_names();
		if ( in_array( $table, Lifecycle::table_errors(), true ) ) {
			return RestApi::error( new WP_Error( 'perfredir_no_table', __( 'The log table is missing. Deactivate and activate the plugin to create it again.', 'performant-redirects' ) ) );
		}

		return null;
	}

	/**
	 * The 404 for a row that is not there.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return RestApi::error( new WP_Error( 'perfredir_not_found', __( 'That log entry no longer exists.', 'performant-redirects' ) ) );
	}
}
