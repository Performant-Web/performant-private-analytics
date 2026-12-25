<?php
/**
 * Chunked upserts.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers the upserts of Store\Tables on real tables.
 */
class TablesUpsertTest extends WP_UnitTestCase {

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

	public function test_page_days_add_up() {
		global $wpdb;
		$this->assertSame( 1, Tables::upsert_page_days( array( array( '2026-12-24', 1, 3 ) ) ) );
		$this->assertSame( 1, Tables::upsert_page_days( array( array( '2026-12-24', 1, 2 ) ) ) );
		$table = Tables::names()['page_days'];
		$this->assertSame( '5', $wpdb->get_var( "SELECT views FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_1201_rows_take_three_statements() {
		global $wpdb;
		$rows = array();
		for ( $i = 1; $i <= 1201; $i++ ) {
			$rows[] = array( '2026-12-24', $i, 1 );
		}
		$before = $wpdb->num_queries;
		$this->assertSame( 1201, Tables::upsert_page_days( $rows ) );
		$this->assertSame( 3, $wpdb->num_queries - $before );
	}

	public function test_referrer_days_add_up_by_day_and_domain() {
		global $wpdb;
		Tables::upsert_referrer_days( array( array( '2026-12-24', 'example.org', 3 ), array( '2026-12-24', 'other.org', 1 ) ) );
		Tables::upsert_referrer_days( array( array( '2026-12-24', 'example.org', 2 ) ) );
		$table = Tables::names()['referrer_days'];
		$this->assertSame( '5', $wpdb->get_var( "SELECT views FROM {$table} WHERE domain = 'example.org'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_missing_table_gives_minus_one() {
		global $wpdb;
		$this->drop_all();
		$this->assertSame( -1, Tables::upsert_page_days( array( array( '2026-12-24', 1, 1 ) ) ) );
		$this->assertSame( -1, Tables::upsert_referrer_days( array( array( '2026-12-24', 'a.org', 1 ) ) ) );
	}
}
