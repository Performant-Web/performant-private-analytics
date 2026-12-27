<?php
/**
 * Report\Query: totals, days, top lists and size for a range (SPEC §8 F3, §10, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables (see TablesSchemaTest), so EXPLAIN and information_schema see them.
 */
class ReportQueryTest extends WP_UnitTestCase {

	/**
	 * The object under test.
	 *
	 * @var Query
	 */
	private Query $query;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		$this->query = new Query();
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

	private static function today(): DateTimeImmutable {
		return new DateTimeImmutable( 'today', wp_timezone() );
	}

	/**
	 * The five ranges the screen offers.
	 *
	 * @return array<string,array{from:string,to:string}>
	 */
	private function ranges(): array {
		$ranges = array();
		foreach ( array( '7d', '30d', '90d', '12m' ) as $preset ) {
			$ranges[ $preset ] = Query::range( $preset );
		}
		$ranges['custom'] = Query::range( 'custom', self::today()->modify( '-50 days' )->format( 'Y-m-d' ), self::today()->modify( '-10 days' )->format( 'Y-m-d' ) );
		return $ranges;
	}

	public function test_presets_end_today_with_the_planned_lengths(): void {
		$today = self::today();
		$this->assertSame(
			array(
				'from' => $today->modify( '-6 days' )->format( 'Y-m-d' ),
				'to'   => $today->format( 'Y-m-d' ),
			),
			Query::range( '7d' )
		);
		$this->assertSame( Query::range( '30d' ), Query::range( '' ) );
		$this->assertSame( $today->modify( '-29 days' )->format( 'Y-m-d' ), Query::range( '30d' )['from'] );
		$this->assertSame( $today->modify( '-89 days' )->format( 'Y-m-d' ), Query::range( '90d' )['from'] );
		$this->assertSame( $today->modify( '-12 months' )->modify( '+1 day' )->format( 'Y-m-d' ), Query::range( '12m' )['from'] );
	}

	public function test_bad_ranges_are_refused(): void {
		$today = self::today();
		$cases = array(
			'from after to'   => array( $today->modify( '-1 day' )->format( 'Y-m-d' ), $today->modify( '-2 days' )->format( 'Y-m-d' ) ),
			'malformed'       => array( '2026-02-30', $today->format( 'Y-m-d' ) ),
			'not a date'      => array( 'yesterday', $today->format( 'Y-m-d' ) ),
			'to after today'  => array( $today->format( 'Y-m-d' ), $today->modify( '+1 day' )->format( 'Y-m-d' ) ),
			'over 120 months' => array( $today->modify( '-120 months' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) ),
			'only one end'    => array( $today->format( 'Y-m-d' ), null ),
		);
		foreach ( $cases as $label => $case ) {
			$range = Query::range( 'custom', $case[0], $case[1] );
			$this->assertInstanceOf( WP_Error::class, $range, $label );
			$this->assertSame( 'perfanalytics_bad_range', $range->get_error_code(), $label );
		}
		$this->assertSame( 'perfanalytics_bad_range', Query::range( '5y' )->get_error_code() );
		$this->assertIsArray( Query::range( 'custom', $today->modify( '-120 months +1 day' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) ) );
	}

	public function test_total_equals_the_sum_of_days_for_every_range(): void {
		AnalyticsFixture::seed_small();
		$previous = null;
		foreach ( $this->ranges() as $label => $range ) {
			$total = $this->query->total( $range['from'], $range['to'] );
			$days  = $this->query->days( $range['from'], $range['to'] );
			$this->assertGreaterThan( 0, $total, $label );
			$this->assertSame( $total, array_sum( $days ), $label );

			$expected = array();
			$day      = new DateTimeImmutable( $range['from'] );
			while ( $day->format( 'Y-m-d' ) <= $range['to'] ) {
				$expected[] = $day->format( 'Y-m-d' );
				$day        = $day->modify( '+1 day' );
			}
			$this->assertSame( $expected, array_keys( $days ), $label );
			if ( 'custom' !== $label && null !== $previous ) {
				$this->assertGreaterThanOrEqual( $previous, $total, "{$label} is wider, so never smaller" );
			}
			$previous = $total;
		}
		$narrow = $this->ranges()['custom'];
		$this->assertLessThanOrEqual( $this->query->total( ...array_values( Query::range( '90d' ) ) ), $this->query->total( $narrow['from'], $narrow['to'] ) );
	}

