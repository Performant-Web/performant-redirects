<?php
/**
 * A small stand-in for WP-CLI, so Cli can be called from PHPUnit and analysed by PHPStan.
 *
 * @package Performant\Redirects
 */

// phpcs:disable

namespace Performant\Redirects\Tests {
	/**
	 * Thrown where WP-CLI would exit.
	 */
	class CliExit extends \RuntimeException {
	}

	/**
	 * A progress bar that counts its ticks.
	 */
	class CliBar {
		public $ticks = 0;
		public function tick() {
			++$this->ticks;
		}
		public function finish() {
		}
	}
}

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $messages = array();
			public static $bars     = array();
			public static $tables   = array();
			public static $out      = '';
			public static function reset() {
				self::$messages = array();
				self::$bars     = array();
				self::$tables   = array();
				self::$out      = '';
			}
			public static function add_command( $name, $callable ) {
			}
			public static function log( $m ) {
				self::$messages[] = array( 'log', $m );
			}
			public static function success( $m ) {
				self::$messages[] = array( 'success', $m );
			}
			public static function warning( $m ) {
				self::$messages[] = array( 'warning', $m );
			}
			public static function out( $m ) {
				self::$out .= $m;
			}
			public static function confirm( $q, $assoc = array() ) {
				if ( empty( $assoc['yes'] ) ) {
					throw new \Performant\Redirects\Tests\CliExit( 'aborted', 1 );
				}
			}
			public static function error( $m ) {
				self::$messages[] = array( 'error', $m );
				throw new \Performant\Redirects\Tests\CliExit( (string) $m, 1 );
			}
			public static function halt( $code ) {
				throw new \Performant\Redirects\Tests\CliExit( 'halt', (int) $code );
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			\WP_CLI::$tables[] = array( $format, array_values( (array) $items ), $fields );
		}
		function make_progress_bar( $label, $count ) {
			$bar                 = new \Performant\Redirects\Tests\CliBar();
			\WP_CLI::$bars[] = $bar;
			return $bar;
		}
	}
}
