<?php
/**
 * Admin\Status: the counting status line and Repair tables (SPEC §8 F4, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\Status;
use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Real tables and a real buffer folder.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::install();
		( new File() )->ensure_dir();
		$this->wipe();
		update_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS, false );
	}

	public function tear_down() {
		$path = rtrim( ( new File() )->dir(), '/' );
		if ( is_file( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		( new File() )->ensure_dir();
		$this->wipe();
		Tables::install();
		parent::tear_down();
	}

	private function wipe(): void {
		foreach ( (array) glob( ( new File() )->dir() . '*.php' ) as $f ) {
			if ( is_file( $f ) && 'index.php' !== basename( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	private function state( array $changes ): void {
		update_option( 'perfanalytics_state', array_merge( Lifecycle::STATE_DEFAULTS, $changes ), false );
	}

	private function drop_page_days(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Tables::names()['page_days'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function test_green_two_minutes_after_a_flush() {
		$this->state( array( 'last_flush' => time() - 120 ) );
		$status = Status::current();
		$this->assertSame( 'green', $status['level'] );
		$this->assertSame( 'Counting. Last updated 2 minutes ago.', $status['message'] );
	}

	public function test_green_with_no_views_yet() {
		$this->assertSame( 'Counting. No views yet.', Status::current()['message'] );
	}

	public function test_amber_when_stale_with_buffered_lines() {
		$this->state( array( 'last_flush' => time() - 16 * 60 ) );
		( new File() )->append( 1, '/', '' );
		$status = Status::current();
		$this->assertSame( 'amber', $status['level'] );
		$this->assertSame( 'cron', $status['code'] );
		$this->assertSame( 'https://performantweb.com/guides/wp-cron-not-running', $status['guide'] );
	}

	public function test_green_when_stale_with_an_empty_buffer() {
		$this->state( array( 'last_flush' => time() - 16 * 60 ) );
		$this->assertSame( 'green', Status::current()['level'] );
	}

	public function test_green_between_five_and_fifteen_minutes() {
		$this->state( array( 'last_flush' => time() - 10 * 60 ) );
		( new File() )->append( 1, '/', '' );
		$this->assertSame( 'Counting. Last updated 10 minutes ago.', Status::current()['message'] );
	}

	public function test_red_when_the_buffer_is_full() {
		$buffer = new File( 2 );
		$buffer->append( 1, '/', '' );
		$buffer->append( 2, '/', '' );
		$this->state( array( 'dropped' => 7 ) );
		$status = Status::current( $buffer );
		$this->assertSame( 'red', $status['level'] );
		$this->assertSame( 'buffer_full', $status['code'] );
		$this->assertStringStartsWith( 'Counting is paused: the buffer is full because updates have not run', $status['message'] );
		$this->assertStringContainsString( '7 views were dropped.', $status['message'] );
	}

	public function test_red_when_a_flush_failed() {
		$this->state( array( 'last_error' => 'flush_failed' ) );
		$this->assertSame( 'flush_failed', Status::current()['code'] );
		$this->assertSame( 'red', Status::current()['level'] );
	}

	public function test_red_when_a_table_is_missing_and_repair_fixes_it() {
		$this->drop_page_days();
		$this->assertSame( 'tables_missing', Status::current()['code'] );

		$this->assertTrue( Status::repair() );
		$this->assertNotSame( 'tables_missing', Status::current()['code'] );
	}

	public function test_red_when_the_notfound_table_is_missing_and_repair_fixes_it() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Tables::names()['notfound_days'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( 'tables_missing', Status::current()['code'] );
		$this->assertSame( 'red', Status::current()['level'] );

		$this->assertTrue( Status::repair() );
		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( 'green', Status::current()['level'] );
	}

	public function test_repair_action_needs_an_administrator_and_a_nonce() {
		add_filter( 'wp_die_handler', fn() => fn() => throw new \RuntimeException( 'died' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->drop_page_days();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['_wpnonce'] = wp_create_nonce( Status::REPAIR_ACTION );
		$this->expect_refused();
		$this->assertSame( 'tables_missing', Status::current()['code'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['_wpnonce'] = '';
		$this->expect_refused();
		$this->assertSame( 'tables_missing', Status::current()['code'] );

		$_POST['_wpnonce'] = wp_create_nonce( Status::REPAIR_ACTION );
		add_filter( 'wp_redirect', fn( $url ) => throw new \RuntimeException( esc_url_raw( $url ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		try {
			Status::handle_repair();
			$this->fail( 'expected a redirect' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'perfanalytics_repaired=1', $e->getMessage() );
		}
		$this->assertNotSame( 'tables_missing', Status::current()['code'] );
	}

	private function expect_refused(): void {
		try {
			Status::handle_repair();
			$this->fail( 'expected a refusal' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
	}

	public function test_red_when_the_uploads_folder_is_a_file() {
		$path = rtrim( ( new File() )->dir(), '/' );
		$this->wipe();
		foreach ( (array) glob( $path . '/{,.}*', GLOB_BRACE ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		file_put_contents( $path, 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$status = Status::current();
		$this->assertSame( 'buffer_unreadable', $status['code'] );
		$this->assertSame( 'red', $status['level'] );
	}
}