	public function test_lists_are_ordered_paged_and_clamped(): void {
		AnalyticsFixture::seed_large( 0.01 );
		$range = Query::range( '90d' );
		// The fixture has 8 domains; add enough for more than 100 referrers.
		$extra = array();
		for ( $i = 0; $i < 120; $i++ ) {
			$extra[] = array( $range['to'], "extra{$i}.example.test", 1 + $i % 7 );
		}
		Tables::upsert_referrer_days( $extra );
		$lists = array(
			'pages'     => 'path',
			'referrers' => 'domain',
		);
		foreach ( $lists as $method => $key ) {
			$first  = $this->query->$method( $range['from'], $range['to'], 1, 20 );
			$second = $this->query->$method( $range['from'], $range['to'], 2, 20 );
			$this->assertCount( 20, $first['rows'], $method );
			$this->assertTrue( $first['more'], $method );
			$this->assertSame( array(), array_intersect( array_column( $first['rows'], $key ), array_column( $second['rows'], $key ) ), $method );

			$all = $this->query->$method( $range['from'], $range['to'], 1, 101 );
			$this->assertCount( 100, $all['rows'], "{$method} per_page 101 is clamped to 100" );
			$this->assertSame( array_merge( $first['rows'], $second['rows'] ), array_slice( $all['rows'], 0, 40 ), $method );
			$this->assert_ordered( $all['rows'], $key, $method );
		}
	}

	private function assert_ordered( array $rows, string $key, string $label ): void {
		$count = count( $rows );
		for ( $i = 1; $i < $count; $i++ ) {
			$a = $rows[ $i - 1 ];
			$b = $rows[ $i ];
			$this->assertTrue( $a['views'] > $b['views'] || ( $a['views'] === $b['views'] && strcmp( $a[ $key ], $b[ $key ] ) < 0 ), "{$label} row {$i}" );
		}
	}

	public function test_ties_break_by_name_in_byte_order(): void {
		$day = self::today()->modify( '-1 day' )->format( 'Y-m-d' );
		Tables::upsert_referrer_days( array( array( $day, 'b.example.test', 5 ), array( $day, 'a.example.test', 5 ), array( $day, 'a-b.example.test', 5 ), array( $day, '(direct)', 9 ) ) );
		$list = $this->query->referrers( $day, $day );
		$this->assertSame( array( '(direct)', 'a-b.example.test', 'a.example.test', 'b.example.test' ), array_column( $list['rows'], 'domain' ) );
		$this->assertFalse( $list['more'] );
	}

	public function test_a_range_with_no_rows_is_all_zero(): void {
		AnalyticsFixture::seed_small();
		$from = self::today()->modify( '-400 days' )->format( 'Y-m-d' );
		$to   = self::today()->modify( '-390 days' )->format( 'Y-m-d' );
		$this->assertSame( 0, $this->query->total( $from, $to ) );
		$days = $this->query->days( $from, $to );
		$this->assertCount( 11, $days );
		$this->assertSame( array( 0 ), array_values( array_unique( $days ) ) );
		$empty = array(
			'rows' => array(),
			'more' => false,
		);
		$this->assertSame( $empty, $this->query->pages( $from, $to ) );
		$this->assertSame( $empty, $this->query->referrers( $from, $to ) );
	}

