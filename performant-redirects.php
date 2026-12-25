<?php
/**
 * Plugin Name:       Performant Redirects
 * Description:       Send one address to another, and see the 404s visitors hit. Adds no database query to a page that loads normally.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-redirects
 *
 * @package Performant\Redirects
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFREDIR_VERSION', '0.1.0' );
define( 'PERFREDIR_FILE', __FILE__ );
define( 'PERFREDIR_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\Redirects\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\Redirects\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\Redirects\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\Redirects\Plugin::class, 'boot' ) );

register_activation_hook( __FILE__, array( Performant\Redirects\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\Redirects\Lifecycle::class, 'deactivate' ) );
