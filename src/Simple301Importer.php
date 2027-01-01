<?php
/**
 * Reads the Simple 301 Redirects plugin's rules into the F6 check (SPEC §9 Simple301Importer).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Read only: nothing of Simple 301 Redirects's is changed. Runs only on the owner's action,
 * never on load. The plugin keeps its rules in the option 301_redirects (source => destination,
 * every one a 301) and turns a * into a wildcard only while 301_redirects_wildcard is "true".
 */
final class Simple301Importer {

	/**
	 * The option that holds the rules.
	 */
	private const OPTION = '301_redirects';

	/**
	 * The option that switches wildcards on.
	 */
	private const WILDCARD_OPTION = '301_redirects_wildcard';

	/**
	 * The plugin's name, for the Tools tab and messages.
	 *
	 * @return string
	 */
	public static function label(): string {
		return __( 'Simple 301 Redirects', 'performant-redirects' );
	}

	/**
	 * What to say when the plugin's rules are not there.
	 *
	 * @return string
	 */
	public static function missing_message(): string {
		return __( "Simple 301 Redirects's redirects were not found.", 'performant-redirects' );
	}

	/**
	 * Whether the option exists. Called only when the owner opens the Tools tab or runs the import.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return is_array( get_option( self::OPTION, false ) );
	}

	/**
	 * The check's report for the plugin's rules.
	 *
	 * @param bool $replace Whether a duplicate source replaces the existing rule.
	 * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function check( bool $replace = false ) {
		if ( ! self::available() ) {
			return new WP_Error( 'perfredir_simple301_missing', self::missing_message() );
		}

		return CsvPorter::check_records( self::records(), $replace );
	}

	/**
	 * Every rule as a record, in stored order. The plugin has no ids, so the label is the row number.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function records(): array {
		$rules    = get_option( self::OPTION, array() );
		$wildcard = 'true' === get_option( self::WILDCARD_OPTION );
		$out      = array();
		$n        = 0;
		foreach ( is_array( $rules ) ? $rules : array() as $source => $destination ) {
			++$n;
			$out[] = self::record( $n, (string) $source, is_scalar( $destination ) ? (string) $destination : '', $wildcard );
		}

		return $out;
	}

	/**
	 * One rule as a record.
	 *
	 * @param int    $n           The row number.
	 * @param string $source      The stored request.
	 * @param string $destination The stored destination.
	 * @param bool   $wildcard    Whether the plugin's wildcard switch is on.
	 * @return array<string, mixed>
	 */
	private static function record( int $n, string $source, string $destination, bool $wildcard ): array {
		$base  = array(
			'line'  => $n,
			/* translators: %d: a rule's row number in Simple 301 Redirects. */
			'label' => sprintf( __( 'Simple 301 Redirects id %d', 'performant-redirects' ), $n ),
		);
		$stars = substr_count( $source, '*' );
		if ( $stars > 0 && ( ! $wildcard || 1 !== $stars || '*' !== substr( $source, -1 ) ) ) {
			// With the switch off the plugin reads the * as a letter; in the middle it is a pattern we cannot state exactly.
			return $base + array( 'error' => __( 'skipped: not supported (wildcard)', 'performant-redirects' ) );
		}
		// The plugin compares without the outer slashes, so a source may lack its leading one.
		$source = '/' === substr( $source, 0, 1 ) || false !== strpos( $source, '://' ) ? $source : '/' . $source;

		// The code is the plugin's only one, 301. The match is left blank: the check reads a source ending in * as a wildcard.
		return $base + array( 'cells' => array( $source, $destination, '301', '' ) );
	}
}
