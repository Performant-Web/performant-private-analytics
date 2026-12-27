<?php
/**
 * The allowed hit kinds (SPEC §8 F11).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Collect\Kind;
use WP_UnitTestCase;

/**
 * Covers Collect\Kind.
 */
class KindTest extends WP_UnitTestCase {

	public function test_an_absent_kind_is_a_page() {
		$this->assertSame( Kind::PAGE, Kind::from( null ) );
	}

	public function test_nf_and_s_are_accepted_as_they_are() {
		$this->assertSame( Kind::NOT_FOUND, Kind::from( 'nf' ) );
		$this->assertSame( Kind::SEARCH, Kind::from( 's' ) );
	}

	/**
	 * Anything else is refused, `page` sent by a client included.
	 *
	 * @dataProvider refused
	 *
	 * @param mixed $value Sent kind.
	 */
	public function test_anything_else_is_refused( $value ) {
		$this->assertNull( Kind::from( $value ) );
	}

	/**
	 * Values that are not a kind.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public function refused(): array {
		return array(
			'empty'  => array( '' ),
			'page'   => array( 'page' ),
			'upper'  => array( 'NF' ),
			'other'  => array( 'x' ),
			'number' => array( 1 ),
			'string' => array( '1' ),
			'array'  => array( array() ),
			'true'   => array( true ),
		);
	}

	public function test_the_search_label_is_a_reserved_path() {
		$this->assertSame( '(search)', Kind::SEARCH_LABEL );
	}
}
