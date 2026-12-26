<?php
/**
 * Other redirect plugins and the pre-filled add address (SPEC §9 Companions, F9).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Finds other redirect plugins from symbols in their own code, and reads the pre-fill values.
 * No database read, no outside request. Only called from our own screen.
 *
 * Left out because their redirect module cannot be told from code or a documented constant:
 * WP 301 Redirects, 404 to 301, Rank Math's Redirections module, SEOPress Pro's redirections,
 * All in One SEO's redirects add-on and Yoast SEO Premium (WPSEO_PREMIUM_VERSION is defined
 * whether or not its redirect module is on). Each is switched on in a setting we would have to read.
 */
final class Companions {

	public const MAX_SOURCE = 1000;
	public const MAX_TARGET = 2000;

	/**
	 * Name => array( 'class' | 'constant' => symbol ).
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const KNOWN = array(
		// Unverified in the sandbox: checked by the release gate's conflict suite (QUALITY §9).
		'Redirection'           => array( 'constant', 'REDIRECTION_VERSION' ),
		// Unverified in the sandbox: checked by the release gate's conflict suite (QUALITY §9).
		'Safe Redirect Manager' => array( 'class', 'SRM_Safe_Redirect_Manager' ),
		// Unverified in the sandbox: checked by the release gate's conflict suite (QUALITY §9).
		'Simple 301 Redirects'  => array( 'class', 'Simple301Redirects' ),
	);

	/**
	 * Tests replace the symbol list with this one.
	 *
	 * @var array<string, array{0: string, 1: string}>|null
	 */
	public static ?array $known_override = null;

	/**
	 * Names of the other redirect plugins that are active.
	 *
	 * @return string[]
	 */
	public static function others(): array {
		$names = array();
		foreach ( self::$known_override ?? self::KNOWN as $name => $symbol ) {
			if ( 'class' === $symbol[0] ? class_exists( $symbol[1], false ) : defined( $symbol[1] ) ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * The one line for the top of our screen; empty when no other plugin redirects.
	 */
	public static function notice(): string {
		$names = self::others();
		if ( array() === $names ) {
			return '';
		}

		return sprintf(
			/* translators: %s: names of the other redirect plugins. */
			__( 'Another plugin also redirects on this site (%s). When both have a rule for the same address, the one that runs first wins.', 'performant-redirects' ),
			implode( ', ', $names )
		);
	}

	/**
	 * The pre-fill values from the address. Nothing is saved.
	 *
	 * @return array{source: string, target: string}
	 */
	public static function prefill(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A GET that pre-fills a form and changes nothing.
		$source = isset( $_GET['add_source'] ) && is_string( $_GET['add_source'] ) ? sanitize_text_field( wp_unslash( $_GET['add_source'] ) ) : '';
		$target = isset( $_GET['add_target'] ) && is_string( $_GET['add_target'] ) ? sanitize_text_field( wp_unslash( $_GET['add_target'] ) ) : '';
		// phpcs:enable

		return array(
			'source' => mb_substr( $source, 0, self::MAX_SOURCE ),
			'target' => mb_substr( $target, 0, self::MAX_TARGET ),
		);
	}
}
