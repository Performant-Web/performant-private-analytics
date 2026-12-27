<?php
/**
 * Deterministic data for the three analytics tables, for tests and the lab (SPEC §12, QUALITY §4).
 *
 * Not shipped (`tests` is in .distignore). Used by `wp eval-file` scripts and by PHPUnit.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests\Fixtures;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Store\Tables;
use RuntimeException;

/**
 * Seeds paths, page_days and referrer_days; writes a buffer file. Same input, same rows.
 */
class AnalyticsFixture {

	private const SEED         = 20260101;
	private const BATCH        = 1000;
	private const SMALL_DAYS   = 120;
	private const LARGE_DAYS   = 730;
	private const PATH_CAP     = 50000;
	private const PAGE_CAP     = 1000000;
	private const REFERRER_CAP = 500000;

	/**
	 * 20 paths, 8 referrer domains plus (direct), 120 days ending yesterday.
	 *
	 * @return array{paths:int,page_days:int,referrer_days:int}
	 * @throws RuntimeException When the tables are missing.
	 */
	public static function seed_small(): array {
		$domains = array_merge( array( '(direct)' ), self::domains( 8 ) );
		return self::seed( 20, 20 * self::SMALL_DAYS, 9 * self::SMALL_DAYS, self::SMALL_DAYS, $domains, false );
	}

	/**
	 * The SPEC caps times a scale: 1 is 50,000 paths, 1,000,000 page-day rows, 500,000 referrer-day rows over 730 days.
	 *
	 * @param float $scale Fraction of the caps, above 0 and at most 1.
	 * @return array{paths:int,page_days:int,referrer_days:int}
	 * @throws RuntimeException When the tables are missing.
	 */
	public static function seed_large( float $scale = 0.01 ): array {
		$scale     = max( 0.0001, min( 1.0, $scale ) );
		$paths     = max( 2, (int) round( self::PATH_CAP * $scale ) );
		$page_rows = (int) round( self::PAGE_CAP * $scale );
		$ref_rows  = (int) round( self::REFERRER_CAP * $scale );
		// Enough domains that no (day, domain) pair repeats.
		$domains = self::domains( max( 8, (int) ceil( $ref_rows / self::LARGE_DAYS ) + 1 ) );
		return self::seed( $paths, $page_rows, $ref_rows, self::LARGE_DAYS, $domains, true );
	}

	/**
	 * Scale for the large fixture: the full size when PERFANALYTICS_LARGE=1, else 1/100.
	 */
	public static function default_scale(): float {
		return '1' === getenv( 'PERFANALYTICS_LARGE' ) ? 1.0 : 0.01;
	}

