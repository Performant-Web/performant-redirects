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
	/*
	 * Fixed statements, so no request text is ever part of the SQL (see LogTable). Arguments: table, has-search
	 * flag (0 or 1), LIKE pattern, column, then the page size and offset.
	 */
	private const ROWS_ASC  = 'SELECT id, address, referrer_host, hits, first_seen, last_seen FROM %i WHERE (%d = 0 OR address LIKE %s) ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d';
	private const ROWS_DESC = 'SELECT id, address, referrer_host, hits, first_seen, last_seen FROM %i WHERE (%d = 0 OR address LIKE %s) ORDER BY %i DESC, id ASC LIMIT %d OFFSET %d';
	private const COUNT     = 'SELECT COUNT(*) FROM %i WHERE (%d = 0 OR address LIKE %s)';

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

		$search     = (string) $request['search'];
		$like       = '%' . $wpdb->esc_like( $search ) . '%';
		$has_search = '' === $search ? 0 : 1;
		$column     = 'last_seen' === $request['orderby'] ? 'last_seen' : 'hits';
		$asc        = 'asc' === $request['order'];
		$per_page   = (int) $request['per_page'];
		$offset     = ( (int) $request['page'] - 1 ) * $per_page;
		$rows       = (array) $wpdb->get_results(
			$wpdb->prepare( $asc ? self::ROWS_ASC : self::ROWS_DESC, $table, $has_search, $like, $column, $per_page, $offset ),
			ARRAY_A
		);
		$total      = (int) $wpdb->get_var( $wpdb->prepare( self::COUNT, $table, $has_search, $like ) );
		$all        = 0 === $has_search ? $total : LogPruner::remaining();
		$clearing   = LogPruner::is_clearing();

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
		$address         = $wpdb->get_var( $wpdb->prepare( 'SELECT address FROM %i WHERE id = %d', $table, $id ) );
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
