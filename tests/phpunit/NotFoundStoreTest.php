<?php
/**
 * The not-found table and its 5,000-path cap (SPEC §8 F11, §9).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\NotFound;
use Performant\PrivateAnalytics\Store\Paths;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Store\NotFound and Tables::upsert_notfound_days() on real tables.
 */
class NotFoundStoreTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		update_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS, false );
	}

	public function tear_down() {
		$this->drop_all();
		// The real DDL in set_up() commits the transaction, so nothing here is rolled back: put the
		// option a test turns on back to its default, or a later class sees it (the WordPress 6.8 test
		// library does not restore options between classes; newer ones do).
		update_option( 'perfanalytics_count_other', '0' );
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Map the paths and count one view each today, as the flusher will.
	 *
	 * @param NotFound $store Store.
	 * @param string[] $paths Not-found paths.
	 * @return array<string,int>
	 */
	private function count_today( NotFound $store, array $paths ): array {
		$ids = (array) $store->ids( $paths );
		$this->assertSame( count( $paths ), Tables::upsert_notfound_days( array_map( static fn( int $id ): array => array( '2026-12-01', $id, 1 ), array_values( $ids ) ) ) );
		return $ids;
	}

	private function other_id(): int {
		return ( new Paths() )->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
	}

	public function test_with_a_cap_of_three_the_fourth_path_counts_under_other() {
		$store = new NotFound( 3 );
		$ids   = $this->count_today( $store, array( '/a', '/b', '/c' ) );
		$this->assertCount( 3, array_unique( $ids ) );
		$this->assertNotContains( $this->other_id(), $ids );

		$more = $store->ids( array( '/d' ) );
		$this->assertSame( $this->other_id(), $more['/d'] );
	}

	public function test_within_one_call_the_busiest_new_paths_get_the_room() {
		$store = new NotFound( 2 );
		$ids   = $store->ids(
			array(
				'/one'  => 1,
				'/nine' => 9,
				'/five' => 5,
			)
		);
		$other = $this->other_id();
		$this->assertNotSame( $other, $ids['/nine'] );
		$this->assertNotSame( $other, $ids['/five'] );
		$this->assertSame( $other, $ids['/one'] );
	}

	public function test_a_path_already_counted_keeps_its_id_when_the_cap_is_full() {
		$store = new NotFound( 3 );
		$first = $this->count_today( $store, array( '/a', '/b', '/c' ) );
		$again = $store->ids( array( '/b', '/new' ) );
		$this->assertSame( $first['/b'], $again['/b'] );
		$this->assertSame( $this->other_id(), $again['/new'] );
	}

	public function test_search_and_other_do_not_count_toward_the_cap() {
		$store = new NotFound( 3 );
		Tables::upsert_notfound_days(
			array(
				array( '2026-12-01', (int) $store->search_id(), 5 ),
				array( '2026-12-01', $this->other_id(), 5 ),
			)
		);
		$ids = $this->count_today( $store, array( '/a', '/b', '/c' ) );
		$this->assertNotContains( $this->other_id(), $ids );
		$this->assertNotContains( $store->search_id(), $ids );
	}

	public function test_a_path_known_only_to_the_page_table_takes_room_when_first_counted() {
		$page  = ( new Paths() )->ids( array( '/page' ) )['/page'];
		$store = new NotFound( 1 );
		$this->assertSame( array( '/page' => $page ), $store->ids( array( '/page' ) ) );
	}

	public function test_search_id_is_stable_across_calls() {
		$store = new NotFound();
		$id    = $store->search_id();
		$this->assertIsInt( $id );
		$this->assertSame( $id, $store->search_id() );
		$this->assertSame( $id, ( new NotFound() )->search_id() );
		$this->assertNotSame( $this->other_id(), $id );
	}

	public function test_upserting_the_same_row_twice_adds_the_views() {
		global $wpdb;
		$id = ( new NotFound() )->ids( array( '/gone' ) )['/gone'];
		$this->assertSame( 1, Tables::upsert_notfound_days( array( array( '2026-12-01', $id, 2 ) ) ) );
		$this->assertSame( 1, Tables::upsert_notfound_days( array( array( '2026-12-01', $id, 2 ) ) ) );
		$table = Tables::names()['notfound_days'];
		$this->assertSame( '4', $wpdb->get_var( $wpdb->prepare( "SELECT views FROM {$table} WHERE day = %s AND path_id = %d", '2026-12-01', $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_a_missing_table_gives_null_and_records_flush_failed_quietly() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::names()['notfound_days'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		ob_start();
		$ids = ( new NotFound() )->ids( array( '/a' ) );
		$this->assertSame( '', ob_get_clean() );
		$this->assertNull( $ids );
		$this->assertSame( 'flush_failed', get_option( 'perfanalytics_state' )['last_error'] );
	}

	public function test_no_paths_is_an_empty_map_and_no_query() {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( array(), ( new NotFound() )->ids( array() ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_no_secret_reaches_a_table_or_the_buffer() {
		global $wpdb;
		update_option( 'perfanalytics_count_other', '1' );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';
		$buffer                     = new \Performant\PrivateAnalytics\Buffer\File();
		$buffer->ensure_dir();
		$buffer->clear();
		$buffer->ensure_dir();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		foreach ( array( '{"p":"/a@b.test/?email=a@b.test&q=secret","k":"nf"}', '{"k":"s","p":"/?s=secret+term"}' ) as $body ) {
			$request = new \WP_REST_Request( 'POST', '/performant-private-analytics/v1/hit' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $body );
			$this->assertSame( 204, rest_do_request( $request )->get_status() );
		}
		$dump = '';
		foreach ( (array) glob( $buffer->dir() . 'buffer.php' ) as $file ) {
			$dump .= preg_replace( '/^<\?php exit; \?>\n/', '', (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		( new \Performant\PrivateAnalytics\Aggregate\Flusher() )->run();
		foreach ( Tables::names() as $name ) {
			$dump .= wp_json_encode( $wpdb->get_results( "SELECT * FROM {$name}", ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		$this->assertStringContainsString( '/a@b.test/', $dump );
		foreach ( array( 'secret', 'email=', '?' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $dump );
		}
		unset( $_SERVER['HTTP_USER_AGENT'] );
	}
}
