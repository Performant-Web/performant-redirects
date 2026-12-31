<?php
/**
 * Reads a JSON rules file into the records CsvPorter::check() judges (SPEC §9 JsonReader, F6).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects;

use WP_Error;

/**
 * Only turns text into records; the check, the duplicate rule and the batches stay in CsvPorter.
 */
final class JsonReader {

	/**
	 * Whether a file is JSON, by its first character that is not white space.
	 *
	 * @param string $text The file's contents.
	 * @return bool
	 */
	public static function looks_like( string $text ): bool {
		$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );

		return '{' === substr( ltrim( $text ), 0, 1 );
	}

	/**
	 * The document for a list of stored rules.
	 *
	 * @param array<int, array<string, mixed>> $rules Rules, in the order to write them.
	 * @return string
	 */
	public static function export( array $rules ): string {
		$list = array();
		foreach ( $rules as $rule ) {
			$list[] = array(
				'source' => $rule['source'],
				'target' => $rule['target'],
				'kind'   => (int) $rule['kind'],
				'match'  => $rule['match'],
			);
		}
		$doc = array(
			'plugin'  => 'performant-redirects',
			'version' => 1,
			'rules'   => $list,
		);

		return (string) wp_json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * The rules as records: the position (1 for the first rule) and its four cells, or an error for a bad rule.
	 *
	 * @param string $text The file's contents.
	 * @return array<int, array{line: int, cells?: string[], error?: string}>|WP_Error
	 */
	public static function records( string $text ) {
		$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		$doc  = json_decode( $text, true );
		if ( ! is_array( $doc ) ) {
			return new WP_Error( 'perfredir_json_invalid', __( 'That file is not valid JSON.', 'performant-redirects' ) );
		}
		if ( ! isset( $doc['version'] ) || 1 !== $doc['version'] ) {
			return new WP_Error( 'perfredir_json_version', __( 'Only version 1 of the JSON format can be imported.', 'performant-redirects' ) );
		}
		if ( ! isset( $doc['rules'] ) || ! is_array( $doc['rules'] ) ) {
			return new WP_Error( 'perfredir_json_rules', __( 'The JSON file needs a "rules" list.', 'performant-redirects' ) );
		}
		$out = array();
		foreach ( array_values( $doc['rules'] ) as $index => $rule ) {
			$out[] = self::record( $rule, $index + 1 );
		}

		return $out;
	}

	/**
	 * One rule object as a record.
	 *
	 * @param mixed $rule     The decoded rule.
	 * @param int   $position Its place in the list.
	 * @return array{line: int, cells?: string[], error?: string}
	 */
	private static function record( $rule, int $position ): array {
		foreach ( array( 'source', 'target', 'kind' ) as $field ) {
			if ( ! is_array( $rule ) || ! isset( $rule[ $field ] ) || ! is_scalar( $rule[ $field ] ) ) {
				/* translators: 1: the rule's number, 2: a field name. */
				$why = sprintf( __( 'rule %1$d: "%2$s" is missing', 'performant-redirects' ), $position, $field );

				return array(
					'line'  => $position,
					'error' => $why,
				);
			}
		}

		return array(
			'line'  => $position,
			'cells' => array(
				(string) $rule['source'],
				(string) $rule['target'],
				(string) $rule['kind'],
				isset( $rule['match'] ) && is_scalar( $rule['match'] ) ? (string) $rule['match'] : '',
			),
		);
	}
}