	public function test_missing_tables_give_errors_not_warnings(): void {
		$this->drop_all();
		$range   = Query::range( '30d' );
		$results = array(
			'total'     => $this->query->total( $range['from'], $range['to'] ),
			'days'      => $this->query->days( $range['from'], $range['to'] ),
			'pages'     => $this->query->pages( $range['from'], $range['to'] ),
			'referrers' => $this->query->referrers( $range['from'], $range['to'] ),
			'size'      => $this->query->size(),
		);
		foreach ( $results as $method => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $method );
			$this->assertSame( 'perfanalytics_query_failed', $result->get_error_code(), $method );
		}
	}

	public function test_size_reports_rows_and_bytes(): void {
		AnalyticsFixture::seed_small();
		$size = $this->query->size();
		$this->assertIsArray( $size );
		$this->assertGreaterThan( 0, $size['bytes'] );
		$this->assertGreaterThanOrEqual( 0, $size['rows'] );
	}

	public function test_the_screen_reads_fit_the_budget_and_use_an_index(): void {
		global $wpdb;
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$range   = Query::range( '30d' );
		$queries = array();
		$capture = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $capture );
		$this->query->total( $range['from'], $range['to'] );
		$this->query->days( $range['from'], $range['to'] );
		$this->query->pages( $range['from'], $range['to'] );
		$this->query->referrers( $range['from'], $range['to'] );
		$this->query->size();
		remove_filter( 'query', $capture );

		$this->assertLessThanOrEqual( 5, count( $queries ) );
		$names     = Tables::names();
		$day_range = array_filter( $queries, static fn( $sql ) => str_contains( $sql, 'day BETWEEN' ) );
		$this->assertCount( 4, $day_range );
		foreach ( $day_range as $sql ) {
			foreach ( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( in_array( $row['table'], array( 'd', $names['page_days'], $names['referrer_days'] ), true ) ) {
					$this->assertNotNull( $row['key'], "EXPLAIN {$sql}" );
				}
			}
		}
	}

	public function test_notfound_list_search_total_and_visibility(): void {
		$today = self::today();
		$in    = $today->modify( '-5 days' )->format( 'Y-m-d' );
		$out   = $today->modify( '-40 days' )->format( 'Y-m-d' );
		$data  = array(
			'(search)' => array(
				$in  => 4,
				$out => 9,
			),
			'/old'     => array(
				$out => 99,
			),
		);
		for ( $i = 0; $i < 25; $i++ ) {
			$data[ sprintf( '/m%02d', $i ) ] = array( $in => 10 );
		}
		$range = Query::range( '30d' );

		$this->assertFalse( $this->query->has_notfound_data() );
		$this->assertSame( 0, $this->query->searches( $range['from'], $range['to'] ) );
		$this->assertFalse( $this->query->shows_notfound() );
		update_option( 'perfanalytics_count_other', '1' );
		$this->assertTrue( $this->query->shows_notfound() );
		update_option( 'perfanalytics_count_other', '0' );

		AnalyticsFixture::insert_notfound( $data );
		$this->assertTrue( $this->query->has_notfound_data() );
		$this->assertTrue( $this->query->shows_notfound() );
		$this->assertSame( 4, $this->query->searches( $range['from'], $range['to'] ) );

		$page = $this->query->notfound( $range['from'], $range['to'] );
		$this->assertCount( 20, $page['rows'] );
		$this->assertTrue( $page['more'] );
		$this->assertSame( '/m00', $page['rows'][0]['path'] );
		$this->assertSame( 10, $page['rows'][0]['views'] );
		$names = array_column( $page['rows'], 'path' );
		$this->assertNotContains( '(search)', $names );
		$this->assertNotContains( '/old', $names );
		$second = $this->query->notfound( $range['from'], $range['to'], 2 );
		$this->assertCount( 5, $second['rows'] );
		$this->assertFalse( $second['more'] );
	}

	public function test_notfound_reads_use_an_index(): void {
		global $wpdb;
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$names = Tables::names();
		$day   = self::today()->modify( '-3 days' )->format( 'Y-m-d' );
		AnalyticsFixture::insert_notfound( array( '(search)' => array( $day => 1 ) ), 900000 );
		$rows = array();
		for ( $i = 1; $i <= 100000; $i++ ) {
			$rows[] = sprintf( "('%s',%d,1)", gmdate( 'Y-m-d', strtotime( $day ) - ( $i % 700 ) * 86400 ), $i );
		}
		foreach ( array_chunk( $rows, 5000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$names['notfound_days']} (day,path_id,views) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB
		}
		$range   = Query::range( '30d' );
		$queries = array();
		$capture = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $capture );
		$this->query->notfound( $range['from'], $range['to'] );
		$this->query->searches( $range['from'], $range['to'] );
		remove_filter( 'query', $capture );
		$this->assertCount( 2, $queries );
		foreach ( $queries as $sql ) {
			foreach ( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
				$this->assertNotSame( 'ALL', $row['type'], "EXPLAIN {$sql}" );
			}
		}
	}
}
