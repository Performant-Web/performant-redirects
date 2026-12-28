<?php
/**
 * Test-only fixture for tests/e2e/org/admin-visual.spec.ts: makes the site right-to-left without a
 * language pack (the dev image ships none). tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins for the right-to-left
 * screenshots and removes it afterwards. is_rtl() reads the text direction of $GLOBALS['wp_locale'],
 * which exists before init, so the flip on init reaches every admin request.
 *
 * @package Performant\Redirects
 */

add_action(
	'init',
	static function () {
		if ( isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	}
);
