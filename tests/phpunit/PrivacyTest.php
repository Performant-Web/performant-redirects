<?php
/**
 * Privacy: the privacy-policy suggestion text (SPEC §13).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Privacy;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

/**
 * Covers src/Privacy.php.
 */
class PrivacyTest extends WP_UnitTestCase {

	public function test_the_text_says_what_is_kept_and_for_how_long_without_reading_a_setting() {
		$text = Privacy::policy_text();

		$this->assertStringContainsString( 'without its query string', $text );
		$this->assertStringContainsString( 'no IP address, cookie, browser details or user', $text );
		$this->assertStringContainsString( '30 days by default', $text );
		$this->assertStringContainsString( 'can be cleared at any time', $text );
	}

	public function test_building_the_text_runs_no_query_on_every_admin_screen() {
		global $wpdb;
		update_option( 'perfredir_settings', array( 'retention' => 90 ), false );
		wp_cache_delete( 'perfredir_settings', 'options' ); // The option is not autoloaded, so a read would cost a query (SPEC §10).
		$before = $wpdb->num_queries;

		Privacy::policy_text();

		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_the_text_is_registered_on_admin_init_with_the_plugin_name() {
		global $wp_filter;
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$this->assertSame( 10, has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ) );
		set_current_screen( 'dashboard' );
		$saved = $wp_filter['admin_init'];
		remove_all_actions( 'admin_init' );
		Privacy::register();

		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook; only ours is attached.

		$wp_filter['admin_init'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put the other callbacks back.

		$ours = array_values(
			array_filter(
				WP_Privacy_Policy_Content::get_suggested_policy_text(),
				static fn ( $entry ) => 'Performant Redirects' === $entry['plugin_name']
			)
		);
		$this->assertNotEmpty( $ours );
		$this->assertStringContainsString( 'without its query string', end( $ours )['policy_text'] );
		set_current_screen( 'front' );
	}
}
