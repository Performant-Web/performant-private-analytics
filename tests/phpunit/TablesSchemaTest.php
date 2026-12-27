<?php
/**
 * The tables.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Store\Tables. Real tables, not the suite's temporary ones: SHOW TABLES and SHOW INDEX must see them.
 */
class TablesSchemaTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
	}

	public function tear_down() {
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	private function create_sql( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( "SHOW CREATE TABLE {$name}", 1 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_install_creates_the_tables_with_their_keys() {
		global $wpdb;
		$this->assertTrue( Tables::install() );
		$this->assertSame( array(), Tables::verify() );

		$keys = array(
			'paths'         => array(
				'PRIMARY' => array( 'id' ),
				'path'    => array( 'path' ),
			),
			'page_days'     => array(
				'PRIMARY' => array( 'day', 'path_id' ),
				'path_id' => array( 'path_id' ),
			),
			'referrer_days' => array( 'PRIMARY' => array( 'day', 'domain' ) ),
			'notfound_days' => array(
				'PRIMARY' => array( 'day', 'path_id' ),
				'path_id' => array( 'path_id' ),
			),
		);
		$this->assertSame( array_keys( $keys ), array_keys( Tables::names() ) );
		foreach ( Tables::names() as $short => $name ) {
			$found = array();
			foreach ( $wpdb->get_results( "SHOW INDEX FROM {$name}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$found[ $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
			}
			$this->assertSame( $keys[ $short ], $found, $short );
		}
		$this->assertSame( '0', (string) $wpdb->get_var( "SHOW INDEX FROM {$wpdb->prefix}perfanalytics_paths WHERE Key_name = 'path'", 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_install_twice_changes_nothing() {
		Tables::install();
		$before = array_map( array( $this, 'create_sql' ), Tables::names() );
		$this->assertTrue( Tables::install() );
		$this->assertSame( $before, array_map( array( $this, 'create_sql' ), Tables::names() ) );
	}

	public function test_verify_names_the_dropped_table() {
		global $wpdb;
		Tables::install();
		$names = Tables::names();
		$wpdb->query( "DROP TABLE {$names['page_days']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( array( $names['page_days'] ), Tables::verify() );
	}

	public function test_paths_differing_in_case_or_slash_are_three_rows() {
		global $wpdb;
		Tables::install();
		$names = Tables::names();
		foreach ( array( '/a', '/A', '/a/' ) as $path ) {
			$this->assertSame( 1, $wpdb->insert( $names['paths'], array( 'path' => $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		$this->assertSame( '3', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$names['paths']}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_a_failed_create_returns_false_records_the_error_and_stays_quiet() {
		global $wpdb;
		$old_prefix = $wpdb->prefix;
		// A table name over MySQL's 64 character limit can't be created.
		$wpdb->prefix = str_repeat( 'x', 70 ) . '_';
		ob_start();
		$result       = Tables::install();
		$output       = ob_get_clean();
		$wpdb->prefix = $old_prefix;

		$this->assertFalse( $result );
		$this->assertSame( '', $output );
		$this->assertSame( 'tables_missing', get_option( 'perfanalytics_state' )['last_error'] );
	}
}
