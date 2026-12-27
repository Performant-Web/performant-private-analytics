<?php
/**
 * The beacon's size and content rules.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use WP_UnitTestCase;

/**
 * SPEC §10: one inline script, at most 1,024 bytes; SPEC §7: no storage, no off-site URL.
 */
class BeaconBytesTest extends WP_UnitTestCase {

	private function element(): string {
		$this->go_to( get_permalink( self::factory()->post->create() ) );
		$this->setExpectedDeprecated( 'the_block_template_skip_link' );
		ob_start();
		do_action( 'wp_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$html = (string) ob_get_clean();
		preg_match( '#<script[^>]*id="perfanalytics-beacon".*?</script>#s', $html, $m );
		return $m[0] ?? '';
	}

	public function test_element_is_within_budget(): void {
		$el = $this->element();
		$this->assertNotSame( '', $el );
		$this->assertLessThanOrEqual( 1024, strlen( $el ) );
	}

	public function test_element_is_within_budget_for_every_kind(): void {
		update_option( 'perfanalytics_count_other', '1' );
		foreach ( array( '/?p=999999', '/?s=secret+term' ) as $url ) {
			$this->go_to( $url );
			$this->setExpectedDeprecated( 'the_block_template_skip_link' );
			ob_start();
			do_action( 'wp_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$html = (string) ob_get_clean();
			$this->assertSame( 1, preg_match( '#<script[^>]*id="perfanalytics-beacon".*?</script>#s', $html, $m ), $url );
			$this->assertLessThanOrEqual( 1024, strlen( $m[0] ), $url );
		}
	}

	public function test_url_is_on_the_home_host(): void {
		$this->assertSame( 1, preg_match( '#"(http[^"]+)"#', str_replace( '\/', '/', $this->element() ), $m ) );
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( $m[1], PHP_URL_HOST ) );
	}

	public function test_source_rules(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/beacon.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'cookie', 'localStorage', 'sessionStorage', 'http://', 'https://' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $src );
		}
		$this->assertStringContainsString( 'navigator.webdriver', $src );
	}
}
