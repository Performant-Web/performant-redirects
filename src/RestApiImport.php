<?php
/**
 * The REST routes for CSV import and export (SPEC §9 RestApi, F6).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Part of RestApi. A checked file's valid rows wait in a one-hour transient, keyed by a token,
 * and are imported 500 at a time by repeated calls.
 */
final class RestApiImport {

	/**
	 * Transient name prefix; the token follows.
	 */
	private const PREFIX = 'perfredir_import_';

	/**
	 * Add the import and export routes.
	 *
	 * @param callable $can The permission callback.
	 */
	public static function routes( callable $can ): void {
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'check' ),
				'permission_callback' => $can,
				'args'                => array(
					'replace' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/source/(?P<source>[a-z0-9-]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'check_source' ),
				'permission_callback' => $can,
				'args'                => array(
					'replace' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/redirection',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'check_redirection' ),
				'permission_callback' => $can,
				'args'                => array(
					'replace' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'import' ),
				'permission_callback' => $can,
				'args'                => array(
					'token'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/(?P<token>[A-Za-z0-9]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'cancel' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'export' ),
				'permission_callback' => $can,
			)
		);
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve_csv' ), 10, 3 );
	}

	/**
	 * POST /import/check.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		$path  = isset( $files['file']['tmp_name'] ) && is_string( $files['file']['tmp_name'] ) ? $files['file']['tmp_name'] : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			return new WP_Error( 'perfredir_csv_missing', __( 'Choose a CSV file to check.', 'performant-redirects' ), array( 'status' => 400 ) );
		}
		if ( filesize( $path ) > CsvPorter::MAX_BYTES ) {
			return self::refusal( 'perfredir_csv_too_big', 413 ); // Before reading it into memory.
		}
		$replace = (bool) $request['replace'];
		$result  = CsvPorter::check( (string) file_get_contents( $path ), $replace ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- An uploaded temp file.
		if ( is_wp_error( $result ) ) {
			return self::refusal( (string) $result->get_error_code(), 415, $result->get_error_message() );
		}
		if ( array() === $result['valid'] && 1 === ( $result['errors'][0]['line'] ?? 0 ) ) {
			return new WP_Error( 'perfredir_csv_header', $result['errors'][0]['reason'], array( 'status' => 400 ) );
		}

		return self::stage( $result, $replace );
	}

	/**
	 * POST /import/source/{source}: check another plugin's rules, read only.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check_source( WP_REST_Request $request ) {
		return self::check_slug( (string) $request['source'], (bool) $request['replace'] );
	}

	/**
	 * POST /import/redirection: the same as /import/source/redirection.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check_redirection( WP_REST_Request $request ) {
		return self::check_slug( 'redirection', (bool) $request['replace'] );
	}

	/**
	 * Checks one source and stages its valid rows.
	 *
	 * @param string $slug    The source's slug.
	 * @param bool   $replace Whether a duplicate replaces.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function check_slug( string $slug, bool $replace ) {
		$class = ImportSources::get( $slug );
		if ( null === $class ) {
			return new WP_Error( 'perfredir_unknown_source', ImportSources::unknown_message(), array( 'status' => 400 ) );
		}
		if ( ! $class::available() ) {
			return new WP_Error( 'perfredir_source_missing', $class::missing_message(), array( 'status' => 404 ) );
		}
		$result = $class::check( $replace );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 404 ) );
		}

		return self::stage( $result, $replace );
	}

	/**
	 * Keeps a report's valid rows for the batches and answers with the token.
	 *
	 * @param array<string, mixed> $result  The check's report: valid rows and errors.
	 * @param bool                 $replace Whether a duplicate replaces.
	 * @return WP_REST_Response
	 */
	private static function stage( array $result, bool $replace ): WP_REST_Response {
		$token = wp_generate_password( 20, false );
		set_transient(
			self::PREFIX . $token,
			array(
				'user'    => get_current_user_id(),
				'replace' => $replace,
				'rows'    => $result['valid'],
			),
			HOUR_IN_SECONDS
		);

		return new WP_REST_Response(
			array(
				'token'       => $token,
				'valid_count' => count( $result['valid'] ),
				'errors'      => $result['errors'],
			)
		);
	}

	/**
	 * POST /import: the next batch of the checked rows.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import( WP_REST_Request $request ) {
		$job = self::job( (string) $request['token'] );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$offset = (int) $request['offset'];
		$batch  = array_slice( $job['rows'], $offset, CsvPorter::BATCH );
		$result = CsvPorter::import( $batch, $job['replace'] );
		$next   = $offset + count( $batch );
		$done   = $next >= count( $job['rows'] );
		if ( $done ) {
			delete_transient( self::PREFIX . (string) $request['token'] );
		}

		return new WP_REST_Response(
			array(
				'imported'    => $result['added'] + $result['replaced'],
				'skipped'     => count( $result['errors'] ),
				'errors'      => $result['errors'],
				'next_offset' => $done ? null : $next,
			)
		);
	}

	/**
	 * DELETE /import/{token}: cancel.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		$job = self::job( (string) $request['token'] );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		delete_transient( self::PREFIX . (string) $request['token'] );

		return new WP_REST_Response( array( 'cancelled' => true ) );
	}

	/**
	 * GET /export. The body is sent as raw CSV by serve_csv().
	 *
	 * @return WP_REST_Response
	 */
	public static function export(): WP_REST_Response {
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$response = new WP_REST_Response( CsvPorter::export() );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( "redirects-{$host}-" . gmdate( 'Y-m-d' ) . '.csv' ) . '"' );

		return $response;
	}

	/**
	 * Send the export as plain text, not JSON.
	 *
	 * @param bool             $served  Whether the request was served already.
	 * @param WP_REST_Response $result  The result.
	 * @param WP_REST_Request  $request The request.
	 * @return bool
	 */
	public static function serve_csv( $served, $result, $request ) {
		if ( RestApi::NAMESPACE . '/export' === ltrim( $request->get_route(), '/' ) && is_string( $result->get_data() ) ) {
			echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV for download, not HTML.
			return true;
		}

		return $served;
	}

	/**
	 * The stored job for this user, or the 404.
	 *
	 * @param string $token The token.
	 * @return array{user: int, replace: bool, rows: array<int, array<string, mixed>>}|WP_Error
	 */
	private static function job( string $token ) {
		$job = get_transient( self::PREFIX . $token );
		if ( ! is_array( $job ) || get_current_user_id() !== (int) $job['user'] ) {
			return new WP_Error( 'perfredir_import_gone', __( 'That import has expired. Check the file again.', 'performant-redirects' ), array( 'status' => 404 ) );
		}

		/**
		 * Written by check() below.
		 *
		 * @var array{user: int, replace: bool, rows: array<int, array<string, mixed>>} $job
		 */
		return $job;
	}

	/**
	 * A refused file.
	 *
	 * @param string      $code    The error code.
	 * @param int         $fallback The status when the code is not a known one.
	 * @param string|null $message The message, if CsvPorter gave one.
	 * @return WP_Error
	 */
	private static function refusal( string $code, int $fallback, ?string $message = null ): WP_Error {
		$status = $fallback;
		$text   = $message ?? __( 'That file is over 2 MB. Split it into smaller files.', 'performant-redirects' );
		if ( 'perfredir_csv_too_big' === $code ) {
			$status = 413;
		} elseif ( 'perfredir_csv_not_text' === $code ) {
			$status = 415;
		}

		return new WP_Error( $code, $text, array( 'status' => $status ) );
	}
}
