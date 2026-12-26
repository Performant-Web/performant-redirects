<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\Redirects
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-redirects/performant-redirects.php' );

require_once __DIR__ . '/phpunit/WpCliStub.php';