	/**
	 * Write $lines buffer lines, spread over the two days before today in the site time zone.
	 *
	 * @param string   $file   File to write (replaced).
	 * @param int      $lines  How many lines.
	 * @param callable $format fn( int $timestamp, string $path, string $referrer_domain ): string, one line without newline.
	 * @throws RuntimeException When the file can't be written.
	 */
	public static function write_buffer( string $file, int $lines, callable $format ): void {
		$handle = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			throw new RuntimeException( 'Cannot write ' . $file ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		mt_srand( self::SEED + 1 );
		$start   = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-2 days' )->getTimestamp();
		$domains = array_merge( array( '(direct)' ), self::domains( 8 ) );
		for ( $i = 0; $i < $lines; $i++ ) {
			$path = self::path( mt_rand( 0, 19 ), 20, false );
			fwrite( $handle, $format( $start + mt_rand( 0, 2 * DAY_IN_SECONDS - 1 ), $path, $domains[ mt_rand( 0, 8 ) ] ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Empty the tables and insert the rows.
	 *
	 * @param int      $paths     Path count.
	 * @param int      $page_rows Page-day rows.
	 * @param int      $ref_rows  Referrer-day rows.
	 * @param int      $days      Days ending yesterday.
	 * @param string[] $domains   Referrer values.
	 * @param bool     $other     Whether the last path is (other).
	 * @return array{paths:int,page_days:int,referrer_days:int}
	 * @throws RuntimeException When the tables are missing.
	 */
	private static function seed( int $paths, int $page_rows, int $ref_rows, int $days, array $domains, bool $other ): array {
		global $wpdb;
		$missing = Tables::verify();
		if ( array() !== $missing ) {
			throw new RuntimeException( 'Activate the plugin first: the tables are missing' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$names = Tables::names();
		foreach ( $names as $name ) {
			$wpdb->query( "TRUNCATE TABLE {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		mt_srand( self::SEED );
		$yesterday = ( new DateTimeImmutable( 'yesterday', wp_timezone() ) );
		$day_list  = array();
		for ( $d = 0; $d < $days; $d++ ) {
			$day_list[] = $yesterday->modify( "-{$d} days" )->format( 'Y-m-d' );
		}

		$rows = array();
		for ( $i = 0; $i < $paths; $i++ ) {
			$rows[] = $wpdb->prepare( '(%d,%s)', $i + 1, self::path( $i, $paths, $other ) );
		}
		self::insert( $names['paths'], 'id,path', $rows );

		// Row i is on day i % days, so a day's rows use consecutive slots: distinct paths while slots < paths.
		$rows = array();
		for ( $i = 0; $i < $page_rows; $i++ ) {
			$day    = $i % $days;
			$slot   = intdiv( $i, $days );
			$rows[] = sprintf( "('%s',%d,%d)", $day_list[ $day ], ( ( $slot + $day * 131 ) % $paths ) + 1, mt_rand( 1, 500 ) );
		}
		self::insert( $names['page_days'], 'day,path_id,views', $rows );

		$count = count( $domains );
		$rows  = array();
		for ( $i = 0; $i < $ref_rows; $i++ ) {
			$day    = $i % $days;
			$slot   = intdiv( $i, $days );
			$rows[] = $wpdb->prepare( '(%s,%s,%d)', $day_list[ $day ], $domains[ ( $slot + $day ) % $count ], mt_rand( 1, 300 ) );
		}
		self::insert( $names['referrer_days'], 'day,domain,views', $rows );

		return array(
			'paths'         => $paths,
			'page_days'     => $page_rows,
			'referrer_days' => $ref_rows,
		);
	}

	/**
	 * Multi-row INSERTs of at most BATCH rows.
	 *
	 * @param string   $table   Table name.
	 * @param string   $columns Column list.
	 * @param string[] $rows    Prepared value tuples.
	 */
	private static function insert( string $table, string $columns, array $rows ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, self::BATCH ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$table} ({$columns}) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * A realistic path: the home page first, (other) last when asked, percent-encoded non-ASCII on every fourth.
	 *
	 * @param int  $i     Index.
	 * @param int  $total Path count.
	 * @param bool $other Whether the last is (other).
	 */
	private static function path( int $i, int $total, bool $other ): string {
		if ( 0 === $i ) {
			return '/';
		}
		if ( $other && $i === $total - 1 ) {
			return '(other)';
		}
		switch ( $i % 4 ) {
			case 1:
				return "/blog/post-{$i}/";
			case 2:
				return "/product/item-{$i}/";
			case 3:
				return "/caf%C3%A9-{$i}/";
			default:
				return "/page-{$i}/";
		}
	}

	/**
	 * Referrer domains that are never a real site.
	 *
	 * @param int $n How many.
	 * @return string[]
	 */
	private static function domains( int $n ): array {
		$list = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$list[] = "news{$i}.example.test";
		}
		return $list;
	}

	/**
	 * Insert not-found rows: path => array( day => views ). Paths take ids from $first_id.
	 *
	 * @param array<string,array<string,int>> $data     Rows.
	 * @param int                             $first_id First path id.
	 */
	public static function insert_notfound( array $data, int $first_id = 1 ): void {
		global $wpdb;
		$names = Tables::names();
		$id    = $first_id;
		foreach ( $data as $path => $days ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$names['paths']} (id,path) VALUES (%d,%s)", $id, $path ) ); // phpcs:ignore WordPress.DB
			foreach ( $days as $day => $views ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$names['notfound_days']} (day,path_id,views) VALUES (%s,%d,%d)", $day, $id, $views ) ); // phpcs:ignore WordPress.DB
			}
			++$id;
		}
	}

	/**
	 * A few not-found paths and (search) rows over the last 30 days. Adds to the tables; does not empty them.
	 *
	 * @return int Rows added.
	 */
	public static function seed_notfound_small(): int {
		$yesterday = new DateTimeImmutable( 'yesterday', wp_timezone() );
		$data      = array();
		$weights   = array(
			'(search)'         => 2,
			'/old-page/'       => 3,
			'/missing/'        => 2,
			'/caf%C3%A9-gone/' => 1,
		);
		foreach ( $weights as $path => $views ) {
			for ( $d = 0; $d < 30; $d++ ) {
				$data[ $path ][ $yesterday->modify( "-{$d} days" )->format( 'Y-m-d' ) ] = $views;
			}
		}
		self::insert_notfound( $data, 800001 );
		return 4 * 30;
	}

	/**
	 * Not-found rows, spread over the last 30 days, with distinct paths. Adds to the tables; does not empty them.
	 *
	 * @param int $rows Row count, 100,000 for the cap.
	 */
	public static function seed_notfound_large( int $rows = 100000 ): void {
		global $wpdb;
		$names     = Tables::names();
		$yesterday = new DateTimeImmutable( 'yesterday', wp_timezone() );
		$days      = array();
		for ( $d = 0; $d < 30; $d++ ) {
			$days[] = $yesterday->modify( "-{$d} days" )->format( 'Y-m-d' );
		}
		$paths = array();
		$data  = array();
		$ids   = max( 1, (int) min( 5000, $rows ) );
		for ( $i = 0; $i < $ids; $i++ ) {
			$paths[] = $wpdb->prepare( '(%d,%s)', 900000 + $i, "/gone-{$i}/" );
		}
		self::insert( $names['paths'], 'id,path', $paths );
		// Row i: day i % 30, path (i / 30) + day * 7 mod ids; distinct while rows <= 30 * ids.
		for ( $i = 0; $i < $rows; $i++ ) {
			$day    = $i % 30;
			$slot   = intdiv( $i, 30 );
			$data[] = sprintf( "('%s',%d,%d)", $days[ $day ], 900000 + ( ( $slot + $day * 7 ) % $ids ), 1 + $i % 9 );
		}
		self::insert( $names['notfound_days'], 'day,path_id,views', $data );
	}
}
