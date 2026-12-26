<?php
/**
 * QueryKey: the stored form of a source's ?name=value pairs and each refusal.
 *
 * @package Performant\Redirects
 */

namespace Performant\Redirects\Tests;

use Performant\Redirects\QueryKey;
use WP_UnitTestCase;

/**
 * Covers src/QueryKey.php.
 */
class QueryKeyTest extends WP_UnitTestCase {

	public function test_pairs_are_sorted() {
		$this->assertSame( 'a=1&b=2', QueryKey::encode( 'b=2&a=1' ) );
		$this->assertSame( QueryKey::encode( 'a=1&b=2' ), QueryKey::encode( 'b=2&a=1' ) );
	}

	public function test_plus_percent20_and_space_are_the_same_value() {
		$this->assertSame( 'a=x%20y', QueryKey::encode( 'a=x+y' ) );
		$this->assertSame( 'a=x%20y', QueryKey::encode( 'a=x%20y' ) );
		$this->assertSame( 'a=x%20y', QueryKey::encode( 'a=x y' ) );
	}

	public function test_empty_value_is_kept_and_case_matters() {
		$this->assertSame( 'a=', QueryKey::encode( 'a=' ) );
		$this->assertNotSame( QueryKey::encode( 'A=1' ), QueryKey::encode( 'a=1' ) );
	}

	/**
	 * Each bad query is refused with its own code and a reason.
	 *
	 * @dataProvider refusals
	 *
	 * @param string $query The text after the ?.
	 * @param string $code  The expected error code.
	 */
	public function test_refusals( string $query, string $code ) {
		$result = QueryKey::encode( $query );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function refusals(): array {
		return array(
			'six pairs'     => array( 'a=1&b=1&c=1&d=1&e=1&f=1', 'perfredir_query_too_many' ),
			'long name'     => array( str_repeat( 'n', 101 ) . '=1', 'perfredir_query_too_long' ),
			'long value'    => array( 'a=' . str_repeat( 'v', 101 ), 'perfredir_query_too_long' ),
			'bare'          => array( '', 'perfredir_query_empty' ),
			'empty name'    => array( '=1', 'perfredir_query_no_name' ),
			'array name'    => array( 'a[]=1', 'perfredir_query_array' ),
			'repeated name' => array( 'a=1&a=2', 'perfredir_query_repeated' ),
		);
	}
}
