<?php
/**
 * The minute job that sums the buffer into the day tables.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Aggregate\Flusher;
use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\NotFound;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Aggregate\Flusher on real tables and a real buffer folder.
 */
class FlusherTest extends WP_UnitTestCase {

	private function wipe(): void {
		$dir = ( new File() )->dir();
		foreach ( (array) glob( $dir . '{,.}*', GLOB_BRACE ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		( new File() )->ensure_dir();
		$this->wipe();
		update_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
	}

	public function tear_down() {
		$this->wipe();
		$this->drop_all();
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * Append lines to the buffer.
	 *
	 * @param array<int,array{0:int,1:string,2:string}> $lines Time, path, domain.
	 */
	private function buffer( array $lines ): void {
		$buffer = new File();
		foreach ( $lines as $line ) {
			$buffer->append( $line[0], $line[1], $line[2] );
		}
	}

	/**
	 * Page-day rows.
	 *
	 * @return array<string,int> "day path" => views.
	 */
	private function pages(): array {
		global $wpdb;
		$names = Tables::names();
		$rows  = $wpdb->get_results( "SELECT d.day, p.path, d.views FROM {$names['page_days']} d JOIN {$names['paths']} p ON p.id = d.path_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ $row['day'] . ' ' . $row['path'] ] = (int) $row['views'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Referrer-day rows.
	 *
	 * @return array<string,int> domain => views.
	 */
	private function referrers(): array {
		global $wpdb;
		$table = Tables::names()['referrer_days'];
		$out   = array();
		foreach ( $wpdb->get_results( "SELECT domain, views FROM {$table}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$out[ $row['domain'] ] = (int) $row['views'];
		}
		return $out;
	}

	/**
	 * Checksum of every table.
	 *
	 * @return array<string,mixed>
	 */
	private function checksums(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row           = $wpdb->get_row( "CHECKSUM TABLE {$table}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$out[ $table ] = $row[1];
		}
		return $out;
	}

	/**
	 * The state option.
	 *
	 * @return array<string,mixed>
	 */
	private function state(): array {
		return (array) get_option( 'perfanalytics_state' );
	}

	public function test_sums_pages_and_referrers_and_touches_only_our_count_tables() {
		$t = strtotime( '2026-06-10 12:00:00 UTC' );
		$this->buffer(
			array(
				array( $t, '/a', 'news.example.test' ),
				array( $t, '/a', 'news.example.test' ),
				array( $t, '/a', 'news.example.test' ),
				array( $t, '/b', '(direct)' ),
				array( $t, '/b', '(direct)' ),
				array( $t, '/a', '' ),
				array( $t, '/a', '' ),
			)
		);
		$fired = 0;
		$rows  = 0;
		add_action(
			'perfanalytics_flushed',
			function ( $n ) use ( &$fired, &$rows ) {
				++$fired;
				$rows = $n;
			}
		);
		$before = $this->checksums();
		( new Flusher() )->run();
		$after = $this->checksums();

		$this->assertSame(
			array(
				'2026-06-10 /a' => 5,
				'2026-06-10 /b' => 2,
			),
			$this->pages()
		);
		$this->assertEquals(
			array(
				'(direct)'          => 2,
				'news.example.test' => 3,
			),
			$this->referrers()
		);
		$this->assertSame( 0, ( new File() )->count() );
		$this->assertSame( 1, $fired );
		$this->assertSame( 4, $rows );
		// The options table changes too: the state option records last_flush (SPEC §9).
		$changed = array_keys( array_diff_assoc( $after, $before ) );
		// No not-found or search line in this buffer, so the not-found table is untouched.
		$names   = array_values( array_diff_key( Tables::names(), array( 'notfound_days' => true ) ) );
		$names[] = $GLOBALS['wpdb']->options;
		sort( $changed );
		sort( $names );
		$this->assertSame( $names, $changed );
	}

	public function test_days_split_by_the_site_time_zone() {
		update_option( 'timezone_string', 'America/Toronto' );
		$this->buffer(
			array(
				array( strtotime( '2026-12-25 04:59:00 UTC' ), '/a', '' ),
				array( strtotime( '2026-12-25 05:01:00 UTC' ), '/a', '' ),
				// Toronto changes to daylight time at 07:00 UTC on 2026-03-08.
				array( strtotime( '2026-03-09 03:59:00 UTC' ), '/a', '' ), // 23:59 EDT on the 8th.
				array( strtotime( '2026-03-09 04:01:00 UTC' ), '/a', '' ), // 00:01 EDT on the 9th.
				array( strtotime( '2026-03-08 04:59:00 UTC' ), '/a', '' ), // 23:59 EST on the 7th.
				array( strtotime( '2026-03-08 05:01:00 UTC' ), '/a', '' ), // 00:01 EST on the 8th.
			)
		);
		( new Flusher() )->run();
		$this->assertSame(
			array(
				'2026-03-07 /a' => 1,
				'2026-03-08 /a' => 2,
				'2026-03-09 /a' => 1,
				'2026-12-24 /a' => 1,
				'2026-12-25 /a' => 1,
			),
			$this->pages()
		);
	}

	public function test_a_second_run_changes_nothing() {
		$this->buffer( array( array( time(), '/a', '' ) ) );
		( new Flusher() )->run();
		$once = $this->pages();
		( new Flusher() )->run();
		$this->assertSame( $once, $this->pages() );
		$this->assertSame( array( 1 ), array_values( $once ) );
		$this->assertGreaterThan( 0, $this->state()['last_flush'] );
	}

	public function test_a_run_takes_at_most_100000_lines_and_writes_in_chunks_of_500() {
		global $wpdb;
		$buffer = new File();
		$file   = $buffer->dir() . 'buffer.php';
		$time   = strtotime( '2026-06-10 12:00:00 UTC' );
		$data   = "<?php exit; ?>\n";
		for ( $i = 0; $i < 100001; $i++ ) {
			$data .= $time . "\t/p" . ( $i % 1200 ) . "\t\n";
		}
		file_put_contents( $file, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$max = 0;
		add_filter(
			'query',
			function ( $sql ) use ( &$max ) {
				if ( str_starts_with( $sql, 'INSERT INTO' ) ) {
					$max = max( $max, substr_count( $sql, '), (' ) + 1 );
				}
				return $sql;
			}
		);
		( new Flusher() )->run();
		$this->assertSame( 100000, array_sum( $this->pages() ) );
		$this->assertLessThanOrEqual( 500, $max );

		( new Flusher() )->run();
		$this->assertSame( 100001, array_sum( $this->pages() ) );
		$this->assertSame( 0, $buffer->count() );
	}

	public function test_a_held_lock_makes_the_run_exit() {
		$buffer = new File();
		$buffer->ensure_dir();
		$this->buffer( array( array( time(), '/a', '' ) ) );
		$handle = fopen( $buffer->dir() . 'flush.lock.php', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		flock( $handle, LOCK_EX );
		( new Flusher() )->run();
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->assertSame( array(), $this->pages() );
		$this->assertSame( 1, $buffer->count() );
	}

	public function test_missing_table_keeps_the_lines_and_a_retry_counts_them_once() {
		global $wpdb;
		$names = Tables::names();
		$this->buffer( array( array( strtotime( '2026-06-10 12:00:00 UTC' ), '/a', '' ), array( strtotime( '2026-06-10 12:00:00 UTC' ), '/a', '' ) ) );
		$wpdb->query( "DROP TABLE {$names['page_days']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			( new Flusher() )->run();
			$this->assertSame( 'tables_missing', $this->state()['last_error'] );
			$this->assertSame( 2, ( new File() )->count() );

			Tables::install();
			( new Flusher() )->run();
			$this->assertSame( array( '2026-06-10 /a' => 2 ), $this->pages() );
			$this->assertSame( '', $this->state()['last_error'] );
		} finally {
			$this->restore();
		}
	}

	/**
	 * Put back the tables and clear the buffer, whatever the test's assertions did.
	 *
	 * A failed assertion after a DROP would otherwise leave later tests without the table.
	 */
	private function restore(): void {
		Tables::install();
		$this->wipe();
	}

	public function test_dropped_hits_are_added_to_the_state() {
		$buffer = new File( 1 );
		$buffer->append( time(), '/a', '' );
		for ( $i = 0; $i < 4; $i++ ) {
			$buffer->append( time(), '/b', '' );
		}
		update_option( 'perfanalytics_state', array_merge( Lifecycle::STATE_DEFAULTS, array( 'dropped' => 3 ) ) );
		( new Flusher() )->run();
		$this->assertSame( 7, $this->state()['dropped'] );
	}

	public function test_an_unusable_buffer_folder_sets_buffer_unreadable_and_writes_no_row() {
		$dir = rtrim( ( new File() )->dir(), '/' );
		$this->wipe();
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		file_put_contents( $dir, 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		( new Flusher() )->run();

		unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		( new File() )->ensure_dir();
		$this->assertSame( 'buffer_unreadable', $this->state()['last_error'] );
		$this->assertSame( array(), $this->pages() );
		$this->assertSame( array(), $this->referrers() );
	}

	public function test_a_batch_that_cannot_be_read_is_skipped_and_the_rest_counted_once() {
		$buffer = new File();
		$time   = strtotime( '2026-06-10 12:00:00 UTC' );
		$this->buffer( array( array( $time, '/a', '' ) ) );
		$buffer->rotate();
		$this->buffer( array( array( $time, '/a', '' ), array( $time, '/b', '' ) ) );
		$buffer->rotate();
		// Sorts before the real batches; batches() lists it, read() can't read a folder.
		$stray = $buffer->dir() . 'batch-00000000000.000000.php';
		mkdir( $stray ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir

		// A failed write must keep the readable lines, so the retry counts them once.
		global $wpdb;
		$names = Tables::names();
		$wpdb->query( "DROP TABLE {$names['page_days']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			( new Flusher() )->run();
			$this->assertSame( 3, $buffer->count() );
			Tables::install();

			( new Flusher() )->run();
			$once = $this->pages();
			( new Flusher() )->run();

			$this->assertSame(
				array(
					'2026-06-10 /a' => 2,
					'2026-06-10 /b' => 1,
				),
				$once
			);
			$this->assertSame( $once, $this->pages() );
			$this->assertSame( '', $this->state()['last_error'] );
		} finally {
			// The stray folder is not a file, so wipe() would leave it for later tests to trip over.
			if ( is_dir( $stray ) ) {
				rmdir( $stray ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
			$this->restore();
		}
	}

	public function test_a_batch_that_no_longer_exists_reads_empty_and_consumes_nothing() {
		$buffer = new File();
		$this->buffer( array( array( time(), '/a', '' ) ) );
		$this->assertSame( array(), $buffer->read( 'batch-gone.php', 10 ) );
		$buffer->consume( 'batch-gone.php', 10 );
		$this->assertSame( 1, $buffer->count() );
	}

	public function test_an_empty_buffer_sets_last_flush_only() {
		( new Flusher() )->run();
		$this->assertGreaterThan( 0, $this->state()['last_flush'] );
		$this->assertSame( '', $this->state()['last_error'] );
	}

	private function notfound_rows(): array {
		global $wpdb;
		$names = Tables::names();
		$rows  = $wpdb->get_results( "SELECT d.day, p.path, d.views FROM {$names['notfound_days']} d JOIN {$names['paths']} p ON p.id = d.path_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ $row['day'] . ' ' . $row['path'] ] = (int) $row['views'];
		}
		ksort( $out );
		return $out;
	}

	private function kinds_buffer( array $paths ): void {
		$t      = strtotime( '2026-06-10 12:00:00 UTC' );
		$buffer = new File();
		foreach ( $paths as $path ) {
			$buffer->append( $t, $path, '', 'nf' );
		}
	}

	public function test_nf_and_s_lines_fill_notfound_days_and_nothing_else() {
		$t = strtotime( '2026-06-10 12:00:00 UTC' );
		$this->kinds_buffer( array( '/gone/', '/gone/', '/gone/' ) );
		$buffer = new File();
		$buffer->append( $t, '', '', 's' );
		$buffer->append( $t, '', '', 's' );
		( new Flusher() )->run();
		$this->assertSame(
			array(
				'2026-06-10 (search)' => 2,
				'2026-06-10 /gone/'   => 3,
			),
			$this->notfound_rows()
		);
		$this->assertSame( array(), $this->pages() );
		$this->assertSame( array(), $this->referrers() );
		$this->assertSame( 0, ( new File() )->count() );

		( new Flusher() )->run();
		$this->assertSame( 3, $this->notfound_rows()['2026-06-10 /gone/'] );
	}

	public function test_a_third_path_over_a_not_found_cap_of_two_lands_under_other() {
		$this->kinds_buffer( array( '/a', '/a', '/b', '/b', '/c' ) );
		( new Flusher( null, null, new NotFound( 2 ) ) )->run();
		$this->assertSame(
			array(
				'2026-06-10 (other)' => 1,
				'2026-06-10 /a'      => 2,
				'2026-06-10 /b'      => 2,
			),
			$this->notfound_rows()
		);
	}

	public function test_a_failed_not_found_upsert_rolls_back_the_page_rows_and_keeps_the_buffer() {
		global $wpdb;
		$t = strtotime( '2026-06-10 12:00:00 UTC' );
		$this->buffer( array( array( $t, '/a', '' ) ) );
		$this->kinds_buffer( array( '/gone/' ) );
		$names = Tables::names();
		$wpdb->query( "DROP TABLE {$names['notfound_days']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			( new Flusher() )->run();
			$this->assertSame( array(), $this->pages() );
			$this->assertSame( 2, ( new File() )->count() );
			$this->assertNotSame( '', $this->state()['last_error'] );
		} finally {
			$this->restore();
		}
	}
}
