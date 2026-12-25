<?php
/**
 * ReferrerNormaliser tests.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Collect\ReferrerNormaliser;
use WP_UnitTestCase;

/**
 * Covers Collect\ReferrerNormaliser (SPEC §8 F2).
 */
class ReferrerNormaliserTest extends WP_UnitTestCase {

	public function test_full_url_reduces_to_host(): void {
		$this->assertSame( 'news.example.test', ReferrerNormaliser::domain( 'https://news.example.test/story?id=5' ) );
		$this->assertSame( 'news.example.test', ReferrerNormaliser::domain( 'https://user:pw@news.example.test:8080/a' ) );
	}

	public function test_bare_host_is_lowercased_and_www_removed(): void {
		$this->assertSame( 'news.example.test', ReferrerNormaliser::domain( 'www.News.Example.Test' ) );
		$this->assertSame( 'news.example.test', ReferrerNormaliser::domain( 'news.example.test.' ) );
	}

	public function test_empty_is_direct(): void {
		$this->assertSame( '(direct)', ReferrerNormaliser::domain( '' ) );
	}

	public function test_own_host_is_dropped(): void {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertNull( ReferrerNormaliser::domain( $host ) );
		$this->assertNull( ReferrerNormaliser::domain( 'www.' . $host ) );
		$this->assertNull( ReferrerNormaliser::domain( 'https://' . $host . '/page' ) );
	}

	public function test_punycode_host_is_kept(): void {
		$this->assertSame( 'xn--caf-dma.example', ReferrerNormaliser::domain( 'xn--caf-dma.example' ) );
	}

	/**
	 * Without intl the unicode host is counted as (other) instead; that fallback is not
	 * asserted here, so this case is reported as skipped rather than passing silently.
	 */
	public function test_unicode_host_becomes_punycode(): void {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			$this->markTestSkipped( 'The intl extension (idn_to_ascii) is not loaded.' );
		}
		$this->assertSame( 'xn--caf-dma.example', ReferrerNormaliser::domain( 'café.example' ) );
	}

	public function test_implausible_hosts_are_other(): void {
		$this->assertSame( '(other)', ReferrerNormaliser::domain( str_repeat( 'a', 200 ) . '.test' ) );
		$this->assertSame( '(other)', ReferrerNormaliser::domain( 'bad host!' ) );
	}
}
