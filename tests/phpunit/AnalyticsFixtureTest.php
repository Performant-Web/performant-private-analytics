<?php
/**
 * The deterministic analytics fixtures.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use RuntimeException;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Covers tests/fixtures/AnalyticsFixture. Real tables (see TablesSchemaTest).
 */
class AnalyticsFixtureTest extends WP_UnitTestCase {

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
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	private function scalar( string $sql ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	private function checksum(): string {
		$names = Tables::names();
		return $this->scalar( "SELECT MD5(GROUP_CONCAT(CONCAT(day, path_id, views) ORDER BY day, path_id)) FROM {$names['page_days']}" )
			. $this->scalar( "SELECT SUM(views) FROM {$names['page_days']}" );
	}

	public function test_small_fixture_shape(): void {
		$names = Tables::names();
		AnalyticsFixture::seed_small();

		$this->assertSame( '20', $this->scalar( "SELECT COUNT(*) FROM {$names['paths']}" ) );
		$this->assertSame( '9', $this->scalar( "SELECT COUNT(DISTINCT domain) FROM {$names['referrer_days']}" ) );

		$yesterday = ( new DateTimeImmutable( 'yesterday', wp_timezone() ) );
		$this->assertSame( $yesterday->format( 'Y-m-d' ), $this->scalar( "SELECT MAX(day) FROM {$names['page_days']}" ) );
		$this->assertSame( $yesterday->modify( '-119 days' )->format( 'Y-m-d' ), $this->scalar( "SELECT MIN(day) FROM {$names['page_days']}" ) );
		$this->assertSame( '120', $this->scalar( "SELECT COUNT(DISTINCT day) FROM {$names['page_days']}" ) );
	}

	public function test_notfound_fixtures_add_rows_and_leave_the_rest(): void {
		$names = Tables::names();
		AnalyticsFixture::seed_small();
		$this->assertSame( 120, AnalyticsFixture::seed_notfound_small() );
		$this->assertSame( '120', $this->scalar( "SELECT COUNT(*) FROM {$names['notfound_days']}" ) );
		$this->assertSame( '20', $this->scalar( "SELECT COUNT(*) FROM {$names['page_days']} WHERE day = ( SELECT MAX(day) FROM {$names['page_days']} )" ) );
		$this->assertSame( '1', $this->scalar( "SELECT COUNT(*) FROM {$names['paths']} WHERE path = '(search)'" ) );
		AnalyticsFixture::seed_notfound_large( 3000 );
		$this->assertSame( '3120', $this->scalar( "SELECT COUNT(*) FROM {$names['notfound_days']}" ) );
	}

	public function test_small_fixture_is_deterministic(): void {
		AnalyticsFixture::seed_small();
		$first = $this->checksum();
		AnalyticsFixture::seed_small();
		$this->assertSame( $first, $this->checksum() );
	}

	public function test_large_fixture_at_one_hundredth(): void {
		$names = Tables::names();
		AnalyticsFixture::seed_large( 0.01 );

		$this->assertSame( '500', $this->scalar( "SELECT COUNT(*) FROM {$names['paths']}" ) );
		$this->assertSame( '(other)', $this->scalar( "SELECT path FROM {$names['paths']} ORDER BY id DESC LIMIT 1" ) );
		$this->assertSame( '10000', $this->scalar( "SELECT COUNT(*) FROM {$names['page_days']}" ) );
		$this->assertSame( '5000', $this->scalar( "SELECT COUNT(*) FROM {$names['referrer_days']}" ) );
		$this->assertSame( '0', $this->scalar( "SELECT COUNT(*) FROM {$names['page_days']} d LEFT JOIN {$names['paths']} p ON p.id = d.path_id WHERE p.id IS NULL" ) );
		$this->assertSame( '10000', $this->scalar( "SELECT COUNT(DISTINCT day, path_id) FROM {$names['page_days']}" ) );
	}

	public function test_missing_tables_are_reported_and_nothing_is_written(): void {
		$this->drop_all();
		try {
			AnalyticsFixture::seed_small();
			$this->fail( 'Expected a RuntimeException.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'the tables are missing', $e->getMessage() );
		}
		$this->assertSame( array_values( Tables::names() ), Tables::verify() );
	}

	public function test_buffer_file_has_the_requested_lines(): void {
		$file = wp_tempnam( 'perfanalytics-buffer' );
		AnalyticsFixture::write_buffer(
			$file,
			50,
			static function ( int $timestamp, string $path, string $domain ): string {
				return "{$timestamp}\t{$path}\t{$domain}";
			}
		);
		$lines = file( $file, FILE_IGNORE_NEW_LINES );
		wp_delete_file( $file );
		$this->assertCount( 50, $lines );
	}
}
