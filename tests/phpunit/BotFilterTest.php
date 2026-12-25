<?php
/**
 * BotFilter tests.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Collect\BotFilter;
use WP_UnitTestCase;

/**
 * Covers Collect\BotFilter (SPEC §8 F7, §6 rule 1).
 */
class BotFilterTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'perfanalytics_bot_patterns' );
		parent::tear_down();
	}

	public function test_known_bots_and_scripted_clients_are_bots(): void {
		$agents = array(
			'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
			'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
			'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36',
			'curl/8.5.0',
			'python-requests/2.31',
			'Python-urllib/3.12',
			'Go-http-client/2.0',
			'Java/17.0.2',
			'okhttp/4.12.0',
			'axios/1.6.2',
			'node-fetch/1.0',
			'libwww-perl/6.67',
			'Wget/1.21.4',
			'Mozilla/5.0 (Macintosh) PhantomJS/2.1.1',
			'Mozilla/5.0 Chrome-Lighthouse',
			'WordPress/6.8; https://x.test',
		);
		foreach ( $agents as $agent ) {
			$this->assertTrue( BotFilter::is_bot( $agent ), $agent );
		}
	}

	public function test_matching_is_case_insensitive(): void {
		$this->assertTrue( BotFilter::is_bot( 'HEADLESSCHROME/120' ) );
		$this->assertTrue( BotFilter::is_bot( 'CURL/8.5.0' ) );
	}

	public function test_empty_user_agent_is_a_bot(): void {
		$this->assertTrue( BotFilter::is_bot( '' ) );
	}

	public function test_current_browsers_are_not_bots(): void {
		$browsers = array(
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
			'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.135 Mobile Safari/537.36',
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
		);
		foreach ( $browsers as $agent ) {
			$this->assertFalse( BotFilter::is_bot( $agent ), $agent );
		}
	}

	public function test_pattern_added_by_filter_matches(): void {
		$agent = 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 AcmeScraper/1.0';
		$this->assertFalse( BotFilter::is_bot( $agent ) );

		add_filter(
			'perfanalytics_bot_patterns',
			static fn( array $patterns ): array => array_merge( $patterns, array( 'AcmeScraper' ) )
		);

		$this->assertTrue( BotFilter::is_bot( $agent ) );
	}

	public function test_invalid_filter_entries_are_ignored(): void {
		add_filter(
			'perfanalytics_bot_patterns',
			static fn( array $patterns ): array => array_merge( $patterns, array( '', 5, null ) )
		);

		$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
		$this->assertFalse( BotFilter::is_bot( $chrome ) );
		$this->assertTrue( BotFilter::is_bot( 'curl/8.5.0' ) );
	}

	public function test_filter_returning_no_patterns_keeps_the_shipped_list(): void {
		add_filter( 'perfanalytics_bot_patterns', static fn(): array => array() );

		$this->assertTrue( BotFilter::is_bot( 'curl/8.5.0' ) );
		$this->assertFalse( BotFilter::is_bot( 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36' ) );
	}

	public function test_filter_returning_a_non_array_keeps_the_shipped_list(): void {
		add_filter( 'perfanalytics_bot_patterns', static fn() => 'broken' );

		$this->assertTrue( BotFilter::is_bot( 'curl/8.5.0' ) );
		$this->assertFalse( BotFilter::is_bot( 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36' ) );
	}
}
