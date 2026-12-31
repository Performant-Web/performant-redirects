<?php
/**
 * Applies a rule when WordPress would answer 404 (SPEC §9 RequestHandler, P1, F1, F7).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * The only code that runs on the front end. It returns before any query unless the request is a 404.
 */
final class RequestHandler {

	/**
	 * Ends the request after a redirect. Tests replace it so they can read the status and Location.
	 *
	 * @var callable|null
	 */
	public static $terminator = null;

	/**
	 * Whether a rule matched this request (a 410 does not exit), so the log leaves it alone.
	 *
	 * @var bool
	 */
	public static bool $rule_applied = false;

	/**
	 * Hook the one front-end callback.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'handle' ), 5 );
		add_action( 'template_redirect', array( NotFoundLog::class, 'handle' ), 11 );
	}

	/**
	 * Whether this request may be touched at all.
	 */
	public static function applies(): bool {
		if ( defined( 'PERFORMANT_REDIRECTS_DISABLE' ) && PERFORMANT_REDIRECTS_DISABLE ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		return is_404();
	}

	/**
	 * Find and apply the one rule for this request.
	 */
	public static function handle(): void {
		self::$rule_applied = false;
		if ( ! self::applies() ) {
			return;
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalised and never output.
		$split = Normalizer::split( $uri );
		$path  = $split['path'];
		if ( Guard::is_protected( $path ) ) {
			return;
		}
		// The request's pairs only choose a rule; they are never stored (Must never 7).
		$pairs    = QueryKey::request_pairs( $split['query'] );
		$path_key = array() === $pairs ? null : Matcher::path_key( $path );
		$found    = Matcher::pick( RuleStore::find( Matcher::keys( $path ), $path_key ), $path, $pairs );
		$captures = null;
		if ( null === $found ) {
			// Only after the lookup missed, in id order (F13).
			$hit = Pattern::first_match( PatternList::rows(), $path );
			if ( null === $hit ) {
				return;
			}
			$found    = array(
				'rule'      => $hit['rule'],
				'remainder' => '',
			);
			$captures = $hit['captures'];
		}
		$rule               = $found['rule'];
		self::$rule_applied = true;
		HitCounter::count( $rule );

		/**
		 * Fires when a rule is applied. No personal data is passed.
		 *
		 * @param array  $rule The rule.
		 * @param string $path The normalised request path.
		 */
		do_action( 'perfredir_rule_matched', $rule, $path );

		if ( 410 === (int) $rule['kind'] ) {
			self::gone();
			return;
		}
		// A query rule sends the target's own query only: the request's pairs are not carried (SPEC F11).
		$carried = 'query' === $rule['match'] ? '' : $split['query'];
		$to      = null === $captures
			? Target::build( (string) $rule['target'], $found['remainder'], $carried )
			: Target::build_pattern( (string) $rule['target'], $captures, $carried );
		wp_redirect( $to, (int) $rule['kind'], 'Performant Redirects' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The owner typed the target; the request never chooses it.
		self::end();
	}

	/**
	 * Send 410 and let the theme render its not-found page; keep the 410 if the theme resets it.
	 */
	private static function gone(): void {
		status_header( 410 );
		add_filter(
			'status_header',
			static function ( $header, $code ) {
				return 404 === (int) $code ? (string) preg_replace( '#\d{3}[^"]*$#', '410 Gone', (string) $header ) : $header;
			},
			99,
			2
		);
	}

	/**
	 * Stop, unless a test asked to carry on.
	 */
	private static function end(): void {
		if ( is_callable( self::$terminator ) ) {
			call_user_func( self::$terminator );
			return;
		}
		exit;
	}
}
