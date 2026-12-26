<?php
/**
 * Protected sources, loop and chain detection, the flatten and the live-page warning (SPEC §9 Guard, F1, F3).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Callers ask Guard before they save a rule. It only reads: it never writes except in flatten().
 * It works on all stored rules in memory, which is fine because it runs on save, never on a visitor's request.
 */
final class Guard {

	/**
	 * The most addresses followed after the source before a chain is "too long".
	 */
	public const MAX_STEPS = 10;

	/**
	 * Checks a rule the owner is about to save.
	 *
	 * @param array<string, mixed>                  $rule      source, target and kind, as typed.
	 * @param int|null                              $ignore_id A stored rule being replaced by this one.
	 * @param array<int, array<string, mixed>>|null $existing  Rules to check against instead of the stored ones (a bulk import keeps them in memory).
	 * @return array{status: string, chain: string[], message: string}
	 */
	public static function check( array $rule, ?int $ignore_id = null, ?array $existing = null ): array {
		$typed = isset( $rule['source'] ) ? trim( (string) $rule['source'] ) : '';
		$path  = Normalizer::path( $typed );
		$wild  = '/*' === substr( $path, -2 );
		if ( self::source_is_protected( $path, $wild ) ) {
			return self::result( 'protected', array( $path ), __( 'WordPress needs this address, so it cannot be redirected.', 'performant-redirects' ) );
		}
		$candidate = array(
			'id'     => 0,
			'source' => $path,
			'match'  => $wild ? 'wildcard' : 'exact',
			'target' => isset( $rule['target'] ) ? trim( (string) $rule['target'] ) : '',
			'kind'   => isset( $rule['kind'] ) ? (int) $rule['kind'] : 301,
		);
		$stored    = array_filter(
			null === $existing ? self::all_rules() : $existing,
			static function ( $row ) use ( $ignore_id ) {
				return null === $ignore_id || $row['id'] !== (int) $ignore_id;
			}
		);
		$rules     = array_merge( array_values( $stored ), array( $candidate ) );
		$run       = self::follow( $rules, $candidate );
		if ( 'ok' === $run['status'] ) {
			$before = self::rule_leading_to( $stored, $candidate );
			if ( null !== $before ) {
				$run['status'] = 'chain';
				$run['chain']  = array_merge( array( $before ), $run['chain'] );
			}
		}

		return self::result( $run['status'], $run['chain'], self::message( $run['status'], $run['chain'] ) );
	}

	/**
	 * Whether WordPress needs this path, so no rule may start there (Must never 2).
	 *
	 * @param string $path A path or a full URL on this site.
	 * @return bool
	 */
	public static function is_protected( string $path ): bool {
		$path = Normalizer::path( $path );

		return self::filtered( self::is_built_in_protected( $path ), $path );
	}

	/**
	 * The chain of every stored rule that has one, by rule id.
	 *
	 * @return array<int, string[]>
	 */
	public static function chains(): array {
		$rules  = self::all_rules();
		$chains = array();
		foreach ( $rules as $rule ) {
			$run = self::follow( $rules, $rule );
			if ( 'chain' === $run['status'] ) {
				$chains[ $rule['id'] ] = $run['chain'];
			}
		}

		return $chains;
	}

	/**
	 * Points a rule's target at the end of its chain.
	 *
	 * @param int $id The rule's id.
	 * @return true|WP_Error
	 */
	public static function flatten( int $id ) {
		$rules = self::all_rules();
		$rule  = null;
		foreach ( $rules as $row ) {
			if ( $row['id'] === $id ) {
				$rule = $row;
			}
		}
		if ( null === $rule ) {
			return new WP_Error( 'perfredir_not_found', __( 'That redirect no longer exists.', 'performant-redirects' ) );
		}
		$run = self::follow( $rules, $rule );
		if ( 'chain' !== $run['status'] ) {
			return 'ok' === $run['status'] ? true : new WP_Error( 'perfredir_cannot_flatten', self::message( $run['status'], $run['chain'] ) );
		}
		if ( null === $run['end'] || '' === $run['end'] ) {
			return true;
		}

		return RuleStore::update(
			$id,
			array(
				'source' => $rule['source'],
				'target' => $run['end'],
				'kind'   => $rule['kind'],
			)
		);
	}

