<?php
/**
 * Seed the small analytics fixture: wp eval-file tests/fixtures/analytics-small.php
 *
 *
 * @package Performant\PrivateAnalytics
 */

use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;

require_once __DIR__ . '/AnalyticsFixture.php';


try {
	$counts = AnalyticsFixture::seed_small();
} catch ( RuntimeException $e ) {
	WP_CLI::error( $e->getMessage() );
}
WP_CLI::success( sprintf( '%d paths, %d page-day rows, %d referrer-day rows.', $counts['paths'], $counts['page_days'], $counts['referrer_days'] ) );
