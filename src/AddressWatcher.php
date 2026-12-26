<?php
/**
 * The automatic redirect when a published post's address changes (SPEC F12, §9 component 19).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Post;

/**
 * Remembers a post's address before a save and, after it, adds a 301 from the old address to the new one.
 * Registered only on admin, REST, WP-CLI and cron requests, never on another front-end request (SPEC §10).
 */
final class AddressWatcher {

	/**
	 * The option holding the changes that made no rule, newest first, for the Rules screen (autoload no).
	 */
	public const SKIPPED_OPTION = 'perfredir_skipped_changes';

	/**
	 * Most entries kept in the skipped list.
	 */
	public const MAX_SKIPPED = 20;

	/**
	 * Old paths by post id, recorded before the first save in this request.
	 *
	 * @var array<int, string>
	 */
	private static array $old = array();

	/**
	 * The rule this request made for a post, by post id, so a second change moves it rather than chaining.
	 *
	 * @var array<int, int>
	 */
	private static array $made = array();

	/**
	 * Test-only seam: whether this is a WP-CLI run (the WP_CLI constant cannot be undefined in a test). Null reads the constant.
	 *
	 * @var bool|null
	 */
	public static $is_cli = null;

	/**
	 * Hook the two callbacks where a post can be saved.
	 */
	public static function register(): void {
		if ( ! self::is_saving_context() ) {
			return;
		}
		add_action( 'pre_post_update', array( self::class, 'remember' ), 10, 1 );
		add_action( 'post_updated', array( self::class, 'compare' ), 10, 3 );
	}

	/**
	 * Admin, REST, WP-CLI or cron: the requests that save posts. The front end never pays for the watcher.
	 */
	public static function is_saving_context(): bool {
		return is_admin() || wp_doing_cron() || ( null === self::$is_cli ? ( defined( 'WP_CLI' ) && WP_CLI ) : self::$is_cli ) || self::is_rest_request();
	}

	/**
	 * Whether the request is for the REST API, read from the address, as `rest_api_loaded` has not run yet.
	 */
	private static function is_rest_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only whether the parameter is there; plain permalinks put the route in it.
		if ( isset( $_GET['rest_route'] ) ) {
			return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' === $uri ) {
			return false;
		}
		$prefix = '/' . trim( rest_get_url_prefix(), '/' );
		$path   = Normalizer::path( $uri );

