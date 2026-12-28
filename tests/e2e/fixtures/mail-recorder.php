<?php
/**
 * Test-only mail recorder (QUALITY §3 `no-email.spec`). tests/ never ships (.distignore).
 *
 * tests/e2e/org/no-email.spec.ts copies this file into the tests site's wp-content/mu-plugins and removes it,
 * and its log, afterwards. On `pre_wp_mail` it notes each wp_mail() call's PHP callers (relative to wp-content)
 * in wp-content/perfredir-mail.jsonl, then returns true so nothing is ever sent.
 *
 * @package Performant\Redirects
 */

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit ) {
		$callers = array();
		$content = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this recorder's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
			if ( '' !== $file && __FILE__ !== $frame['file'] ) {
				$callers[] = str_starts_with( $file, $content ) ? substr( $file, strlen( $content ) ) : $file;
			}
		}
		$line = array( 'callers' => array_values( array_unique( $callers ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfredir-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	1
);
