<?php
/**
 * Path normalisation: the one stored form for a path (SPEC §9 Matching, F2).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Normalizer::path(), Normalizer::split() and Normalizer::is_other_host().
 */
class NormalizerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'home', 'http://example.test' );
	}

	public function test_case_and_trailing_slash_are_ignored() {
		$this->assertSame( '/old-page', Normalizer::path( '/Old-Page/' ) );
	}

	public function test_percent_encoded_and_raw_unicode_give_the_same_form() {
		$this->assertSame( '/café', Normalizer::path( '/caf%C3%A9' ) );
		$this->assertSame( Normalizer::path( '/café' ), Normalizer::path( '/caf%C3%A9' ) );
	}

	public function test_hebrew_path_encoded_and_raw_give_the_same_form() {
		$raw = 'שלום';
		$this->assertSame( Normalizer::path( '/' . $raw ), Normalizer::path( '/' . rawurlencode( $raw ) ) );
		$this->assertSame( '/' . $raw, Normalizer::path( '/' . rawurlencode( $raw ) ) );
	}

	public function test_full_url_on_this_host_keeps_only_path_and_query() {
		$parts = Normalizer::split( 'https://example.test/old?x=1#y' );
		$this->assertSame( '/old', $parts['path'] );
		$this->assertSame( 'x=1', $parts['query'] );
	}

	public function test_host_comparison_ignores_case() {
		$this->assertSame( '/old', Normalizer::path( 'https://EXAMPLE.test/Old' ) );
		$this->assertFalse( Normalizer::is_other_host( 'https://EXAMPLE.test/Old' ) );
	}

	public function test_root_and_empty_input_are_slash() {
		$this->assertSame( '/', Normalizer::path( '/' ) );
		$this->assertSame( '/', Normalizer::path( '' ) );
	}

	public function test_missing_leading_slash_is_added() {
		$this->assertSame( '/old-page', Normalizer::path( 'old-page' ) );
	}

	public function test_subdirectory_install_folder_is_removed() {
		update_option( 'home', 'http://example.test/shop' );
		$this->assertSame( '/old', Normalizer::path( '/shop/old' ) );
		$this->assertSame( '/', Normalizer::path( '/shop' ) );
	}

	public function test_folder_that_is_only_a_prefix_is_not_removed() {
		update_option( 'home', 'http://example.test/shop' );
		$this->assertSame( '/shopping', Normalizer::path( '/shopping' ) );
	}

	public function test_percent_encoding_is_decoded_once_only() {
		$this->assertSame( '/%41', Normalizer::path( '/%2541' ) );
	}

	public function test_space_plus_ampersand_and_trailing_dot_are_kept() {
		$this->assertSame( '/a b', Normalizer::path( '/a%20b' ) );
		$this->assertSame( '/a+b', Normalizer::path( '/a+b' ) );
		$this->assertSame( '/a&b', Normalizer::path( '/a&b' ) );
		$this->assertSame( '/a.', Normalizer::path( '/a.' ) );
	}

	public function test_repeated_slashes_are_collapsed() {
		$this->assertSame( '/a/b', Normalizer::path( '//a//b' ) );
	}

	public function test_query_is_kept_aside_and_fragment_dropped() {
		$parts = Normalizer::split( '/Old/?b=2&a=1#top' );
		$this->assertSame( '/old', $parts['path'] );
		$this->assertSame( 'b=2&a=1', $parts['query'] );
	}

	public function test_encoded_question_mark_stays_in_the_path() {
		$parts = Normalizer::split( '/a%3Fb' );
		$this->assertSame( '/a?b', $parts['path'] );
		$this->assertSame( '', $parts['query'] );
	}

	public function test_other_host_is_reported_and_returned_unchanged() {
		$this->assertTrue( Normalizer::is_other_host( 'https://example.org/x' ) );
		$this->assertSame( 'https://example.org/x', Normalizer::path( 'https://example.org/x' ) );
	}

	public function test_paths_are_not_other_hosts() {
		$this->assertFalse( Normalizer::is_other_host( '/x' ) );
		$this->assertFalse( Normalizer::is_other_host( 'x' ) );
	}
}