	/**
	 * A warning when WordPress already serves a published page at this address (F1).
	 *
	 * @param string $source An exact source.
	 * @return string|null
	 */
	public static function live_page_warning( string $source ): ?string {
		$path = Normalizer::path( $source );
		if ( '/' === $path || false !== strpos( $path, '*' ) ) {
			return null;
		}
		$post_id = url_to_postid( home_url( $path ) );
		if ( ! $post_id ) {
			$page    = get_page_by_path( ltrim( $path, '/' ) );
			$post_id = $page ? $page->ID : 0;
		}
		if ( ! $post_id || 'publish' !== get_post_status( $post_id ) ) {
			return null;
		}

		return __( 'WordPress already has a page here, so this rule will not run. Trash or unpublish the page first, or redirect it in your page editor.', 'performant-redirects' );
	}

	/**
	 * Follows a rule's target through the rules until it ends, loops or runs too long.
	 *
	 * @param array<int, array<string, mixed>> $rules All rules, the candidate included.
	 * @param array<string, mixed>             $start The rule to follow from.
	 * @return array{status: string, chain: string[], end: string|null} end: the last followed rule's target.
	 */
	private static function follow( array $rules, array $start ): array {
		$chain = array( $start['source'] );
		$seen  = array( $start['id'] );
		$rule  = $start;
		$end   = null;
		// A chain is two redirects in a row. An off-site target counts; a 410 is an answer, not a redirect.
		$redirected_again = false;
		for ( $step = 1; $step <= self::MAX_STEPS; $step++ ) {
			$path = self::target_path( $rule );
			if ( null === $path ) {
				break;
			}
			$chain[] = $path;
			$hit     = Matcher::pick( $rules, $path );
			if ( null === $hit ) {
				break;
			}
			$rule = $hit['rule'];
			if ( in_array( $rule['id'], $seen, true ) ) {
				return array(
					'status' => 'loop',
					'chain'  => $chain,
					'end'    => null,
				);
			}
			$seen[]           = $rule['id'];
			$end              = 410 === $rule['kind'] ? null : $rule['target'];
			$redirected_again = $redirected_again || null !== $end;
			if ( self::MAX_STEPS === $step ) {
				return array(
					'status' => 'too_long',
					'chain'  => $chain,
					'end'    => null,
				);
			}
		}

		return array(
			'status' => $redirected_again ? 'chain' : 'ok',
			'chain'  => $chain,
			'end'    => $end,
		);
	}

	/**
	 * The path a rule sends to, or null when it goes off the site or is a 410.
	 *
	 * A wildcard target is followed with its prefix: "/new/*" gives "/new".
	 *
	 * @param array<string, mixed> $rule A rule row.
	 * @return string|null
	 */
	private static function target_path( array $rule ): ?string {
		$target = (string) $rule['target'];
		if ( 410 === $rule['kind'] || '' === $target || Normalizer::is_other_host( $target ) ) {
			return null;
		}
		$path = Normalizer::path( $target );
		$star = strpos( $path, '*' );
		if ( false !== $star ) {
			$path = rtrim( substr( $path, 0, $star ), '/' );
		}

		return '' === $path ? '/' : $path;
	}

	/**
	 * The source of a stored rule whose target is an address the candidate would catch, if any.
	 *
	 * @param array<int, array<string, mixed>> $stored    Stored rules.
	 * @param array<string, mixed>             $candidate The rule being checked.
	 * @return string|null
	 */
	private static function rule_leading_to( array $stored, array $candidate ): ?string {
		foreach ( $stored as $rule ) {
			$path = self::target_path( $rule );
			if ( null !== $path && null !== Matcher::pick( array( $candidate ), $path ) ) {
				return $rule['source'];
			}
		}

		return null;
	}

