<?php
/**
 * The guarded, capped hit buffer.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Buffer\File.
 */
class BufferFileTest extends WP_UnitTestCase {

	private function wipe(): void {
		$dir = ( new File() )->dir();
		chmod( $dir, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		foreach ( (array) glob( $dir . '{,.}*', GLOB_BRACE ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	public function set_up() {
		parent::set_up();
		( new File() )->ensure_dir();
		$this->wipe();
	}

	public function tear_down() {
		$this->restore_folder();
		$this->wipe();
		parent::tear_down();
	}

	/**
	 * Put the buffer folder back after a test replaced it with a file.
	 */
	private function restore_folder(): void {
		$path = rtrim( ( new File() )->dir(), '/' );
		if ( is_file( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		( new File() )->ensure_dir();
	}

	public function test_ensure_dir_writes_guards() {
		$buffer = new File();
		$this->assertTrue( $buffer->ensure_dir() );
		$this->assertFileExists( $buffer->dir() . 'index.php' );
		$this->assertStringContainsString( 'Require all denied', implode( '', file( $buffer->dir() . '.htaccess' ) ) );
		$this->assertStringContainsString( 'Deny from all', implode( '', file( $buffer->dir() . '.htaccess' ) ) );
	}

	public function test_append_writes_guard_and_line_without_queries() {
		global $wpdb;
		$buffer = new File();
		$before = $wpdb->num_queries;
		$this->assertTrue( $buffer->append( 1700000000, '/a/', 'example.org' ) );
		$this->assertSame( $before, $wpdb->num_queries );
		$lines = file( $buffer->dir() . 'buffer.php', FILE_IGNORE_NEW_LINES );
		$this->assertSame( '<?php exit; ?>', $lines[0] );
		$this->assertSame( "1700000000\t/a/\texample.org", $lines[1] );
	}

	public function test_cap_drops_hits_and_counts_them() {
		$buffer = new File( 5 );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( $buffer->append( 1, '/', '' ) );
		}
		$this->assertFalse( $buffer->append( 1, '/', '' ) );
		$this->assertSame( 5, $buffer->count() );
		$this->assertTrue( $buffer->is_full() );
		$this->assertSame( 1, $buffer->take_dropped() );
		$this->assertSame( 0, $buffer->take_dropped() );
	}

	public function test_rotate_read_and_consume() {
		$buffer = new File();
		foreach ( array( 1, 2, 3 ) as $t ) {
			$buffer->append( $t, '/p' . $t, '' );
		}
		$buffer->rotate();
		$buffer->append( 4, '/p4', '' );
		$buffer->append( 5, '/p5', '' );
		$batches = $buffer->batches();
		$this->assertCount( 1, $batches );
		$this->assertCount( 4, file( $buffer->dir() . $batches[0] ) );
		$this->assertCount( 3, file( $buffer->dir() . 'buffer.php' ) );
		$this->assertSame( 5, $buffer->count() );
		$this->assertSame( array( array( 1, '/p1', '', 'page' ), array( 2, '/p2', '', 'page' ) ), $buffer->read( $batches[0], 2 ) );
		$buffer->consume( $batches[0], 2 );
		$this->assertCount( 1, $buffer->read( $batches[0], 10 ) );
		$this->assertSame( 3, $buffer->count() );
		$buffer->consume( $batches[0], 1 );
		$this->assertFileDoesNotExist( $buffer->dir() . $batches[0] );
		$this->assertSame( 2, $buffer->count() );
	}

	public function test_batches_are_oldest_first() {
		$buffer = new File();
		$buffer->append( 1, '/a', '' );
		$buffer->rotate();
		$buffer->append( 2, '/b', '' );
		$buffer->rotate();
		$batches = $buffer->batches();
		$this->assertCount( 2, $batches );
		$this->assertSame( array( array( 1, '/a', '', 'page' ) ), $buffer->read( $batches[0], 5 ) );
		$this->assertSame( array( array( 2, '/b', '', 'page' ) ), $buffer->read( $batches[1], 5 ) );
	}

	public function test_read_only_folder_fails_quietly() {
		if ( 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'root ignores directory permissions.' );
		}
		$buffer = new File();
		chmod( $buffer->dir(), 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		$this->assertFalse( $buffer->append( 1, '/', '' ) );
		$this->assertFalse( $buffer->is_writable() );
	}

	/**
	 * Root ignores directory permissions, so the folder is made unusable by replacing it with a file.
	 */
	public function test_folder_replaced_by_file_fails_quietly_for_any_user() {
		$buffer = new File();
		$path   = rtrim( $buffer->dir(), '/' );
		$this->wipe();
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		file_put_contents( $path, 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->assertFalse( $buffer->ensure_dir() );
		$this->assertFalse( $buffer->append( 1, '/', '' ) );
		$this->assertFalse( $buffer->is_writable() );
		$this->assertSame( array( 'not a folder' ), file( $path, FILE_IGNORE_NEW_LINES ) );
	}

	public function test_deleted_buffer_counts_as_empty() {
		$buffer = new File();
		$buffer->append( 1, '/', '' );
		unlink( $buffer->dir() . 'buffer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		$this->assertSame( 0, $buffer->count() );
		$this->assertSame( array(), $buffer->read( 'buffer.php', 5 ) );
		$this->assertTrue( $buffer->append( 2, '/', '' ) );
		$this->assertSame( 1, $buffer->count() );
	}

	public function test_activation_creates_folder() {
		$buffer = new File();
		$this->wipe();
		rmdir( $buffer->dir() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		Lifecycle::activate();
		$this->assertFileExists( $buffer->dir() . 'index.php' );
		$this->assertFileExists( $buffer->dir() . '.htaccess' );
	}

	public function test_a_v01_line_reads_as_page_and_new_kinds_round_trip() {
		$buffer = new File();
		$buffer->append( 1, '/p', 'a.test' );
		$buffer->append( 2, '/gone/', '', 'nf' );
		$buffer->append( 3, '/ignored/', 'x.test', 's' );
		$buffer->rotate();
		$batch = $buffer->batches()[0];
		$this->assertStringContainsString( "2\t/gone/\t\tnf\n", (string) file_get_contents( $buffer->dir() . $batch ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( "3\t\t\ts\n", (string) file_get_contents( $buffer->dir() . $batch ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame(
			array( array( 1, '/p', 'a.test', 'page' ), array( 2, '/gone/', '', 'nf' ), array( 3, '', '', 's' ) ),
			$buffer->read( $batch, 10 )
		);
	}

	public function test_malformed_kind_lines_are_left_out_but_consumed() {
		$buffer = new File();
		$buffer->append( 1, '/ok', '' );
		$buffer->rotate();
		$batch = $buffer->batches()[0];
		$bad   = "2\t/a\t\ts\n3\t\t\tnf\n4\t/a\t\tzz\n";
		file_put_contents( $buffer->dir() . $batch, $bad, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( array( array( 1, '/ok', '', 'page' ) ), $buffer->read( $batch, 10 ) );
	}
}
