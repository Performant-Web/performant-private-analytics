<?php
/**
 * Admin\AnalyticsScreen: the Overview tab (SPEC §8 F3, §10, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\AnalyticsScreen;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables, as in ReportQueryTest.
 */
class AnalyticsScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::install();
		$this->truncate();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = array();
		remove_all_filters( 'perfanalytics_view_capability' );
		$this->truncate();
		parent::tear_down();
	}

	private function truncate(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "TRUNCATE TABLE {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	private function render( string $range = '' ): string {
		$_GET = '' === $range ? array() : array( 'range' => $range );
		ob_start();
		AnalyticsScreen::render();
		return (string) ob_get_clean();
	}

	public function test_each_preset_total_equals_the_table_and_bars(): void {
		AnalyticsFixture::seed_small();
		foreach ( array( '7d', '30d', '90d', '12m' ) as $preset ) {
			$html  = $this->render( $preset );
			$range = Query::range( $preset );
			$days  = ( new Query() )->days( $range['from'], $range['to'] );
			preg_match( '/id="perfanalytics-days".*?<\/table>/s', $html, $table );
			preg_match_all( '/<tr><td>[\d-]+<\/td><td>([\d,]+)<\/td><\/tr>/', $table[0], $rows );
			$sum = array_sum( array_map( fn( $v ) => (int) str_replace( ',', '', $v ), $rows[1] ) );
			$this->assertCount( count( $days ), $rows[1], $preset );
			$this->assertSame( count( $days ), substr_count( $html, '<rect ' ), $preset );
			$this->assertStringContainsString( number_format_i18n( $sum ) . ' views', $html, $preset );
			$this->assertSame( 20, substr_count( $this->list_html( $html, 'Top pages' ), '<tr><td>' ), $preset );
			$this->assertSame( 9, substr_count( $this->list_html( $html, 'Top referrers' ), '<tr><td>' ), $preset );
		}
	}

	private function list_html( string $html, string $caption ): string {
		preg_match( '/<caption>' . $caption . '<\/caption>.*?<\/table>/s', $html, $m );
		return $m[0];
	}

	public function test_top_pages_are_ordered_by_views_descending(): void {
		AnalyticsFixture::seed_small();
		preg_match_all( '/<tr><td>[^<]*<\/td><td>([\d,]+)<\/td>/', $this->list_html( $this->render( '90d' ), 'Top pages' ), $m );
		$views  = array_map( fn( $v ) => (int) str_replace( ',', '', $v ), $m[1] );
		$sorted = $views;
		rsort( $sorted );
		$this->assertSame( $sorted, $views );
	}

	public function test_empty_state_and_vocabulary(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'Counting has started.', $html );
		$this->assertStringContainsString( 'private-analytics-no-views', $html );
		AnalyticsFixture::seed_small();
		foreach ( array( $html, $this->render( '30d' ) ) as $page ) {
			$text = str_ireplace( 'Logged-in users are not counted', '', wp_strip_all_tags( preg_replace( '/<form.*?<\/form>/s', '', $page ) ) );
			$this->assertDoesNotMatchRegularExpression( '/visitor|user/i', $text );
		}
	}

	public function test_editor_gets_403_and_no_menu_entry(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( current_user_can( AnalyticsScreen::capability() ) );
		$level = ob_get_level();
		try {
			$this->render();
			$this->fail( 'Expected a 403.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
	}

	public function test_capability_filter_lets_an_editor_in(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		add_filter( 'perfanalytics_view_capability', fn() => 'edit_posts' );
		$this->assertTrue( current_user_can( AnalyticsScreen::capability() ) );
		$this->assertStringContainsString( 'Overview', $this->render() );
	}

	public function test_overview_runs_at_most_eight_queries_on_the_large_fixture(): void {
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$count  = 0;
		$tables = array_values( Tables::names() );
		$filter = function ( $sql ) use ( &$count, $tables ) {
			if ( false !== stripos( $sql, 'information_schema' ) || array_filter( $tables, fn( $t ) => false !== strpos( $sql, $t ) ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$this->render( '30d' );
		remove_filter( 'query', $filter );
		$this->assertLessThanOrEqual( 8, $count );
		$this->assertGreaterThan( 0, $count );
	}

	public function test_stylesheet_only_on_this_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		AnalyticsScreen::add_menu();
		$hook = get_plugin_page_hookname( AnalyticsScreen::SLUG, 'index.php' );
		AnalyticsScreen::enqueue( 'index.php' );
		AnalyticsScreen::enqueue( 'edit.php' );
		$this->assertFalse( wp_style_is( 'perfanalytics-admin', 'enqueued' ) );
		AnalyticsScreen::enqueue( $hook );
		$this->assertTrue( wp_style_is( 'perfanalytics-admin', 'enqueued' ) );
	}
}
