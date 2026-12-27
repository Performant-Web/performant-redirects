<?php
/**
 * Lookup keys for a request path and the winning rule (SPEC §9 Matching, F2).
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Matcher;
use WP_UnitTestCase;

/**
 * Covers Matcher::key(), Matcher::keys() and Matcher::pick().
 */
class MatcherTest extends WP_UnitTestCase {

	public function test_keys_for_a_deep_path_are_exact_then_each_parent_prefix() {
		$this->assertSame(
			array(
				Matcher::key( 'exact', '/blog/2020/a-post' ),
				Matcher::key( 'wildcard', '/blog/2020/a-post' ),
				Matcher::key( 'wildcard', '/blog/2020' ),
				Matcher::key( 'wildcard', '/blog' ),
				Matcher::key( 'wildcard', '/' ),
			),
			Matcher::keys( '/blog/2020/a-post' )
		);
	}

	public function test_root_path_has_exact_and_root_wildcard_keys_only() {
		$this->assertSame(
			array( Matcher::key( 'exact', '/' ), Matcher::key( 'wildcard', '/' ) ),
			Matcher::keys( '/' )
		);
	}

	public function test_twenty_segment_path_yields_twelve_keys() {
		$path = '/' . implode( '/', range( 1, 20 ) );
		$this->assertCount( 12, Matcher::keys( $path ) );
	}

	public function test_deep_path_always_looks_up_the_root_wildcard_key() {
		$path = '/' . implode( '/', range( 1, 20 ) );
		$keys = Matcher::keys( $path );

		$this->assertSame( Matcher::key( 'wildcard', '/' ), end( $keys ) );
	}

	public function test_deep_path_looks_up_the_ten_deepest_folders_then_the_root() {
		$path = '/' . implode( '/', range( 1, 20 ) );
		$keys = Matcher::keys( $path );

		// Index 0 is the exact key; 1 is the path itself as a folder, 10 is "/1/.../11".
		$this->assertSame( Matcher::key( 'wildcard', '/1/2/3/4/5/6/7/8/9/10/11/12/13/14/15/16/17/18/19/20' ), $keys[1] );
		$this->assertSame( Matcher::key( 'wildcard', '/1/2/3/4/5/6/7/8/9/10/11' ), $keys[10] );
		$this->assertSame( Matcher::key( 'wildcard', '/' ), $keys[11] );
		$this->assertNotContains( Matcher::key( 'wildcard', '/1/2/3/4/5/6/7/8/9/10' ), $keys );
		$this->assertNotContains( Matcher::key( 'wildcard', '/1' ), $keys );
	}

	public function test_root_wildcard_rule_applies_to_a_deep_path() {
		$path  = '/' . implode( '/', range( 1, 20 ) );
		$found = Matcher::pick( array( $this->row( 'wildcard', '/*' ) ), $path );

		$this->assertSame( '/*', $found['rule']['source'] );
		$this->assertSame( substr( $path, 1 ), $found['remainder'] );
	}

	public function test_prefix_key_does_not_match_a_longer_word() {
		$this->assertNotContains( Matcher::key( 'wildcard', '/blog' ), Matcher::keys( '/blogger' ) );
	}

	public function test_exact_rule_beats_wildcard() {
		$rows = array(
			$this->row( 'wildcard', '/blog/*' ),
			$this->row( 'exact', '/blog/special' ),
		);

		$found = Matcher::pick( $rows, '/blog/special' );

		$this->assertSame( '/blog/special', $found['rule']['source'] );
		$this->assertSame( '', $found['remainder'] );
	}

	public function test_longest_wildcard_prefix_wins_and_remainder_is_the_rest() {
		$rows = array(
			$this->row( 'wildcard', '/blog/*' ),
			$this->row( 'wildcard', '/blog/2020/*' ),
		);

		$found = Matcher::pick( $rows, '/blog/2020/x' );

		$this->assertSame( '/blog/2020/*', $found['rule']['source'] );
		$this->assertSame( 'x', $found['remainder'] );
	}

	public function test_wildcard_matches_its_own_folder_with_empty_remainder() {
		$found = Matcher::pick( array( $this->row( 'wildcard', '/blog/*' ) ), '/blog' );

		$this->assertSame( '/blog/*', $found['rule']['source'] );
		$this->assertSame( '', $found['remainder'] );
	}

	public function test_wildcard_does_not_match_a_longer_word() {
		$this->assertNull( Matcher::pick( array( $this->row( 'wildcard', '/blog/*' ) ), '/blogger' ) );
	}

	public function test_root_wildcard_matches_any_path_with_the_path_as_remainder() {
		$found = Matcher::pick( array( $this->row( 'wildcard', '/*' ) ), '/a/b' );

		$this->assertSame( 'a/b', $found['remainder'] );
	}

	public function test_no_rows_gives_null() {
		$this->assertNull( Matcher::pick( array(), '/anything' ) );
	}

	public function test_query_rule_needs_every_pair_and_beats_exact_then_more_pairs_then_lower_id() {
		$exact = array_merge( $this->row( 'exact', '/p' ), array( 'id' => 1 ) );
		$one   = array_merge( $this->row( 'query', '/p?a=1' ), array( 'id' => 2 ) );
		$two   = array_merge( $this->row( 'query', '/p?a=1&b=2' ), array( 'id' => 3 ) );
		$pairs = array(
			'a' => '1',
			'b' => '2',
		);

		$this->assertSame( 3, Matcher::pick( array( $exact, $one, $two ), '/p', $pairs )['rule']['id'] );
		$this->assertSame( 2, Matcher::pick( array( $exact, $one, $two ), '/p', array( 'a' => '1' ) )['rule']['id'] );
		$this->assertSame( 1, Matcher::pick( array( $exact, $one, $two ), '/p', array( 'a' => '2' ) )['rule']['id'] );
		$this->assertNull( Matcher::pick( array( $one ), '/p', array() ) );
		$this->assertNull( Matcher::pick( array( $one ), '/other', array( 'a' => '1' ) ) );
	}

	/**
	 * A rule row as RuleStore returns it: its match kind and stored source.
	 *
	 * @param string $type   'exact' or 'wildcard'.
	 * @param string $source The stored source, such as '/blog/*'.
	 * @return array
	 */
	private function row( $type, $source ) {
		return array(
			'match'  => $type,
			'id'     => 1,
			'source' => $source,
			'target' => '/new',
			'kind'   => 301,
		);
	}
}
