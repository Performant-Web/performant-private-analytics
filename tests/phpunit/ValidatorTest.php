<?php
/**
 * Validator tests.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Collect\Validator;
use WP_UnitTestCase;

/**
 * Covers Collect\Validator (SPEC §8 F1, F10).
 */
class ValidatorTest extends WP_UnitTestCase {

	public function test_query_and_fragment_are_cut(): void {
		$this->assertSame( '/hello-world/', Validator::path( '/hello-world/?email=a@b.test&utm_source=x#top' ) );
	}

	public function test_trailing_slash_is_kept(): void {
		$this->assertSame( '/a', Validator::path( '/a' ) );
		$this->assertSame( '/a/', Validator::path( '/a/' ) );
	}

	public function test_encoding_is_normalised_once(): void {
		$this->assertSame( '/caf%C3%A9/', Validator::path( '/café/' ) );
		$this->assertSame( '/caf%C3%A9/', Validator::path( '/caf%c3%a9/' ) );
		$this->assertSame( '/caf%C3%A9/', Validator::path( '/caf%C3%A9/' ) );
		$this->assertSame( '/x%2Fy', Validator::path( '/x%2Fy' ) );
		$this->assertSame( '/a%20b', Validator::path( '/a b' ) );
	}

	public function test_subdirectory_path_is_kept(): void {
		$this->assertSame( '/blog/hello-world/', Validator::path( '/blog/hello-world/' ) );
	}

	public function test_length_limit_applies_after_normalising(): void {
		$this->assertSame( 255, strlen( (string) Validator::path( '/' . str_repeat( 'a', 254 ) ) ) );
		$this->assertNull( Validator::path( '/' . str_repeat( 'a', 255 ) ) );
		$this->assertNull( Validator::path( '/' . str_repeat( 'é', 100 ) ) );
	}

	/**
	 * A path that must be refused.
	 *
	 * @dataProvider refused_paths
	 * @param mixed $value Input.
	 */
	public function test_refused_paths( $value ): void {
		$this->assertNull( Validator::path( $value ) );
	}

	public function refused_paths(): array {
		return array(
			'no slash' => array( 'hello' ),
			'full url' => array( 'https://x.test/a' ),
			'newline'  => array( "/a\nb" ),
			'tab'      => array( "/a\tb" ),
			'int'      => array( 5 ),
			'array'    => array( array( '/a' ) ),
			'null'     => array( null ),
		);
	}

	public function test_referrer(): void {
		$this->assertSame( '', Validator::referrer( null ) );
		$this->assertSame( 'a.test', Validator::referrer( 'a.test' ) );
		$this->assertNull( Validator::referrer( array( 'a' ) ) );
		$this->assertNull( Validator::referrer( str_repeat( 'a', 256 ) ) );
	}
}
