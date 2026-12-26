<?php
/**
 * Lets a test run a handler that ends with wp_safe_redirect() and exit, without reaching exit.
 *
 * @package Performant\Redirects
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

namespace Performant\Redirects\Tests;

/**
 * The wp_redirect filter throws, so the handler stops where exit would.
 */
trait CatchesRedirect {

	/**
	 * Run a callable and return the Location it redirected to.
	 *
	 * @param callable $run The handler call.
	 * @return string
	 * @throws \RuntimeException Anything the handler throws that is not the redirect.
	 */
	private function redirect_location( callable $run ): string {
		$thrower = static function ( $location ) {
			throw new \RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_redirect', $thrower );
		try {
			$run();
		} catch ( \RuntimeException $e ) {
			if ( 0 === strpos( $e->getMessage(), 'redirect:' ) ) {
				return substr( $e->getMessage(), 9 );
			}
			throw $e;
		} finally {
			remove_filter( 'wp_redirect', $thrower );
		}
		$this->fail( 'Expected a redirect.' );
	}
}
