<?php
/**
 * The 404 log: one row per address, written with one upsert (SPEC §9 NotFoundLog, F4, F5, P7).
 *
 * @package Performant\Redirects
 */

// Every query here writes our own table, whose name comes from Lifecycle, never from a request.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

namespace Performant\Redirects;

/**
 * Counts addresses that answered 404 and no rule or WordPress guess redirected.
 * It stores the path, the referrer's host, a count and two times; nothing else.
 */
final class NotFoundLog {

	/**
	 * The most addresses the log holds (SPEC §8 F5). Not a setting in v0.1.
	 */
	public const MAX_ROWS = 2000;

	/**
	 * Longest stored address.
	 */
	public const ADDRESS_LENGTH = 255;

	/**
	 * Longest stored referrer host.
	 */
	private const HOST_LENGTH = 191;

	/**
	 * Hook name of the daily clean-up (the job is LogPruner's).
	 */
	private const PRUNE_EVENT = 'perfredir_prune';

	/*
	 * Upsert statements, as fixed text. Arguments: table, key, address, [host], first and last seen, table,
	 * key, table, row cap, last seen, [host]. A new row needs room under the cap; an old one always counts up.
	 */
	private const RECORD_HOST    = 'INSERT INTO %i (address_key, address, referrer_host, hits, first_seen, last_seen)
		SELECT %s, %s, %s, 1, %s, %s FROM DUAL
		WHERE EXISTS (SELECT 1 FROM %i WHERE address_key = %s)
		OR (SELECT COUNT(*) FROM %i) < %d
		ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = %s, referrer_host = COALESCE(%s, referrer_host)';
	private const RECORD_NO_HOST = 'INSERT INTO %i (address_key, address, referrer_host, hits, first_seen, last_seen)
		SELECT %s, %s, NULL, 1, %s, %s FROM DUAL
		WHERE EXISTS (SELECT 1 FROM %i WHERE address_key = %s)
		OR (SELECT COUNT(*) FROM %i) < %d
		ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = %s, referrer_host = COALESCE(NULL, referrer_host)';

	/**
	 * Test-only seam: a lower cap. Null means MAX_ROWS.
	 *
	 * @var int|null
	 */
	public static $cap_override = null;

	/**
	 * The settings the log reads, with defaults for what the Settings tab has not saved.
	 *
	 * @return array{retention: int, ignored_extensions: string[], ignored_paths: string[]}
	 */
	public static function settings(): array {
		$defaults = array(
			'retention'          => 30,
			'ignored_extensions' => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'js', 'mjs', 'map', 'css', 'woff', 'woff2', 'ttf', 'otf', 'eot' ),
			'ignored_paths'      => array( '/favicon.ico', '/robots.txt', '/apple-touch-icon*' ),
		);
		$saved    = get_option( 'perfredir_settings', array() );
		/**
		 * Saved settings may be partial; defaults fill the gaps.
		 *
		 * @var array{retention: int, ignored_extensions: string[], ignored_paths: string[]} $merged
		 */
		$merged = is_array( $saved ) ? array_merge( $defaults, $saved ) : $defaults;
		return $merged;
	}

	/**
	 * The template_redirect callback (priority 11, after WordPress's own guesses at 10).
	 */
	public static function handle(): void {
		if ( ! RequestHandler::applies() || RequestHandler::$rule_applied ) {
			return;
		}

		/**
		 * Switch the 404 log off.
		 *
		 * @param bool $enabled Whether to log. Default true.
		 */
		if ( ! apply_filters( 'perfredir_log_enabled', true ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalised, stored through prepare(), never output.
		$path = Normalizer::path( $uri );
		if ( '' === $path || Guard::is_protected( $path ) || self::is_ignored( $path ) ) {
			return;
		}
		self::record( $path, self::referrer_host() );
	}

	/**
	 * Whether the ignore list (or a filter) says this path is not worth logging.
	 *
	 * @param string $path A normalised path.
	 */
	public static function is_ignored( string $path ): bool {
		$settings = self::settings();
		$ignored  = false;
		$ext      = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( '' !== $ext && in_array( $ext, array_map( 'strtolower', (array) $settings['ignored_extensions'] ), true ) ) {
			$ignored = true;
		}
		foreach ( (array) $settings['ignored_paths'] as $pattern ) {
			$pattern = (string) $pattern;
			$star    = '*' === substr( $pattern, -1 );
			$base    = $star ? substr( $pattern, 0, -1 ) : $pattern;
			if ( $star ? 0 === strpos( $path, $base ) : $path === $base ) {
				$ignored = true;
			}
		}

		/**
		 * Ignore a path in the 404 log.
		 *
		 * @param bool   $ignored Whether the path is ignored.
		 * @param string $path    The normalised request path.
		 */
		return (bool) apply_filters( 'perfredir_ignore_path', $ignored, $path );
	}

	/**
	 * The host of the referrer, or null when there is none or it is not a URL.
	 */
	private static function referrer_host(): ?string {
		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the host is kept, stored through prepare().
		$host     = '' === $referrer ? null : wp_parse_url( $referrer, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}
		return mb_substr( $host, 0, self::HOST_LENGTH );
	}

	/**
	 * Whether a stored address is cut: one of exactly the stored length may be the start of a longer one.
	 *
	 * @param string $address A stored address.
	 */
	public static function is_cut( string $address ): bool {
		return mb_strlen( $address ) >= self::ADDRESS_LENGTH;
	}

	/**
	 * Whether a log row holds a cut address.
	 *
	 * @param int $id A log row id.
	 */
	public static function row_is_cut( int $id ): bool {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();
		$address         = $wpdb->get_var( $wpdb->prepare( 'SELECT address FROM %i WHERE id = %d', $table, $id ) );
		return is_string( $address ) && self::is_cut( $address );
	}

	/**
	 * Count one hit on an address with a single statement.
	 *
	 * The row is inserted only when the address exists already or the log has room, so on a full
	 * log existing rows still count up and no new row is added. A request without a referrer
	 * leaves the stored host as it was.
	 *
	 * @param string      $path A normalised path.
	 * @param string|null $host The referrer host, if any.
	 * @return int 1 when a row was added, 2 when one counted up, 0 when nothing was written.
	 */
	public static function record( string $path, ?string $host ): int {
		global $wpdb;
		list( , $table ) = Lifecycle::table_names();

		$cap     = null === self::$cap_override ? self::MAX_ROWS : self::$cap_override;
		$key     = sha1( $path );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$address = mb_substr( $path, 0, self::ADDRESS_LENGTH );

		// The host is NULL when the request had no referrer: a separate statement, so NULL is never a string.
		if ( null === $host ) {
			$sql = $wpdb->prepare( self::RECORD_NO_HOST, $table, $key, $address, $now, $now, $table, $key, $table, $cap, $now );
		} else {
			$sql = $wpdb->prepare( self::RECORD_HOST, $table, $key, $address, $host, $now, $now, $table, $key, $table, $cap, $now, $host );
		}

		$suppress = $wpdb->suppress_errors( true ); // A missing table writes nothing, silently.
		$written  = $wpdb->query( $sql );
		$wpdb->suppress_errors( $suppress );

		$written = is_int( $written ) ? $written : 0;
		if ( 1 === $written && ! wp_next_scheduled( self::PRUNE_EVENT ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PRUNE_EVENT );
		}
		return $written;
	}
}
