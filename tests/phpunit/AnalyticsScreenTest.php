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

	public function test_editor_gets_403(): void {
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

	/**
	 * Runs add_menu() on a clean $submenu and returns the slugs listed under Dashboard.
	 */
	private function dashboard_menu_slugs(): array {
		global $submenu;
		$saved   = $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- add_menu() reads the menu global; restored below.
		AnalyticsScreen::add_menu();
		$slugs   = array_column( $submenu['index.php'] ?? array(), 2 );
		$submenu = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back what was there.
		return $slugs;
	}

	public function test_editor_has_no_menu_entry_and_the_filter_adds_it(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNotContains( AnalyticsScreen::SLUG, $this->dashboard_menu_slugs() );
		add_filter( 'perfanalytics_view_capability', fn() => 'edit_posts' );
		$this->assertContains( AnalyticsScreen::SLUG, $this->dashboard_menu_slugs() );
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

	public function test_notfound_is_hidden_when_off_and_empty(): void {
		AnalyticsFixture::seed_small();
		$html = $this->render( '30d' );
		$this->assertStringNotContainsString( 'Not found', $html );
		$this->assertStringNotContainsString( 'Searches:', $html );
	}

	public function test_notfound_list_and_searches_with_the_setting_on(): void {
		update_option( 'perfanalytics_count_other', '1' );
		AnalyticsFixture::seed_small();
		AnalyticsFixture::seed_notfound_small();
		$html = $this->render( '30d' );
		$this->assertStringContainsString( '<caption>Not found</caption>', $html );
		$this->assertStringContainsString( '/old-page/', $html );
		$this->assertLessThan( strpos( $html, '/missing/' ), strpos( $html, '/old-page/' ) );
		$this->assertStringNotContainsString( '(search)', $html );
		$to     = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' );
		$from   = ( new \DateTimeImmutable( '29 days ago', wp_timezone() ) )->format( 'Y-m-d' );
		$expect = ( new Query() )->searches( $from, $to );
		$this->assertGreaterThan( 0, $expect );
		$this->assertStringContainsString( 'Searches: ' . number_format_i18n( $expect ), $html );
		delete_option( 'perfanalytics_count_other' );
	}

	public function test_notfound_views_alone_leave_the_empty_state(): void {
		AnalyticsFixture::seed_notfound_small();
		$html = $this->render( '30d' );
		$this->assertStringNotContainsString( 'Counting has started.', $html );
		$this->assertStringContainsString( '/old-page/', $html );
	}

	public function test_notfound_is_still_shown_after_the_setting_is_turned_off(): void {
		AnalyticsFixture::seed_small();
		AnalyticsFixture::seed_notfound_small();
		$this->assertStringContainsString( '<caption>Not found</caption>', $this->render( '30d' ) );
	}

	public function test_notfound_empty_state_links_to_settings(): void {
		update_option( 'perfanalytics_count_other', '1' );
		AnalyticsFixture::seed_small();
		$html = $this->render( '30d' );
		$this->assertStringContainsString( 'No pages not found were counted in this range.', $html );
		$this->assertStringContainsString( 'tab=settings', $html );
		$this->assertStringContainsString( 'Searches: 0', $html );
		delete_option( 'perfanalytics_count_other' );
	}

	public function test_overview_with_notfound_runs_at_most_nine_queries_and_every_one_uses_an_index(): void {
		global $wpdb;
		update_option( 'perfanalytics_count_other', '1' );
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		AnalyticsFixture::seed_notfound_large();
		$queries = array();
		$tables  = array_values( Tables::names() );
		$filter  = function ( $sql ) use ( &$queries, $tables ) {
			if ( false !== stripos( $sql, 'information_schema' ) || array_filter( $tables, fn( $t ) => false !== strpos( $sql, $t ) ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$html = $this->render( '30d' );
		remove_filter( 'query', $filter );
		delete_option( 'perfanalytics_count_other' );
		$this->assertStringContainsString( '<caption>Not found</caption>', $html );
		$this->assertLessThanOrEqual( 9, count( $queries ) );
		foreach ( $queries as $sql ) {
			if ( 0 !== stripos( ltrim( $sql ), 'SELECT' ) || false !== stripos( $sql, 'information_schema' ) || false !== stripos( $sql, 'SHOW ' ) ) {
				continue;
			}
			$plan = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( $plan as $row ) {
				if ( 1 === preg_match( '/no matching row|impossible/i', (string) ( $row['Extra'] ?? '' ) ) ) {
					continue; // A constant lookup that found nothing, such as "(search)" on a site with none.
				}
				$this->assertNotEmpty( $row['key'] ?? null, 'No index for: ' . $sql );
			}
		}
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

	private function render_with( array $get ): string {
		$_GET = $get;
		ob_start();
		AnalyticsScreen::render();
		return (string) ob_get_clean();
	}

	public function test_show_more_appears_with_over_twenty_paths_and_page_two_lists_the_rest(): void {
		AnalyticsFixture::seed_large( 0.0005 ); // 25 paths.
		$first = $this->list_html( $this->render( '90d' ), 'Top pages' );
		$this->assertSame( 20, substr_count( $first, '<tr><td>' ) );
		$this->assertStringContainsString( 'Show more', $this->render( '90d' ) );
		$this->assertStringContainsString( 'pages_page=2', $this->render( '90d' ) );

		$second = $this->render_with(
			array(
				'range'      => '90d',
				'pages_page' => '2',
			)
		);
		$this->assertSame( 25, substr_count( $this->list_html( $second, 'Top pages' ), '<tr><td>' ) );
		$this->assertStringNotContainsString( 'pages_page=3', $second );
		$this->assertStringNotContainsString( 'pages_page=', preg_replace( '/pages_page=2/', '', $second ) );
	}

	public function test_no_show_more_with_twenty_paths(): void {
		AnalyticsFixture::seed_small();
		$this->assertStringNotContainsString( 'perfanalytics-more"', preg_replace( '/class="perfanalytics-more-error"/', '', $this->render( '90d' ) ) );
	}

	public function test_size_line_and_trim_note(): void {
		AnalyticsFixture::seed_small();
		$size = ( new Query() )->size();
		$html = $this->render( '90d' );
		$this->assertStringContainsString( sprintf( 'Stored: about %s rows, %s', number_format_i18n( $size['rows'] ), size_format( $size['bytes'], 1 ) ), $html );
		$this->assertStringNotContainsString( 'were removed', $html );

		$state                   = (array) get_option( 'perfanalytics_state', array() );
		$state['trimmed_before'] = '2025-01-01';
		update_option( 'perfanalytics_state', $state );
		$this->assertStringContainsString( 'Views before ' . date_i18n( get_option( 'date_format' ), strtotime( '2025-01-01 12:00:00 UTC' ) ) . ' were removed', $this->render( '7d' ) );
	}

	public function test_admin_script_is_enqueued_only_on_this_screen(): void {
		AnalyticsScreen::add_menu();
		$hook = get_plugin_page_hookname( AnalyticsScreen::SLUG, 'index.php' );
		wp_dequeue_script( 'perfanalytics-admin' );
		AnalyticsScreen::enqueue( 'tools.php' );
		$this->assertFalse( wp_script_is( 'perfanalytics-admin', 'enqueued' ) );
		AnalyticsScreen::enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfanalytics-admin', 'enqueued' ) );
	}

	public function test_notfound_show_more_appears_with_over_twenty_paths_and_page_two_lists_the_rest(): void {
		$day  = ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
		$data = array();
		for ( $i = 0; $i < 21; $i++ ) {
			// Views fall as $i grows, so the 21st path is last in the list.
			$data[ sprintf( '/gone-%02d/', $i ) ] = array( $day => 100 - $i );
		}
		AnalyticsFixture::insert_notfound( $data, 700001 );

		$first = $this->render( '30d' );
		$this->assertSame( 20, substr_count( $this->list_html( $first, 'Not found' ), '<tr><td>' ) );
		$this->assertStringContainsString( '/gone-00/', $first );
		$this->assertStringNotContainsString( '/gone-20/', $first );
		$this->assertStringContainsString( 'notfound_page=2', $first );

		$second = $this->render_with(
			array(
				'range'         => '30d',
				'notfound_page' => '2',
			)
		);
		$list   = $this->list_html( $second, 'Not found' );
		// Page 2 lists the rows before it too, as the Top pages case does: 21 rows, the 21st last.
		$this->assertSame( 21, substr_count( $list, '<tr><td>' ) );
		$this->assertStringContainsString( '/gone-20/', $list );
		$this->assertLessThan( strpos( $list, '/gone-20/' ), strpos( $list, '/gone-00/' ) );
		$this->assertStringNotContainsString( 'notfound_page=3', $second );
	}

	public function test_overview_with_notfound_rows_and_setting_off_stays_within_nine_queries(): void {
		delete_option( 'perfanalytics_count_other' );
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		AnalyticsFixture::seed_notfound_large();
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
		$this->assertGreaterThan( 0, $count );
		$this->assertLessThanOrEqual( 9, $count, sprintf( 'The Overview ran %d queries with the setting off and not-found rows stored; the budget is 9.', $count ) );
	}
}
