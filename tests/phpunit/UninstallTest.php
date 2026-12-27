<?php
/**
 * Uninstall and site deletion remove what we stored (SPEC §8 F9, §11, §14).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::remove_site_data(), uninstall.php and wp_uninitialize_site. Real tables.
 */
class UninstallTest extends WP_UnitTestCase {

	private const KEPT_OPTIONS = array( 'perfanalytics_count_logged_in', 'perfanalytics_count_other', 'perfanalytics_retention_months', 'perfanalytics_keep_data', 'perfanalytics_db_version' );

	private const ALL_OPTIONS = array( 'perfanalytics_count_logged_in', 'perfanalytics_count_other', 'perfanalytics_retention_months', 'perfanalytics_keep_data', 'perfanalytics_state', 'perfanalytics_db_version' );

	private const HOOKS = array( 'perfanalytics_flush', 'perfanalytics_cleanup' );

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		Lifecycle::remove_site_data( false );
		parent::tear_down();
	}

	/**
	 * Activate, tick "keep data" when asked, add a row and a buffer file.
	 *
	 * @param bool $keep Tick "keep data".
	 */
	private function install( bool $keep = false ): void {
		global $wpdb;
		Lifecycle::activate();
		update_option( 'perfanalytics_keep_data', $keep ? '1' : '0' );
		$wpdb->insert( Tables::names()['paths'], array( 'path' => '/kept' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		Tables::upsert_notfound_days( array( array( '2026-12-01', 1, 1 ) ) );
		wp_mkdir_p( $this->folder() . '/sub' );
		file_put_contents( $this->folder() . '/sub/buffer.log', "x\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	private function folder(): string {
		return wp_upload_dir( null, false )['basedir'] . '/' . Lifecycle::UPLOADS_FOLDER;
	}

	private function table_exists( string $name ): bool {
		global $wpdb;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	private function assert_nothing_left( string $where = '' ): void {
		foreach ( Tables::names() as $name ) {
			$this->assertFalse( $this->table_exists( $name ), "{$where} table {$name}" );
		}
		foreach ( self::ALL_OPTIONS as $option ) {
			$this->assertSame( 'sentinel', get_option( $option, 'sentinel' ), "{$where} option {$option}" );
		}
		foreach ( self::HOOKS as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), "{$where} cron {$hook}" );
		}
		$this->assertFileDoesNotExist( $this->folder(), "{$where} uploads folder" );
	}

	public function test_without_keep_data_nothing_remains() {
		$this->install();
		Lifecycle::remove_site_data( false );
		$this->assert_nothing_left();
	}

	public function test_with_keep_data_the_tables_and_settings_stay() {
		global $wpdb;
		$this->install( true );
		Lifecycle::remove_site_data( true );

		foreach ( Tables::names() as $name ) {
			$this->assertTrue( $this->table_exists( $name ), $name );
		}
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::names()['paths'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::names()['notfound_days'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( self::KEPT_OPTIONS as $option ) {
			$this->assertNotSame( 'sentinel', get_option( $option, 'sentinel' ), $option );
		}
		$this->assertSame( 'sentinel', get_option( 'perfanalytics_state', 'sentinel' ) );
		foreach ( self::HOOKS as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), $hook );
		}
		$this->assertFileDoesNotExist( $this->folder() );
	}

	public function test_running_twice_or_without_the_folder_is_quiet() {
		Lifecycle::activate();
		Lifecycle::remove_site_data( false );
		Lifecycle::remove_site_data( false );
		$this->assert_nothing_left();
	}

	public function test_uninstall_php_honours_keep_data() {
		$this->install( true );
		$this->run_uninstall_php();
		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( '1', get_option( 'perfanalytics_keep_data' ) );

		update_option( 'perfanalytics_keep_data', '0' );
		$this->run_uninstall_php();
		$this->assert_nothing_left();
	}

	public function test_uninstall_php_removes_every_site_and_deleting_a_site_removes_its_tables() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sites = array( 1, self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $id ) {
			switch_to_blog( $id );
			$this->install();
			restore_current_blog();
		}

		wp_delete_site( $sites[2] );
		switch_to_blog( $sites[2] );
		$this->assertSame( array_values( Tables::names() ), Tables::verify(), 'deleted site: every table gone' );
		restore_current_blog();
		foreach ( array( $sites[0], $sites[1] ) as $id ) {
			switch_to_blog( $id );
			$this->assertSame( array(), Tables::verify(), "site {$id} kept after another's deletion" );
			restore_current_blog();
		}

		$this->run_uninstall_php();
		foreach ( array( $sites[0], $sites[1] ) as $id ) {
			switch_to_blog( $id );
			$this->assert_nothing_left( "site {$id}" );
			restore_current_blog();
		}
	}

	private function run_uninstall_php(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( PERFANALYTICS_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}
}
