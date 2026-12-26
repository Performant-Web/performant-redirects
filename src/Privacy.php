<?php
/**
 * The privacy-policy suggestion text (SPEC §13, CORE C13).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

/**
 * Says what the 404 log holds, for how long and how to clear it. No exporter or eraser: an address
 * cannot be tied to a person (SPEC §13).
 */
final class Privacy {

	/**
	 * Offer the text on the Privacy Policy guide. Admin only.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * The admin_init callback.
	 */
	public static function add_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Performant Redirects', 'performant-redirects' ), self::policy_text() );
		}
	}

	/**
	 * The suggested text, with the retention the owner chose.
	 */
	public static function policy_text(): string {
		$days = max( 1, (int) NotFoundLog::settings()['retention'] );

		$text = __( 'This site keeps a log of addresses visitors asked for that do not exist (404 errors): the address without its query string, the host of the site that linked to it, how many times, and when first and last. It stores no IP address, cookie, browser details or user.', 'performant-redirects' );
		/* translators: %s: number of days the 404 log keeps an entry. */
		$kept = _n( 'Entries are deleted after %s day and can be cleared at any time.', 'Entries are deleted after %s days and can be cleared at any time.', $days, 'performant-redirects' );

		return '<p>' . esc_html( $text . ' ' . sprintf( $kept, number_format_i18n( $days ) ) ) . '</p>';
	}
}
