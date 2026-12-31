<?php
/**
 * The REST routes for rules (SPEC §9 RestApi, CORE C4): list, add, update, delete and flatten.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Thin: it checks the capability, hands the input to RuleStore and Guard, and shapes the answer.
 */
final class RestApi {

	/**
	 * The route namespace.
	 */
	public const NAMESPACE = 'performant-redirects/v1';

	/**
	 * Register on rest_api_init, which only the REST server fires.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Add the routes.
	 */
	public static function routes(): void {
		$can = array( self::class, 'can_manage' );
		register_rest_route(
			self::NAMESPACE,
			'/rules',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_rules' ),
					'permission_callback' => $can,
					'args'                => array(
						'page'       => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 50,
						),
						'search'     => array(
							'type'    => 'string',
							'default' => '',
						),
						'origin'     => array(
							'type' => 'string',
							'enum' => RuleStore::ORIGINS,
						),
						'orderby'    => array(
							'type' => 'string',
							'enum' => array( 'hits', 'last_hit' ),
						),
						'order'      => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'desc',
						),
						'never_used' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create_rule' ),
					'permission_callback' => $can,
					'args'                => self::rule_args(),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'update_rule' ),
					'permission_callback' => $can,
					'args'                => self::rule_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_rule' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/rules/(?P<id>\d+)/flatten',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'flatten_rule' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/rules/skipped',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'dismiss_skipped' ),
				'permission_callback' => $can,
			)
		);
		RestApiLog::routes( $can );
		RestApiHits::routes( $can );
		RestApiImport::routes( $can );
	}

	/**
	 * Every route needs manage_options; the REST nonce is WordPress's own cookie check.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /rules.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_rules( WP_REST_Request $request ) {
		$per_page = (int) $request['per_page'];
		$list     = RuleStore::list( (int) $request['page'], $per_page, (string) $request['search'], (string) ( $request['origin'] ?? '' ), (string) ( $request['orderby'] ?? '' ), (string) $request['order'], (bool) $request['never_used'] );
		if ( is_wp_error( $list ) ) {
			return self::error( $list );
		}
		$chains   = Guard::chains();
		$rules    = array();
		$counting = HitCounter::is_on();
		foreach ( $list['rows'] as $row ) {
			$rules[] = self::shape( $row, $chains[ $row['id'] ] ?? null ) + array( 'counting' => $counting );
		}
		$pages    = (int) ceil( $list['total'] / $per_page );
		$response = new WP_REST_Response(
			array(
				'rules' => $rules,
				'total' => $list['total'],
				'pages' => $pages,
			)
		);
		$response->header( 'X-WP-Total', (string) $list['total'] );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		return $response;
	}

	/**
	 * POST /rules.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_rule( WP_REST_Request $request ) {
		$input   = self::input( $request );
		$refused = self::refusal( $input, null );
		if ( $refused ) {
			return $refused;
		}
		$id = RuleStore::add( $input );
		if ( is_wp_error( $id ) ) {
			return self::error( $id );
		}

		return self::saved( $id, 201, $input );
	}

	/**
	 * PUT /rules/{id}.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_rule( WP_REST_Request $request ) {
		$id       = (int) $request['id'];
		$existing = RuleStore::get( $id );
		if ( is_wp_error( $existing ) ) {
			return self::error( $existing );
		}
		if ( null === $existing ) {
			return self::not_found();
		}
		$input   = self::input( $request );
		$refused = self::refusal( $input, $id );
		if ( $refused ) {
			return $refused;
		}
		$done = RuleStore::update( $id, $input );
		if ( is_wp_error( $done ) ) {
			return self::error( $done );
		}

		return self::saved( $id, 200, $input );
	}

	/**
	 * DELETE /rules/{id}. Works whatever the kill switch says (Must never 5).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_rule( WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$done = RuleStore::delete( $id );
		if ( is_wp_error( $done ) ) {
			return self::error( $done );
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * DELETE /rules/skipped: dismiss the not-redirected notice, as its button does.
	 */
	public static function dismiss_skipped(): WP_REST_Response {
		AddressWatcher::clear_skipped();

		return new WP_REST_Response( array( 'dismissed' => true ) );
	}

	/**
	 * POST /rules/{id}/flatten.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function flatten_rule( WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$done = Guard::flatten( $id );
		if ( is_wp_error( $done ) ) {
			return self::error( $done );
		}

		return self::saved( $id, 200, null );
	}

	/**
	 * The JSON schema for a rule's fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function rule_args(): array {
		return array(
			'source' => array(
				'type'      => 'string',
				'required'  => true,
				'maxLength' => 1000,
			),
			'target' => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 2000,
			),
			'match'  => array(
				'type'    => 'string',
				'enum'    => array( 'auto', 'regex' ),
				'default' => 'auto',
			),
			'kind'   => array(
				'type'    => 'integer',
				'enum'    => RuleStore::KINDS,
				'default' => 301,
			),
		);
	}

	/**
	 * The rule fields from a request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{source: string, target: string, kind: int}
	 */
	private static function input( WP_REST_Request $request ): array {
		return array(
			'source' => (string) $request['source'],
			'target' => (string) $request['target'],
			'kind'   => (int) $request['kind'],
			'match'  => 'regex' === $request['match'] ? 'regex' : 'auto',
		);
	}

	/**
	 * The reason a rule may not be saved, if any: its own checks, then protected paths and loops.
	 *
	 * @param array<string, mixed> $input     The rule as typed.
	 * @param int|null             $ignore_id The rule being replaced.
	 * @return WP_Error|null
	 */
	private static function refusal( array $input, ?int $ignore_id ): ?WP_Error {
		$valid = RuleStore::validate( $input );
		if ( is_wp_error( $valid ) ) {
			return self::error( $valid );
		}
		$check = Guard::check( $input, $ignore_id );
		$codes = array(
			'protected' => 'perfredir_protected_source',
			'loop'      => 'perfredir_loop',
			'too_long'  => 'perfredir_too_long',
		);
		if ( isset( $codes[ $check['status'] ] ) ) {
			return new WP_Error(
				$codes[ $check['status'] ],
				$check['message'],
				array(
					'status' => 400,
					'chain'  => $check['chain'],
				)
			);
		}

		return null;
	}

	/**
	 * The response for a saved rule.
	 *
	 * @param int                       $id     The rule's id.
	 * @param int                       $status The HTTP status.
	 * @param array<string, mixed>|null $input The rule as typed; null for no warning.
	 * @phpstan-param int<100, 599> $status
	 * @return WP_REST_Response|WP_Error
	 */
	private static function saved( int $id, int $status, ?array $input ) {
		$row = RuleStore::get( $id );
		if ( is_wp_error( $row ) ) {
			return self::error( $row );
		}
		if ( null === $row ) {
			return self::not_found();
		}
		$chains = Guard::chains();
		$body   = self::shape( $row, $chains[ $id ] ?? null );
		if ( null !== $input ) {
			$body['warning'] = Guard::live_page_warning( $row['source'] );
		}

		return new WP_REST_Response( $body, $status );
	}

	/**
	 * A rule as the API shows it.
	 *
	 * @param array<string, mixed> $row   A stored rule.
	 * @param string[]|null        $chain The chain it starts, if any.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row, ?array $chain ): array {
		return array(
			'id'       => $row['id'],
			'source'   => $row['source'],
			'target'   => $row['target'],
			'kind'     => $row['kind'],
			'match'    => $row['match'],
			'created'  => $row['created'],
			'origin'   => $row['origin'],
			'hits'     => (int) ( $row['hits'] ?? 0 ),
			'last_hit' => empty( $row['last_hit'] ) ? null : gmdate( 'c', (int) strtotime( $row['last_hit'] . ' UTC' ) ),
			'chain'    => $chain,
		);
	}

	/**
	 * Gives a store error its HTTP status (CORE C4's shape: code, message, data.status).
	 *
	 * @param WP_Error $error An error from RuleStore or Guard.
	 * @return WP_Error
	 */
	public static function error( WP_Error $error ): WP_Error {
		$code   = $error->get_error_code();
		$data   = $error->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$status = 400;
		if ( 'perfredir_not_found' === $code ) {
			$status = 404;
		} elseif ( in_array( $code, array( 'perfredir_duplicate', 'perfredir_rule_cap' ), true ) ) {
			$status = 409;
		} elseif ( 'perfredir_no_table' === $code ) {
			$status = 503;
			$code   = 'perfredir_missing_table';
		}
		if ( 'perfredir_rule_cap' === $code ) {
			$data['export'] = rest_url( self::NAMESPACE . '/export' );
		}
		$data['status'] = $status;

		return new WP_Error( $code, $error->get_error_message(), $data );
	}

	/**
	 * The error for a rule that is not there.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return self::error( new WP_Error( 'perfredir_not_found', __( 'That redirect no longer exists.', 'performant-redirects' ) ) );
	}
}
