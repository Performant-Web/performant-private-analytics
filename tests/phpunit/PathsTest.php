<?php
/**
 * Path to id under the cap.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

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
}
