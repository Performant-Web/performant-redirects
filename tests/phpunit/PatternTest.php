<?php
/**
 * Pattern: the F13 save-time check.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\Pattern;
use WP_UnitTestCase;

/**
 * Covers src/Pattern.php.
 */
class PatternTest extends WP_UnitTestCase {

	/**
	 * Every form F13 accepts passes.
	 *
	 * @dataProvider accepted
	 * @param string $pattern A pattern F13 accepts.
	 */
	public function test_accepts( string $pattern ) {
		$this->assertTrue( Pattern::check( $pattern ), $pattern );
	}

	public function accepted(): array {
		return array(
			'literal'        => array( '/blog/post' ),
			'dot star'       => array( '/blog/(.*)' ),
			'class'          => array( '/p/[a-z0-9]+' ),
			'anchors'        => array( '^/a$' ),
			'non-capturing'  => array( '/(?:a|b)/c' ),
			'alternation'    => array( '/(a|b)' ),
			'quantifiers'    => array( '/a?b*c+' ),
			'bounded'        => array( '/a{1,100}' ),
			'exact'          => array( '/a{100}' ),
			'escapes'        => array( '/\d+/\w+/\s' ),
			'escaped punct'  => array( '/a\.b\/c\-d' ),
			'paren in class' => array( '/[(?]x' ),
			'question class' => array( '/[?+*]+' ),
			'group repeat'   => array( '/(ab)+' ),
			'hash'           => array( '/a#b' ),
			'200 chars'      => array( str_repeat( 'a', 200 ) ),
			'multibyte 200'  => array( str_repeat( 'é', 200 ) ),
		);
	}

	/**
	 * Every refused form returns its own code.
	 *
	 * @dataProvider refused
	 * @param string $pattern A refused pattern.
	 * @param string $code    The error code.
	 */
	public function test_refuses( string $pattern, string $code ) {
		$result = Pattern::check( $pattern );
		$this->assertWPError( $result, $pattern );
		$this->assertSame( 'perfredir_pattern_' . $code, $result->get_error_code(), $pattern );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function refused(): array {
		return array(
			'backreference 1' => array( '/(a)\1', 'backreference' ),
			'backreference 9' => array( '/(a)\9', 'backreference' ),
			'backreference k' => array( '/(?:a)\k', 'backreference' ),
			'backreference g' => array( '/(a)\g', 'backreference' ),
			'lookahead'       => array( '/a(?=b)', 'lookaround' ),
			'negative ahead'  => array( '/a(?!b)', 'lookaround' ),
			'lookbehind'      => array( '/(?<=a)b', 'lookaround' ),
			'negative behind' => array( '/(?<!a)b', 'lookaround' ),
			'named group'     => array( '/(?<n>a)', 'group' ),
			'atomic'          => array( '/(?>a+)', 'group' ),
			'inline flag'     => array( '/(?i)a', 'group' ),
			'comment'         => array( '/(?#c)a', 'group' ),
			'conditional'     => array( '/(a)?(?(1)b)', 'group' ),
			'possessive'      => array( '/a++', 'group' ),
			'possessive star' => array( '/a*+', 'group' ),
			'nested plus'     => array( '/(a+)+', 'nested' ),
			'nested star'     => array( '/(.*)*', 'nested' ),
			'nested mixed'    => array( '/(\w+\s?)*', 'nested' ),
			'nested deep'     => array( '/((a+)b)*', 'nested' ),
			'over 100'        => array( '/a{1,101}', 'repeat' ),
			'open ended'      => array( '/a{2,}', 'repeat' ),
			'exact over 100'  => array( '/a{101}', 'repeat' ),
			'201 characters'  => array( str_repeat( 'a', 201 ), 'length' ),
			'empty'           => array( '', 'empty' ),
			'unclosed group'  => array( '/blog/(', 'compile' ),
			'stray close'     => array( 'a)(b', 'compile' ),
			'unclosed class'  => array( '/[a', 'compile' ),
			'bad range'       => array( '/[z-a]', 'compile' ),
			'bad utf8'        => array( "/\xff", 'compile' ),
		);
	}

	private function row( int $id, string $source ): array {
		return array(
			'id'     => $id,
			'source' => $source,
		);
	}

	public function test_the_pattern_must_match_the_whole_path() {
		$rows = array( $this->row( 1, '/blog/(.*)' ) );
		$this->assertNotNull( Pattern::first_match( $rows, '/blog/a/b' ) );
		$this->assertNull( Pattern::first_match( $rows, '/blogx' ) );
		$this->assertNull( Pattern::first_match( $rows, '/x/blog/a' ) );
	}

	public function test_the_first_row_in_the_order_given_wins() {
		$rows = array( $this->row( 3, '/a/(.*)' ), $this->row( 7, '/a/b' ) );
		$hit  = Pattern::first_match( $rows, '/a/b' );
		$this->assertSame( 3, $hit['rule']['id'] );
		$this->assertSame( 'b', $hit['captures'][1] );
	}

	public function test_a_pattern_at_the_match_limit_is_no_match_and_no_php_setting_changes() {
		$old = ini_get( 'pcre.backtrack_limit' );
		// A 'b' in the path keeps PCRE from failing early, so the alternation backtracks to the limit.
		$rows = array( $this->row( 41, '/(a|aa)*b' ), $this->row( 42, '/(a+)bx' ) );
		$path = '/' . str_repeat( 'a', 5000 ) . 'bx';
		$hit  = Pattern::first_match( $rows, $path );
		$this->assertSame( 42, $hit['rule']['id'], 'The rule over the limit is skipped; the next one still runs.' );
		$this->assertSame( PREG_BACKTRACK_LIMIT_ERROR, Pattern::skipped()[41] ?? null );
		$this->assertNull( Pattern::first_match( array( $this->row( 41, '/(a|aa)*b' ) ), $path ) );
		$this->assertSame( $old, ini_get( 'pcre.backtrack_limit' ) );
	}

	public function test_the_match_limit_verb_leads_the_wrapped_pattern() {
		$this->assertSame( '#(*LIMIT_MATCH=10000)^(?:/a)$#iu', Pattern::bounded( '/a' ) );
	}
}
