<?php
/**
 * The REST route that resets hit counts (SPEC §9 RestApi, F10).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Part of RestApi: one batch of HitCounter::reset_batch() per call.
 */
final class RestApiHits {

	/**
	 * Add the route.
	 *
	 * @param callable $can The permission callback.
	 */
	public static function routes( callable $can ): void {
		register_rest_route(
			RestApi::NAMESPACE,
			'/rules/hits/reset',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'reset' ),
				'permission_callback' => $can,
				'args'                => array(
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * POST /rules/hits/reset.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reset( WP_REST_Request $request ) {
		$missing = Lifecycle::table_errors();
		if ( array() !== $missing ) {
			return RestApi::error( new WP_Error( 'perfredir_no_table', __( 'The redirects table is missing.', 'performant-redirects' ) ) );
		}

		return new WP_REST_Response( array( 'next_offset' => HitCounter::reset_batch( (int) $request['offset'] ) ) );
	}
}
