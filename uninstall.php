<?php
/**
 * Uninstall: removes both tables, the options, the transients and the scheduled events on every site,
 * except where the owner ticked "keep data" (SPEC §14). The list lives in Lifecycle (CORE C12).
 *
 * @package Performant\Redirects
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never ran where its requirements are not met; the code below would not run there either.
if ( ! Performant\Redirects\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\Redirects\Autoloader::register( __DIR__ . '/src' );

Performant\Redirects\Lifecycle::uninstall();
