<?php
/**
 * The final address of a redirect: host from the rule, wildcard remainder, query string (SPEC §9 Target, F2, P8).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Target;
use WP_UnitTestCase;

/**
 * Covers Target::build().
 */
class TargetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'home', 'http://example.test' );
	}

	public function test_hostile_remainders_never_change_the_rules_host() {
		$remainders = array( '//evil.com', '\\\\evil.com', '%2F%2Fevil.com', 'http://x', "a\r\nb", "\n//evil.com" );
		foreach ( $remainders as $remainder ) {
			$address = Target::build( 'https://example.org/*', $remainder, '' );
			$this->assertSame( 'example.org', wp_parse_url( $address, PHP_URL_HOST ), $address );
			$this->assertStringNotContainsString( "\r", $address );
			$this->assertStringNotContainsString( "\n", $address );
		}
	}

	public function test_relative_target_with_wildcard_uses_home_url() {
		$this->assertSame(
			'http://example.test/news/2020/a-post',
			Target::build( '/news/*', '2020/a-post', '' )
		);
	}

	public function test_subdirectory_install_keeps_its_folder() {
		update_option( 'home', 'http://example.test/shop' );
		$this->assertSame(
			'http://example.test/shop/news/2020/a-post',
			Target::build( '/news/*', '2020/a-post', '' )
		);
	}

	public function test_query_string_is_appended_when_target_has_none() {
		$this->assertSame( 'http://example.test/new?a=1', Target::build( '/new', '', 'a=1' ) );
	}

	public function test_query_string_of_the_target_wins() {
		$this->assertSame( 'http://example.test/new?b=2', Target::build( '/new?b=2', '', 'a=1' ) );
	}

	public function test_empty_remainder_leaves_the_trailing_slash() {
		$this->assertSame( 'http://example.test/news/', Target::build( '/news/*', '', '' ) );
	}

	public function test_remainder_is_ignored_when_target_has_no_wildcard() {
		$this->assertSame( 'http://example.test/new', Target::build( '/new', 'x', '' ) );
	}

	public function test_full_target_keeps_its_own_scheme_and_host_with_remainder() {
		$this->assertSame(
			'https://example.org/news/2020/a-post',
			Target::build( 'https://example.org/news/*', '2020/a-post', '' )
		);
	}

	public function test_remainder_cannot_inject_a_query_string() {
		$address = Target::build( '/news/*', 'post?x=1#y', '' );
		$this->assertSame( 'http://example.test/news/post%3Fx%3D1%23y', $address );
	}

	public function test_hostile_captures_keep_the_rules_host() {
		foreach ( array( '//evil.com', '\\\\evil.com', 'http://x', "a\nb", "\n//evil.com" ) as $capture ) {
			$address = Target::build_pattern( 'https://example.org/new/$1', array( 'whole', $capture ), '' );
			$this->assertSame( 'example.org', wp_parse_url( $address, PHP_URL_HOST ), $address );
			$this->assertStringNotContainsString( "\n", $address );
		}
	}

	public function test_captures_fill_the_target_and_a_missing_group_is_empty() {
		$this->assertSame( 'http://example.test/new/2020/x/', Target::build_pattern( '/new/$1/$2/$3', array( 'all', '2020', 'x' ), '' ) );
		$this->assertSame( 'http://example.test/new/a?q=1', Target::build_pattern( '/new/$1', array( 'all', 'a' ), 'q=1' ) );
	}
}