		return $path === $prefix || 0 === strpos( $path, $prefix . '/' );
	}

	/**
	 * Before a save: the post's address as it is now.
	 *
	 * @param int $post_id The post being saved.
	 */
	public static function remember( $post_id ): void {
		$post_id = (int) $post_id;
		if ( isset( self::$old[ $post_id ] ) || ! self::enabled() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && self::is_watched( $post ) ) {
			self::$old[ $post_id ] = self::path_of( $post );
		}
	}

	/**
	 * After a save: add the rule when the address changed. Never stops the save.
	 *
	 * @param int     $post_id The post saved.
	 * @param WP_Post $after   The post as saved.
	 * @param WP_Post $before  The post as it was.
	 */
	public static function compare( $post_id, $after, $before ): void {
		$post_id = (int) $post_id;
		if ( ! isset( self::$old[ $post_id ] ) || ! self::is_watched( $after ) ) {
			return;
		}
		$from = self::$old[ $post_id ];
		$to   = self::path_of( $after );
		if ( $from === $to ) {
			// The front page keeps the home address whatever its slug, so a slug change there is reported, not redirected.
			if ( self::is_front_page( $post_id ) && ( $before->post_name !== $after->post_name || $before->post_parent !== $after->post_parent ) ) {
				self::skip( 'front_page', $from, $to );
			}
			return;
		}
		$reason = self::refusal( $from, $post_id );
		if ( null === $reason ) {
			$reason = self::add_rule( $post_id, $from, $to );
		}
		if ( null !== $reason ) {
			self::skip( $reason, $from, $to );
		}
	}

	/**
	 * The reason the old address may not be redirected at all, or null.
	 *
	 * @param string $from     The old path.
	 * @param int    $post_id The post.
	 */
	private static function refusal( string $from, int $post_id ): ?string {
		if ( '/' === $from || self::is_front_page( $post_id ) ) {
			return 'front_page';
		}

		return Guard::is_protected( $from ) ? 'protected' : null;
	}

	/**
	 * Remove what the change makes stale, check the new rule and insert it: one read, at most one delete, one insert.
	 *
	 * @param int    $post_id The post.
	 * @param string $from     The old path.
	 * @param string $to     The new path.
	 * @return string|null Why no rule was made, or null; an existing rule at the old address is no reason.
	 */
	private static function add_rule( int $post_id, string $from, string $to ): ?string {
		$input = array(
			'source' => $from,
			'target' => $to,
			'kind'   => 301,
		);
		$row   = RuleStore::validate( $input, true );
		if ( is_wp_error( $row ) ) {
			return 'invalid';
		}
		$rules = RuleStore::all( true );
		$stale = self::stale_ids( (array) $rules, $post_id, $to );
		$kept  = array_values(
			array_filter(
				(array) $rules,
				static function ( $rule ) use ( $stale ) {
					return ! in_array( (int) $rule['id'], $stale, true );
				}
			)
		);
		foreach ( $kept as $rule ) {
			if ( $rule['lookup_key'] === $row['lookup_key'] ) {
				return null;
			}
		}
		if ( count( $kept ) >= RuleStore::cap() ) {
			return 'cap';
		}
		$check = Guard::check( $input, null, new RuleIndex( $kept ) );
		if ( in_array( $check['status'], array( 'protected', 'loop', 'too_long' ), true ) ) {
			return 'protected' === $check['status'] ? 'protected' : 'loop';
		}

		return self::store( $post_id, $row, $stale );
	}

	/**
	 * The automatic rules this change replaces: one this request already made for the post, and one starting at the new address.
	 *
	 * @param array<int, array<string, mixed>> $rules   Every stored rule.
	 * @param int                              $post_id The post.
	 * @param string                           $to     The new path.
	 * @return int[]
	 */
	private static function stale_ids( array $rules, int $post_id, string $to ): array {
		$ids = isset( self::$made[ $post_id ] ) ? array( self::$made[ $post_id ] ) : array();
		$key = Matcher::key( 'exact', $to );
		foreach ( $rules as $rule ) {
			if ( $key === $rule['lookup_key'] && 'auto' === ( $rule['origin'] ?? '' ) ) {
				$ids[] = (int) $rule['id'];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Delete the stale automatic rules and insert the new one.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $row     The checked columns.
	 * @param int[]                $stale   Automatic rules to delete first.
	 * @return string|null Null when the rule was added.
	 */
	private static function store( int $post_id, array $row, array $stale ): ?string {
		RuleStore::delete_automatic( $stale );
		$id = RuleStore::insert( $row, 'auto' );
		if ( is_wp_error( $id ) ) {
			return 'error';
		}
		self::$made[ $post_id ] = $id;
		$rule                   = array(
			'id'     => $id,
			'source' => $row['source'],
			'target' => $row['target'],
			'kind'   => $row['kind'],
			'origin' => 'auto',
		);

		/**
		 * Fires after the watcher adds a rule because a post's address changed.
		 *
		 * @param array $rule id, source, target, kind and origin.
		 */
		do_action( 'perfredir_auto_rule_added', $rule );

		return null;
	}

	/**
	 * The changes that were not redirected, newest first, until the owner dismisses them.
	 *
	 * @return array<int, array{reason: string, old: string, new: string, time: int}>
	 */
	public static function skipped(): array {
		$list = get_option( self::SKIPPED_OPTION, array() );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/**
	 * Dismiss the Rules tab's not-redirected notice (its button, and DELETE /rules/skipped).
	 */
	public static function clear_skipped(): void {
		delete_option( self::SKIPPED_OPTION );
	}

	/**
	 * Keep the change that made no rule, for the Rules screen.
	 *
	 * @param string $reason Why: front_page, protected, loop, cap, invalid or error.
	 * @param string $from    The old path.
	 * @param string $to    The new path.
	 */
	private static function skip( string $reason, string $from, string $to ): void {
		$list = get_option( self::SKIPPED_OPTION, array() );
		$list = is_array( $list ) ? $list : array();
		array_unshift(
			$list,
			array(
				'reason' => $reason,
				'old'    => $from,
				'new'    => $to,
				'time'   => time(),
			)
		);
		update_option( self::SKIPPED_OPTION, array_slice( $list, 0, self::MAX_SKIPPED ), false );
	}

	/**
	 * Whether the post is the page shown as the site's front page.
	 *
	 * @param int $post_id The post.
	 */
	private static function is_front_page( int $post_id ): bool {
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id;
	}

	/**
	 * Whether the setting is on.
	 */
	private static function enabled(): bool {
		$settings = get_option( 'perfredir_settings', array() );

		return is_array( $settings ) && ! empty( $settings['redirect_on_change'] );
	}

	/**
	 * Published, viewable, not password-protected, and not turned off by the filter.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function is_watched( WP_Post $post ): bool {
		$watch = 'publish' === $post->post_status && '' === $post->post_password && is_post_type_viewable( $post->post_type );

		/**
		 * Whether the watcher adds a redirect when this post's address changes.
		 *
		 * @param bool    $watch Whether it does.
		 * @param WP_Post $post  The post.
		 */
		return (bool) apply_filters( 'perfredir_watch_post', $watch, $post );
	}

	/**
	 * The path of a post's address, in the form rules store.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function path_of( WP_Post $post ): string {
		return Normalizer::path( (string) get_permalink( $post ) );
	}

	/**
	 * Test-only: forget what this request recorded.
	 */
	public static function reset(): void {
		self::$old  = array();
		self::$made = array();
	}
}
