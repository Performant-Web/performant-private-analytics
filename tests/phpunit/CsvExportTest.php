<?php
/**
 * Export\Csv: the pages and referrers downloads (SPEC §8 F5, §13).
 *
 * @package Performant\PrivateAnalytics
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, Generic.CodeAnalysis.AssignmentInCondition, WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Export\Csv;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Admin\Tools;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use RuntimeException;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables (see TablesSchemaTest).
 */
class CsvExportTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
	}

	public function tear_down() {
		$_POST = array();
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
	 * Export to memory and parse.
	 *
	 * @param string                       $type  pages or referrers.
	 * @param array{from:string,to:string} $range Range.
	 * @return string[][]
	 */
	private function export( string $type, array $range ): array {
		$out = fopen( 'php://temp', 'w+' );
		$this->assertTrue( Csv::write( $out, $type, $range['from'], $range['to'] ) );
		rewind( $out );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $out, 0, ',', '"', '' ) ) ) {
			$rows[] = $row;
		}
		fclose( $out );
		return $rows;
	}

	public function test_pages_csv_matches_the_range(): void {
		AnalyticsFixture::seed_small();
		$range = Query::range( '30d' );
		$rows  = $this->export( 'pages', $range );

		$this->assertSame( array( 'date', 'path', 'views' ), array_shift( $rows ) );
		$this->assertCount( 20 * 29, $rows, 'the fixture ends yesterday: 29 days of 20 pages' );
		$this->assertSame( ( new Query() )->total( $range['from'], $range['to'] ), array_sum( array_column( $rows, 2 ) ) + 0 );
		$sorted = $rows;
		usort( $sorted, static fn( $a, $b ) => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		$this->assertSame( $sorted, $rows, 'ordered by date then path' );
		foreach ( $rows as $row ) {
			$this->assertGreaterThanOrEqual( $range['from'], $row[0] );
			$this->assertLessThanOrEqual( $range['to'], $row[0] );
		}
	}

	public function test_referrers_csv_matches_the_range(): void {
		AnalyticsFixture::seed_small();
		$range = Query::range( '7d' );
		$rows  = $this->export( 'referrers', $range );

		$this->assertSame( array( 'date', 'referrer', 'views' ), array_shift( $rows ) );
		global $wpdb;
		$table = Tables::names()['referrer_days'];
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE day BETWEEN %s AND %s", $range['from'], $range['to'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertGreaterThan( 0, $count );
		$this->assertCount( $count, $rows );
		$sum = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(views) FROM {$table} WHERE day BETWEEN %s AND %s", $range['from'], $range['to'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( $sum, array_sum( array_column( $rows, 2 ) ) + 0 );
	}

	public function test_formula_cells_are_guarded_and_normal_cells_are_not(): void {
		global $wpdb;
		$names = Tables::names();
		$wpdb->query( "INSERT INTO {$names['paths']} (id,path) VALUES (1,'/a/')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$day = ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
		$wpdb->query( "INSERT INTO {$names['page_days']} (day,path_id,views) VALUES ('{$day}',1,3)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['referrer_days']} (day,domain,views) VALUES ('{$day}','-x.test',1),('{$day}','=evil.test',1),('{$day}','news.example.test',1)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$range = Query::range( '7d' );

		$this->assertSame( '/a/', $this->export( 'pages', $range )[1][1] );
		$domains = array_column( array_slice( $this->export( 'referrers', $range ), 1 ), 1 );
		$this->assertEqualsCanonicalizing( array( "'-x.test", "'=evil.test", 'news.example.test' ), $domains );
	}

	public function test_refused_without_the_capability_or_the_nonce(): void {
		add_filter( 'wp_die_handler', static fn() => static fn( $message, $title, $args ) => throw new RuntimeException( 'died ' . $args['response'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$_POST = array(
			'type'     => 'pages',
			'range'    => '30d',
			'_wpnonce' => wp_create_nonce( Csv::ACTION ),
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expect_refusal( 403 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['_wpnonce'] = '';
		$this->expect_refusal( 403 );
	}

	private function expect_refusal( int $status ): void {
		ob_start();
		try {
			Csv::handle();
			$this->fail( 'expected a refusal' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'died ' . $status, $e->getMessage() );
		} finally {
			$this->assertSame( '', ob_get_clean(), 'nothing is printed, so no header row either' );
		}
	}

	public function test_bad_type_or_range_is_refused_with_400(): void {
		add_filter( 'wp_die_handler', static fn() => static fn( $message, $title, $args ) => throw new RuntimeException( 'died ' . $args['response'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$nonce = wp_create_nonce( Csv::ACTION );

		$_POST = array(
			'type'     => 'orders',
			'range'    => '30d',
			'_wpnonce' => $nonce,
		);
		$this->expect_refusal( 400 );

		$_POST = array(
			'type'     => 'pages',
			'from'     => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ),
			'to'       => ( new \DateTimeImmutable( '-10 days', wp_timezone() ) )->format( 'Y-m-d' ),
			'_wpnonce' => $nonce,
		);
		$this->expect_refusal( 400 );
	}

	public function test_missing_tables_are_refused_with_500(): void {
		add_filter( 'wp_die_handler', static fn() => static fn( $message, $title, $args ) => throw new RuntimeException( 'died ' . $args['response'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->drop_all();
		$_POST = array(
			'type'     => 'referrers',
			'range'    => '7d',
			'_wpnonce' => wp_create_nonce( Csv::ACTION ),
		);
		$this->expect_refusal( 500 );
	}

	public function test_a_failed_batch_ends_the_file_with_an_incomplete_row(): void {
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$range = array(
			'from' => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->modify( '-729 days' )->format( 'Y-m-d' ),
			'to'   => ( new \DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' ),
		);
		$reads = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$reads ) {
				if ( false !== strpos( $sql, 'LIMIT 1000' ) && 2 === ++$reads ) {
					return 'SELECT * FROM performant_no_such_table_for_test';
				}
				return $sql;
			}
		);
		$out = fopen( 'php://temp', 'w+' );
		$this->assertFalse( Csv::write( $out, 'pages', $range['from'], $range['to'] ) );
		rewind( $out );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $out, 0, ',', '"', '' ) ) ) {
			$rows[] = $row;
		}
		fclose( $out );

		$this->assertSame( array( 'date', 'path', 'views' ), $rows[0] );
		$this->assertGreaterThan( 1, count( $rows ), 'the first batch is written' );
		$this->assertSame(
			array( '# Export incomplete: reading the analytics tables failed. Try again.', '', '' ),
			end( $rows )
		);
	}

	public function test_large_fixture_streams_in_batches(): void {
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$range = array(
			'from' => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->modify( '-729 days' )->format( 'Y-m-d' ),
			'to'   => ( new \DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' ),
		);
		global $wpdb;
		$table = Tables::names()['page_days'];
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$batches = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$batches ) {
				if ( false !== strpos( $sql, 'LIMIT 1000' ) ) {
					++$batches;
				}
				return $sql;
			}
		);
		$out = fopen( 'php://temp', 'w+' );
		// memory_reset_peak_usage() is PHP 8.2+; the plugin supports 8.0. Without it, measure from the peak so far.
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$peak_before = memory_get_peak_usage();
		$this->assertTrue( Csv::write( $out, 'pages', $range['from'], $range['to'] ) );
		$rise = memory_get_peak_usage() - $peak_before;
		fclose( $out );

		$this->assertLessThan( 8 * 1024 * 1024, $rise );
		$this->assertGreaterThanOrEqual( (int) ceil( $total / 1000 ), $batches );
		$this->assertLessThanOrEqual( (int) ceil( $total / 1000 ) + 1, $batches );
	}

	public function test_notfound_csv_lists_the_days_and_paths_without_search(): void {
		AnalyticsFixture::seed_notfound_small();
		AnalyticsFixture::insert_notfound( array( '=evil' => array( ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ) => 1 ) ), 800100 );
		$range = Query::range( '30d' );
		$rows  = $this->export( 'notfound', $range );

		$this->assertSame( array( 'date', 'path', 'views' ), array_shift( $rows ) );
		$this->assertCount( 3 * 29 + 1, $rows, 'three paths over the 29 days of the 30d range, the (search) row left out, and =evil once' );
		$this->assertSame( array(), array_filter( $rows, static fn( $r ) => '(search)' === $r[1] ) );
		$this->assertContains( "'=evil", array_column( $rows, 1 ), 'a path starting = is guarded' );
		// Order by the path as stored: the guard's leading quote is not part of it.
		$keys   = array_map( static fn( $r ) => array( $r[0], preg_replace( "/^'(?==)/", '', $r[1] ) ), $rows );
		$sorted = $keys;
		usort( $sorted, static fn( $a, $b ) => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		$this->assertSame( $sorted, $keys, 'ordered by date then path' );
	}

	public function test_notfound_csv_streams_the_large_fixture(): void {
		AnalyticsFixture::seed_notfound_large( 100000 );
		$range = array(
			'from' => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->modify( '-729 days' )->format( 'Y-m-d' ),
			'to'   => ( new \DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' ),
		);
		global $wpdb;
		$table = Tables::names()['notfound_days'];
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = fopen( 'php://temp', 'w+' );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$peak_before = memory_get_peak_usage();
		$this->assertTrue( Csv::write( $out, 'notfound', $range['from'], $range['to'] ) );
		$rise = memory_get_peak_usage() - $peak_before;
		rewind( $out );
		$lines = 0;
		while ( false !== fgets( $out ) ) {
			++$lines;
		}
		fclose( $out );

		$this->assertSame( $total + 1, $lines, 'one line per row and the header' );
		$this->assertLessThan( 8 * 1024 * 1024, $rise );
	}

	public function test_tools_offers_the_notfound_export_only_when_it_is_shown(): void {
		$has_button = static function (): bool {
			ob_start();
			Tools::render();
			return false !== strpos( (string) ob_get_clean(), 'value="notfound"' );
		};
		$this->assertFalse( $has_button(), 'setting off, no rows' );

		AnalyticsFixture::insert_notfound( array( '/gone/' => array( ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ) => 1 ) ) );
		$this->assertTrue( $has_button(), 'setting off, rows present' );

		$this->drop_all();
		Tables::install();
		update_option( 'perfanalytics_count_other', '1', true );
		$this->assertTrue( $has_button(), 'setting on' );
	}
}
