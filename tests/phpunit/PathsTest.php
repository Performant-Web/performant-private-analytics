<?php
/**
 * Path to id under the cap.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Collect\Kind;
use Performant\PrivateAnalytics\Store\Paths;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Store\Paths on real tables.
 */
class PathsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
	}

	public function tear_down() {
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	private function count_rows(): int {
		global $wpdb;
		$table = Tables::names()['paths'];
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_new_paths_are_inserted_and_known_ones_reused_with_one_select() {
		global $wpdb;
		$paths = new Paths();
		$first = $paths->ids( array( '/a', '/a/', '/b' ) );
		$this->assertCount( 3, array_unique( $first ) );

		$before = $wpdb->num_queries;
		$again  = $paths->ids( array( '/a', '/a/', '/b' ) );
		$this->assertSame( $first, $again );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	/**
	 * When new paths would take the table past the cap, `(other)` takes a slot if it is not stored yet, and the least busy new paths spill to it.
	 * This test: cap 5, `/1`–`/3` and `(other)` stored, three new paths of 9, 5 and 1 views.
	 */
	public function test_cap_gives_other_to_the_least_busy_new_paths() {
		$paths = new Paths( 5 );
		$paths->ids( array( '/1', '/2', '/3', Paths::OTHER ) );
		$this->assertSame( 4, $this->count_rows() );

		$ids = $paths->ids(
			array(
				'/nine' => 9,
				'/five' => 5,
				'/one'  => 1,
			)
		);
		$this->assertSame( 5, $this->count_rows() );
		$other = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		$this->assertNotSame( $other, $ids['/nine'] );
		$this->assertSame( $other, $ids['/five'] );
		$this->assertSame( $other, $ids['/one'] );
	}

	public function test_at_the_cap_every_new_path_maps_to_other() {
		$paths = new Paths( 3 );
		$paths->ids( array( '/1', '/2', Paths::OTHER ) );
		$ids = $paths->ids( array( '/x', '/y' ) );
		$this->assertSame( 3, $this->count_rows() );
		$this->assertSame( $ids['/x'], $ids['/y'] );
		$this->assertSame( $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ], $ids['/x'] );
	}

	/**
	 * When new paths would take the table past the cap, `(other)` takes a slot if it is not stored yet, and the least busy new paths spill to it.
	 * This test: cap 3, three own paths stored, one new path.
	 */
	public function test_other_takes_its_slot_so_the_cap_holds_when_a_later_call_spills() {
		$paths = new Paths( 3 );
		$paths->ids( array( '/1', '/2', '/3' ) );
		$this->assertLessThanOrEqual( 3, $this->count_rows() );

		$ids   = $paths->ids( array( '/x' ) );
		$other = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		$this->assertLessThanOrEqual( 3, $this->count_rows() );
		$this->assertSame( $other, $ids['/x'] );
		$this->assertContains( $other, $this->stored_ids() );
	}

	/**
	 * Cap 5, `/1`–`/4` stored and `(other)` absent: the cap's last row is kept for `(other)`,
	 * so two new paths in one call both spill to it and the table stops at 5 rows.
	 */
	public function test_with_other_absent_two_new_paths_both_spill_to_other() {
		$paths = new Paths( 5 );
		$paths->ids( array( '/1', '/2', '/3', '/4' ) );
		$this->assertSame( 4, $this->count_rows() );

		$both = $paths->ids(
			array(
				'/nine' => 9,
				'/five' => 5,
			)
		);
		$this->assertSame( 5, $this->count_rows() );
		$other = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		$this->assertSame( $other, $both['/nine'] );
		$this->assertSame( $other, $both['/five'] );
	}

	/**
	 * When new paths would take the table past the cap, `(other)` takes a slot if it is not stored yet, and the least busy new paths spill to it.
	 * This test: cap 5, `/1`–`/4` stored and `(other)` absent, one lone new path of 9 views. It takes the slot kept for `(other)`,
	 * so it is counted under `(other)` and gets no row of its own.
	 */
	public function test_with_other_absent_a_lone_new_path_takes_others_reserved_slot() {
		$paths = new Paths( 5 );
		$paths->ids( array( '/1', '/2', '/3', '/4' ) );
		$this->assertSame( 4, $this->count_rows() );

		$ids = $paths->ids( array( '/nine' => 9 ) );
		$this->assertSame( 5, $this->count_rows() );
		$other = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		$this->assertSame( $other, $ids['/nine'] );
		$this->assertContains( $other, $this->stored_ids() );
		$this->assertNotContains( '/nine', $this->stored_paths() );
	}

	public function test_one_new_path_per_call_never_takes_the_table_past_the_cap() {
		$paths = new Paths( 3 );
		for ( $i = 0; $i < 10; $i++ ) {
			$paths->ids( array( "/p{$i}" ) );
			$this->assertLessThanOrEqual( 3, $this->count_rows() );
		}
		$this->assertSame( 3, $this->count_rows() );
		$other = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		for ( $i = 2; $i < 10; $i++ ) {
			$this->assertSame( $other, $paths->ids( array( "/p{$i}" ) )[ "/p{$i}" ] );
		}
	}

	/**
	 * `(search)` is reserved beside `(other)` (SPEC §9): at the cap it still gets its own row.
	 */
	public function test_search_is_never_refused_by_the_cap() {
		$paths = new Paths( 3 );
		$paths->ids( array( '/1', '/2', Paths::OTHER ) );
		$other  = $paths->ids( array( Paths::OTHER ) )[ Paths::OTHER ];
		$search = $paths->ids( array( Kind::SEARCH_LABEL ) )[ Kind::SEARCH_LABEL ];
		$this->assertNotSame( $other, $search );
		$this->assertContains( Kind::SEARCH_LABEL, $this->stored_paths() );
		$this->assertSame( $other, $paths->ids( array( '/x' ) )['/x'] );
	}

	public function test_failed_insert_gives_an_empty_map_not_the_known_part() {
		$paths = new Paths( 10 );
		$known = $paths->ids( array( '/known' ) );

		add_filter( 'query', array( $this, 'break_path_inserts' ) );
		$ids = $paths->ids( array( '/known', '/new' ) );
		remove_filter( 'query', array( $this, 'break_path_inserts' ) );

		$this->assertSame( array(), $ids );
		$this->assertSame( $known, $paths->ids( array( '/known' ) ) );
	}

	public function test_missing_table_gives_an_empty_map_without_warnings() {
		$this->drop_all();
		$this->assertSame( array(), ( new Paths() )->ids( array( '/a' ) ) );
	}

	/**
	 * Query filter: turns our path INSERT into a statement that fails.
	 *
	 * @param string $query SQL about to run.
	 * @return string
	 */
	public function break_path_inserts( string $query ): string {
		if ( str_starts_with( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, 'perfanalytics_paths' ) ) {
			return 'SELECT * FROM perfanalytics_no_such_table';
		}
		return $query;
	}

	/**
	 * The ids currently in the paths table.
	 *
	 * @return int[]
	 */
	private function stored_ids(): array {
		global $wpdb;
		$table = Tables::names()['paths'];
		return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The paths currently in the paths table.
	 *
	 * @return string[]
	 */
	private function stored_paths(): array {
		global $wpdb;
		$table = Tables::names()['paths'];
		return $wpdb->get_col( "SELECT path FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