	/**
	 * Whether a typed source, or the folder a wildcard covers, holds a protected path.
	 *
	 * @param string $path     The normalised source.
	 * @param bool   $wildcard Whether it ends in "/*".
	 * @return bool
	 */
	private static function source_is_protected( string $path, bool $wildcard ): bool {
		if ( ! $wildcard ) {
			return self::is_protected( $path );
		}
		$prefix = Matcher::wildcard_prefix( $path );
		if ( '/' === $prefix || self::covers_a_subtree_root( $prefix ) ) {
			return true;
		}
		// A wildcard is refused on save only when its folder covers a WordPress root. The front page is not
		// a folder here: "/welcome/*" is allowed because RequestHandler refuses "/welcome" at run time.
		// A path a filter adds under a wildcard (e.g. "/shop/cart" under "/shop/*") is protected at run time
		// by RequestHandler, not refused here: the filter only sees the folder.
		return self::filtered( self::in_subtree( $prefix ), $prefix );
	}

	/**
	 * Whether a wildcard's folder is, or contains, one of the WordPress subtree roots.
	 *
	 * @param string $prefix The folder a wildcard covers, e.g. "/wp".
	 * @return bool
	 */
	private static function covers_a_subtree_root( string $prefix ): bool {
		foreach ( self::subtree_roots() as $root ) {
			if ( $root === $prefix || 0 === strpos( $root, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether WordPress needs the path itself, or it sits under a WordPress subtree root (SPEC §6 rule 2).
	 *
	 * @param string $path A normalised path.
	 * @return bool
	 */
	private static function is_built_in_protected( string $path ): bool {
		return in_array( $path, self::exact_paths(), true ) || self::in_subtree( $path );
	}

	/**
	 * Whether a path is a WordPress subtree root or sits under one.
	 *
	 * @param string $path A normalised path.
	 * @return bool
	 */
	private static function in_subtree( string $path ): bool {
		foreach ( self::subtree_roots() as $root ) {
			if ( $path === $root || 0 === strpos( $path, $root . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The paths WordPress needs by themselves: the home address and the static front page's own path.
	 * The front page is exact, not its subtree: a child page of it can still be redirected.
	 *
	 * @return string[]
	 */
	private static function exact_paths(): array {
		$paths = array( '/' );
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 ) {
			// Not get_permalink(): WordPress answers the home address for the front page.
			$uri = get_page_uri( (int) get_option( 'page_on_front' ) );
			if ( $uri ) {
				$paths[] = Normalizer::path( '/' . $uri );
			}
		}

		return $paths;
	}

	/**
	 * The WordPress paths that stand for themselves and everything under them.
	 *
	 * @return string[]
	 */
	private static function subtree_roots(): array {
		return array( '/wp-admin', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php', '/' . trim( rest_get_url_prefix(), '/' ) );
	}

	/**
	 * Lets a site add a protected path (SPEC §9).
	 *
	 * @param bool   $is_protected Whether the path is protected.
	 * @param string $path      The normalised path.
	 * @return bool
	 */
	private static function filtered( bool $is_protected, string $path ): bool {
		return (bool) apply_filters( 'perfredir_is_protected_path', $is_protected, $path );
	}

	/**
	 * Every stored rule.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all_rules(): array {
		$all  = array();
		$page = 1;
		do {
			$list = RuleStore::list( $page, 1000 );
			if ( is_wp_error( $list ) ) {
				return array();
			}
			$all  = array_merge( $all, $list['rows'] );
			$full = 1000 === count( $list['rows'] );
			++$page;
		} while ( $full );

		return $all;
	}

	/**
	 * The words for a status.
	 *
	 * @param string   $status A check status.
	 * @param string[] $chain  The addresses followed.
	 * @return string
	 */
	private static function message( string $status, array $chain ): string {
		$arrows = implode( ' → ', $chain );
		switch ( $status ) {
			case 'loop':
				/* translators: %s: addresses joined by arrows. */
				return sprintf( __( 'This would loop: %s', 'performant-redirects' ), $arrows );
			case 'chain':
				/* translators: %s: addresses joined by arrows. */
				return sprintf( __( 'Chain: %s', 'performant-redirects' ), $arrows );
			case 'too_long':
				return __( 'Too long to follow', 'performant-redirects' );
			default:
				return '';
		}
	}

	/**
	 * The shape check() returns.
	 *
	 * @param string   $status  The status.
	 * @param string[] $chain   The chain.
	 * @param string   $message The message.
	 * @return array{status: string, chain: string[], message: string}
	 */
	private static function result( string $status, array $chain, string $message ): array {
		return array(
			'status'  => $status,
			'chain'   => $chain,
			'message' => $message,
		);
	}
}
