<?php
/**
 * The daily cleanup.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Retention\Cleaner;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Covers Retention\Cleaner on real tables.
 */
class CleanerTest extends WP_UnitTestCase {

	/**
	 * Row counts of each DELETE seen.
	 *
	 * @var int[]
	 */
	private array $deleted = array();

	/**
	 * Whether the last DELETE's count is still to be read.
	 *
	 * @var bool
	 */
	private bool $pending_rows = false;

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		update_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		update_option( 'timezone_string', 'America/Toronto' );
		update_option( 'perfanalytics_retention_months', 24 );
		wp_clear_scheduled_hook( 'perfanalytics_cleanup' );
		$this->deleted = array();
	}

	public function tear_down() {
		$this->drop_all();
		update_option( 'timezone_string', '' );
		delete_option( 'perfanalytics_retention_months' );
		wp_clear_scheduled_hook( 'perfanalytics_cleanup' );
		parent::tear_down();
	}

	private function rows( string $short ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::names()[ $short ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Run with every DELETE's rows_affected recorded.
	 *
	 * @param Cleaner $cleaner The cleaner.
	 */
	private function run_recorded( Cleaner $cleaner ): void {
		global $wpdb;
		$filter = function ( $sql ) use ( $wpdb ) {
			if ( $this->pending_rows ) {
				$this->deleted[]    = (int) $wpdb->rows_affected;
				$this->pending_rows = false;
			}
			if ( 0 === stripos( ltrim( $sql ), 'DELETE' ) ) {
				$this->pending_rows = true;
			}
			return $sql;
		};
		add_filter( 'query', $filter, 20 );
		$cleaner->run();
		remove_filter( 'query', $filter, 20 );
		if ( $this->pending_rows ) {
			$this->deleted[]    = (int) $wpdb->rows_affected;
			$this->pending_rows = false;
		}
	}

	private function ago( string $modifier ): string {
		return ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( $modifier )->format( 'Y-m-d' );
	}

	public function test_old_days_are_deleted_by_retention(): void {
		global $wpdb;
		$names = Tables::names();
		$days  = array( $this->ago( '-25 months' ), $this->ago( '-24 months -1 day' ), $this->ago( '-23 months' ) );
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $days as $day ) {
			$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$day}', 1, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "INSERT INTO {$names['referrer_days']} (day, domain, views) VALUES ('{$day}', 'a.test', 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		( new Cleaner() )->run();
		$this->assertSame( 1, $this->rows( 'page_days' ) );
		$this->assertSame( 1, $this->rows( 'referrer_days' ) );
		$this->assertSame( $days[2], $wpdb->get_var( "SELECT day FROM {$names['page_days']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Whole days go, oldest first.
	 *
	 * @dataProvider caps
	 *
	 * @param string $short Table short name.
	 * @param bool   $page  Whether it is the page-day cap.
	 */
	public function test_cap_removes_oldest_whole_days( string $short, bool $page ): void {
		global $wpdb;
		update_option( 'perfanalytics_retention_months', 120 );
		AnalyticsFixture::seed_large( AnalyticsFixture::default_scale() );
		$table = Tables::names()[ $short ];
		$total = $this->rows( $short );
		$cap   = intdiv( $total, 2 );
		$other = $wpdb->get_results( "SELECT day, COUNT(*) n FROM {$table} GROUP BY day ORDER BY day" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$cleaner = $page ? new Cleaner( $cap, 1000000 ) : new Cleaner( 1000000, $cap );
		$this->run_recorded( $cleaner );

		$this->assertLessThanOrEqual( $cap, $this->rows( $short ) );
		$left   = $wpdb->get_results( "SELECT day, COUNT(*) n FROM {$table} GROUP BY day ORDER BY day" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$oldest = $left[0]->day;
		foreach ( $other as $row ) {
			$kept = array_values( array_filter( $left, fn( $l ) => $l->day === $row->day ) );
			if ( $row->day < $oldest ) {
				$this->assertSame( array(), $kept );
			} else {
				$this->assertSame( (int) $row->n, (int) $kept[0]->n, 'No day is partly removed.' );
			}
		}
		$this->assertSame( $oldest, get_option( 'perfanalytics_state' )['trimmed_before'] );
		$this->assertNotEmpty( $this->deleted );
		$this->assertLessThanOrEqual( 500, max( $this->deleted ) );
	}

	public function caps(): array {
		return array(
			'page days'     => array( 'page_days', true ),
			'referrer days' => array( 'referrer_days', false ),
		);
	}

	public function test_unused_paths_are_deleted(): void {
		global $wpdb;
		$names = Tables::names();
		$day   = $this->ago( '-1 day' );
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/unused'), (2, '/used')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$day}', 2, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( array( '/used' ), $wpdb->get_col( "SELECT path FROM {$names['paths']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A path a flush has just inserted, not yet counted, has a higher id than every counted path, so it survives.
	 */
	public function test_path_inserted_by_a_flush_but_not_yet_counted_survives(): void {
		global $wpdb;
		$names = Tables::names();
		$day   = $this->ago( '-1 day' );
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/used'), (2, '/being-flushed')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$day}', 1, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( array( '/used', '/being-flushed' ), $wpdb->get_col( "SELECT path FROM {$names['paths']} ORDER BY id" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * An orphan older than the newest counted path is still deleted.
	 */
	public function test_older_orphan_below_the_newest_counted_path_is_deleted(): void {
		global $wpdb;
		$names = Tables::names();
		$day   = $this->ago( '-1 day' );
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/old-orphan'), (2, '/used')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$day}', 2, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( array( '/used' ), $wpdb->get_col( "SELECT path FROM {$names['paths']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * With no page-day rows at all there is no bound, so the orphan step deletes nothing.
	 */
	public function test_orphans_wait_when_page_days_is_empty(): void {
		global $wpdb;
		$names = Tables::names();
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/pending')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( array( '/pending' ), $wpdb->get_col( "SELECT path FROM {$names['paths']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '', get_option( 'perfanalytics_state' )['last_error'] );
	}

	public function test_time_budget_queues_one_event_and_the_next_run_finishes(): void {
		global $wpdb;
		$names = Tables::names();
		$old   = $this->ago( '-30 months' );
		$rows  = array();
		for ( $i = 1; $i <= 1200; $i++ ) {
			$rows[] = "('{$old}', {$i}, 1)"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner( 1000000, 500000, 0 ) )->run();
		$this->assertSame( 700, $this->rows( 'page_days' ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfanalytics_cleanup' ) );
		( new Cleaner( 1000000, 500000, 0 ) )->run();
		$this->assertSame( 200, $this->rows( 'page_days' ) );
		$this->assertCount( 1, _get_cron_array() ? array_filter( _get_cron_array(), fn( $e ) => isset( $e['perfanalytics_cleanup'] ) ) : array() );
		( new Cleaner() )->run();
		$this->assertSame( 0, $this->rows( 'page_days' ) );
	}

	public function test_bad_retention_acts_as_24_months(): void {
		global $wpdb;
		$names = Tables::names();
		$old   = $this->ago( '-25 months' );
		$new   = $this->ago( '-23 months' );
		foreach ( array( 'abc', 0 ) as $bad ) {
			update_option( 'perfanalytics_retention_months', $bad );
			$wpdb->query( "TRUNCATE TABLE {$names['page_days']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$old}', 1, 1), ('{$new}', 1, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			( new Cleaner() )->run();
			$this->assertSame( 1, $this->rows( 'page_days' ) );
		}
	}

	public function test_not_found_rows_older_than_retention_are_deleted(): void {
		global $wpdb;
		update_option( 'perfanalytics_retention_months', 1 );
		$names = Tables::names();
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/old-404'), (2, '/new-404')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['notfound_days']} (day, path_id, views) VALUES ('{$this->ago( '-2 months' )}', 1, 1), ('{$this->ago( '-1 day' )}', 2, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( 1, $this->rows( 'notfound_days' ) );
		$this->assertSame( $this->ago( '-1 day' ), $wpdb->get_var( "SELECT day FROM {$names['notfound_days']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Whole days go, oldest first, and a not-found trim leaves the page-list note (trimmed_before) alone.
	 */
	public function test_not_found_cap_removes_oldest_whole_days_without_a_note(): void {
		global $wpdb;
		$names  = Tables::names();
		$values = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$values[] = "({$i}, '/404-{$i}')";
		}
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array( '-3 days', '-2 days', '-1 day' ) as $modifier ) {
			$day    = $this->ago( $modifier );
			$values = array();
			for ( $i = 1; $i <= 5; $i++ ) {
				$values[] = "('{$day}', {$i}, 1)";
			}
			$wpdb->query( "INSERT INTO {$names['notfound_days']} (day, path_id, views) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		$this->run_recorded( new Cleaner( 1000000, 500000, 20, 10 ) );
		$this->assertSame( 10, $this->rows( 'notfound_days' ) );
		$this->assertSame( $this->ago( '-2 days' ), $wpdb->get_var( "SELECT MIN(day) FROM {$names['notfound_days']}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '', get_option( 'perfanalytics_state' )['trimmed_before'] );
		$this->assertLessThanOrEqual( 500, max( $this->deleted ) );
	}

	/**
	 * A path only a not-found row uses is kept; a path no row uses is deleted.
	 */
	public function test_path_used_only_by_not_found_is_kept_and_unused_path_is_deleted(): void {
		global $wpdb;
		$names = Tables::names();
		$day   = $this->ago( '-1 day' );
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES (1, '/404-only'), (2, '/unused'), (3, '/used')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['notfound_days']} (day, path_id, views) VALUES ('{$day}', 1, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$names['page_days']} (day, path_id, views) VALUES ('{$day}', 3, 1)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		( new Cleaner() )->run();
		$this->assertSame( array( '/404-only', '/used' ), $wpdb->get_col( "SELECT path FROM {$names['paths']} ORDER BY id" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * 100,000 kept plus 1,000 extra not-found rows over 101 days: the oldest whole day goes, and the table ends at or under the cap.
	 */
	public function test_large_not_found_table_is_trimmed_to_the_default_cap(): void {
		global $wpdb;
		$names  = Tables::names();
		$values = array();
		for ( $i = 1; $i <= 1000; $i++ ) {
			$values[] = "({$i}, '/404-" . $i . "')";
		}
		$wpdb->query( "INSERT INTO {$names['paths']} (id, path) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		for ( $d = 1; $d <= 101; $d++ ) {
			$day    = $this->ago( "-{$d} days" );
			$values = array();
			for ( $i = 1; $i <= 1000; $i++ ) {
				$values[] = "('{$day}', {$i}, 1)";
			}
			$wpdb->query( "INSERT INTO {$names['notfound_days']} (day, path_id, views) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		$this->run_recorded( new Cleaner() );
		$this->assertLessThanOrEqual( 100000, $this->rows( 'notfound_days' ) );
		$this->assertLessThanOrEqual( 500, max( $this->deleted ) );
	}

	public function test_missing_tables_end_the_run_quietly(): void {
		$this->drop_all();
		( new Cleaner() )->run();
		$this->assertSame( '', get_option( 'perfanalytics_state' )['last_error'] );
	}
}
