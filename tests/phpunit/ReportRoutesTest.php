<?php
/**
 * Report\Routes: GET /report (SPEC §8 F3, §9, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables, as in ReportQueryTest.
 */
class ReportRoutesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Dispatch GET /report.
	 *
	 * @param array<string,mixed> $params   Query args.
	 * @param int|null            $per_page Rows per page, if any.
	 */
	private function get( array $params, ?int $per_page = null ): WP_REST_Response {
		if ( null !== $per_page ) {
			$params['per_page'] = $per_page;
		}
		$request = new WP_REST_Request( 'GET', '/performant-private-analytics/v1/report' );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	public function test_every_section_answers_with_its_shape(): void {
		AnalyticsFixture::seed_small();
		$totals = $this->get( array( 'section' => 'totals' ) );
		$days   = $this->get( array( 'section' => 'days' ) );
		$pages  = $this->get( array( 'section' => 'pages' ), 5 );
		$refs   = $this->get( array( 'section' => 'referrers' ), 5 );
		foreach ( array( $totals, $days, $pages, $refs ) as $response ) {
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		}
		$this->assertSame( array( 'from', 'to', 'views' ), array_keys( $totals->get_data() ) );
		$this->assertGreaterThan( 0, $totals->get_data()['views'] );
		$this->assertCount( 30, $days->get_data()['days'] );
		$this->assertSame( array( 'day', 'views' ), array_keys( $days->get_data()['days'][0] ) );
		$this->assertSame( $totals->get_data()['views'], array_sum( array_column( $days->get_data()['days'], 'views' ) ) );
		$this->assertSame( array( 'from', 'to', 'rows', 'more' ), array_keys( $pages->get_data() ) );
		$this->assertCount( 5, $pages->get_data()['rows'] );
		$this->assertSame( array( 'path', 'views' ), array_keys( $pages->get_data()['rows'][0] ) );
		$this->assertTrue( $pages->get_data()['more'] );
		$this->assertSame( array( 'domain', 'views' ), array_keys( $refs->get_data()['rows'][0] ) );
	}

	public function test_notfound_section_has_rows_more_and_searches(): void {
		AnalyticsFixture::seed_small();
		$this->seed_notfound( 3, 35 );
		$data = $this->get( array( 'section' => 'notfound' ), 2 )->get_data();
		$this->assertSame( array( 'from', 'to', 'rows', 'more', 'searches' ), array_keys( $data ) );
		$this->assertCount( 2, $data['rows'] );
		$this->assertTrue( $data['more'] );
		$this->assertSame( 35, $data['searches'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get( array( 'section' => 'notfound' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			400,
			$this->get(
				array(
					'section' => 'notfound',
					'range'   => 'custom',
					'from'    => '2026-02-10',
					'to'      => '2026-02-01',
				)
			)->get_status()
		);
	}

	/**
	 * Not-found rows for yesterday: $paths paths, and "(search)" with $searches views.
	 *
	 * @param int $paths    Distinct 404 paths.
	 * @param int $searches Views of "(search)".
	 */
	private function seed_notfound( int $paths, int $searches ): void {
		$day  = ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
		$data = array( '(search)' => array( $day => $searches ) );
		for ( $i = 0; $i < $paths; $i++ ) {
			$data[ "/missing-{$i}" ] = array( $day => 10 + $i );
		}
		AnalyticsFixture::insert_notfound( $data, 1000 );
	}

	public function test_capability_and_filter(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->get( array( 'section' => 'totals' ) )->get_status() );
		add_filter(
			'perfanalytics_view_capability',
			static fn() => 'edit_posts'
		);
		$this->assertSame( 200, $this->get( array( 'section' => 'totals' ) )->get_status() );
		remove_all_filters( 'perfanalytics_view_capability' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get( array( 'section' => 'totals' ) )->get_status() );
	}

	public function test_bad_arguments_are_400(): void {
		$custom = array(
			'section' => 'totals',
			'range'   => 'custom',
		);
		$cases  = array(
			'section'              => array( 'section' => 'foo' ),
			'no section'           => array(),
			'from > to'            => $custom + array(
				'from' => '2026-02-10',
				'to'   => '2026-02-01',
			),
			'custom without dates' => $custom,
		);
		$this->assertSame( 400, $this->get( array( 'section' => 'pages' ), 101 )->get_status(), 'per_page' );
		foreach ( $cases as $label => $params ) {
			$this->assertSame( 400, $this->get( $params )->get_status(), $label );
		}
	}

	public function test_missing_tables_are_a_500(): void {
		$this->drop_all();
		foreach ( array( 'totals', 'days', 'pages', 'referrers', 'notfound' ) as $section ) {
			$response = $this->get( array( 'section' => $section ) );
			$this->assertSame( 500, $response->get_status(), $section );
			$this->assertSame( 'perfanalytics_query_failed', $response->get_data()['code'], $section );
		}
	}
}
