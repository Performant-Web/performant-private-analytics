<?php
/**
 * Seed the large analytics fixture: wp eval-file tests/fixtures/analytics-large.php
 *
 * Scale: pass `1` after the file for the full SPEC caps (default 1/100, or PERFANALYTICS_LARGE=1).
 *
 * @package Performant\PrivateAnalytics
 */

use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;

require_once __DIR__ . '/AnalyticsFixture.php';

$scale = isset( $args[0] ) ? (float) $args[0] : AnalyticsFixture::default_scale();

try {
	$counts = AnalyticsFixture::seed_large( $scale );
} catch ( RuntimeException $e ) {
	WP_CLI::error( $e->getMessage() );
}
WP_CLI::success( sprintf( '%d paths, %d page-day rows, %d referrer-day rows.', $counts['paths'], $counts['page_days'], $counts['referrer_days'] ) );
