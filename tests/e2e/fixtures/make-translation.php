<?php
/**
 * Test-only translations (QUALITY §3 `textdomain.spec`), for a de_DE site: the dev image ships no language packs.
 * Writes wp-content/languages/plugins/performant-redirects-de_DE.mo, "Redirects" → "Weiterleitungen", so the spec
 * sees the screen's heading translated, and wp-content/languages/de_DE.mo, whose only entry is the header, because
 * WordPress lists a locale as available only when its core file exists. tests/ never ships (.distignore).
 *
 * Run by tests/e2e/org/textdomain.spec.ts from the tests site's root, and its files are removed by it afterwards.
 *
 * @package Performant\Redirects
 */

/**
 * A little-endian .mo file (GNU gettext, revision 0) with the given original => translation pairs.
 *
 * @param array<string, string> $entries Originals and their translations.
 */
function perfredir_make_mo( array $entries ): string {
	$count       = count( $entries );
	$originals   = 28;
	$translated  = $originals + 8 * $count;
	$hash        = $translated + 8 * $count;
	$strings     = $hash;
	$lengths     = '';
	$texts       = '';
	$offset_text = $strings;

	foreach ( array_keys( $entries ) as $original ) {
		$lengths    .= pack( 'V2', strlen( $original ), $offset_text );
		$texts      .= $original . "\0";
		$offset_text += strlen( $original ) + 1;
	}
	foreach ( $entries as $translation ) {
		$lengths    .= pack( 'V2', strlen( $translation ), $offset_text );
		$texts      .= $translation . "\0";
		$offset_text += strlen( $translation ) + 1;
	}

	$header = pack( 'V7', 0x950412de, 0, $count, $originals, $translated, 0, $hash );
	return $header . $lengths . $texts;
}

$dir = 'wp-content/languages';
if ( ! is_dir( $dir . '/plugins' ) ) {
	mkdir( $dir . '/plugins', 0777, true );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only file.
file_put_contents( $dir . '/plugins/performant-redirects-de_DE.mo', perfredir_make_mo( array( 'Redirects' => 'Weiterleitungen' ) ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only file.
file_put_contents( $dir . '/de_DE.mo', perfredir_make_mo( array( '' => "Language: de_DE\n" ) ) );
