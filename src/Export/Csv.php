<?php
/**
 * The three CSV downloads: pages, referrers and pages not found, for a range.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Export;

use Performant\PrivateAnalytics\Collect\Kind;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Store\Tables;

/**
 * SPEC §9 component 16, §8 F5. An admin-post action; one file per request. Rows are read in keyset
 * batches of BATCH and written as they come, so a large site never holds the result in memory.
 */
final class Csv {

	public const ACTION = 'perfanalytics_export';

	/**
	 * Rows read per query.
	 */
	public const BATCH = 1000;

	/**
	 * The last line of a file whose read failed part way.
	 */
	public const INCOMPLETE = '# Export incomplete: reading the analytics tables failed. Try again.';

	/**
	 * Hook the download.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Check the request, send the headers and stream the file. Ends the request.
	 */
	public static function handle(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $type, array( 'pages', 'referrers', 'notfound' ), true ) ) {
			wp_die( esc_html__( 'Choose what to export: pages, referrers or pages not found.', 'performant-private-analytics' ), '', array( 'response' => 400 ) );
		}
		$text  = static fn( string $key ): ?string => isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$range = Query::range( (string) $text( 'range' ), $text( 'from' ), $text( 'to' ) );
		if ( is_wp_error( $range ) ) {
			wp_die( esc_html( $range->get_error_message() ), '', array( 'response' => 400 ) );
		}
		if ( array() !== Tables::verify() ) {
			wp_die( esc_html__( 'The analytics tables are missing. Use Repair tables on the Analytics screen.', 'performant-private-analytics' ), '', array( 'response' => 500 ) );
		}

		$name = "performant-private-analytics-{$type}-{$range['from']}-to-{$range['to']}.csv";
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Cache-Control: no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		while ( ob_get_level() ) {
			ob_end_flush();
		}
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			exit;
		}
		self::write( $out, $type, $range['from'], $range['to'] );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Write the header and every row to a stream, flushing after each batch.
	 *
	 * @param resource $out  Writable stream.
	 * @param string   $type `pages`, `referrers` or `notfound`.
	 * @param string   $from First day, Y-m-d.
	 * @param string   $to   Last day, Y-m-d.
	 * @return bool False when a read failed part way (the file is then incomplete).
	 */
	public static function write( $out, string $type, string $from, string $to ): bool {
		$by_path = 'referrers' !== $type; // Pages and not-found rows are keyed by path id; referrers by domain.
		self::put( $out, array( 'date', $by_path ? 'path' : 'referrer', 'views' ) );
		$day    = $from;
		$last   = $by_path ? 0 : '';
		$held   = array(); // The current day's rows, held to write them by path (path ids are not in path order).
		$held_d = '';
		do {
			$full = false;
			$rows = self::read( $type, $from, $to, $day, $last );
			if ( null === $rows ) {
				// Headers are already sent, so the status can't say so; the file itself must (SPEC §6 rule 8).
				// The `#` keeps the formula guard away from it.
				self::put( $out, array( self::INCOMPLETE, '', '' ) );
				return false;
			}
			foreach ( $rows as $row ) {
				if ( $by_path && $held_d !== $row['day'] ) {
					self::put_day( $out, $held_d, $held );
					$held   = array();
					$held_d = $row['day'];
				}
				if ( $by_path ) {
					$held[ $row['name'] ] = $row['views'];
				} else {
					self::put( $out, array( $row['day'], $row['name'], $row['views'] ) );
				}
			}
			if ( array() !== $rows ) {
				$end  = end( $rows );
				$day  = $end['day'];
				$last = $by_path ? (int) $end['key'] : $end['name'];
			}
			if ( function_exists( 'flush' ) ) {
				flush();
			}
			$full = count( $rows ) === self::BATCH;
		} while ( $full );
		self::put_day( $out, $held_d, $held );
		return true;
	}

	/**
	 * One keyset batch after (day, key), or null on a database error.
	 *
	 * @param string     $type  `pages`, `referrers` or `notfound`.
	 * @param string     $from  First day.
	 * @param string     $to    Last day.
	 * @param string     $day   Day of the last row read.
	 * @param int|string $last  Path id (pages, not found) or domain (referrers) of the last row read.
	 * @return array<int,array{day:string,name:string,key:string,views:int}>|null
	 */
	private static function read( string $type, string $from, string $to, string $day, $last ): ?array {
		global $wpdb;
		$names = Tables::names();
		if ( 'referrers' !== $type ) {
			$table = 'notfound' === $type ? $names['notfound_days'] : $names['page_days'];
			$sql   = "SELECT d.day AS day, p.path AS name, d.path_id AS k, d.views AS views FROM {$table} d INNER JOIN {$names['paths']} p ON p.id = d.path_id"
				. " WHERE d.day BETWEEN %s AND %s AND p.path <> '" . Kind::SEARCH_LABEL . "' AND (d.day > %s OR (d.day = %s AND d.path_id > %d)) ORDER BY d.day, d.path_id LIMIT %d";
		} else {
			$sql = "SELECT day, domain AS name, domain AS k, views FROM {$names['referrer_days']}"
				. ' WHERE day BETWEEN %s AND %s AND (day > %s OR (day = %s AND domain > %s)) ORDER BY day, domain LIMIT %d';
		}
		$suppressed = $wpdb->suppress_errors( true );
		Tables::clear_error();
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $from, $to, $day, $day, $last, self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$failed = ! is_array( $rows ) || Tables::has_error();
		$wpdb->suppress_errors( $suppressed );
		if ( $failed ) {
			return null;
		}
		return array_map(
			static fn( array $r ): array => array(
				'day'   => (string) $r['day'],
				'name'  => (string) $r['name'],
				'key'   => (string) $r['k'],
				'views' => (int) $r['views'],
			),
			$rows
		);
	}

	/**
	 * Write one day's held rows, path in byte order.
	 *
	 * @param resource          $out  Stream.
	 * @param string            $day  The day.
	 * @param array<string,int> $held Views by path.
	 */
	private static function put_day( $out, string $day, array $held ): void {
		uksort( $held, 'strcmp' );
		foreach ( $held as $path => $views ) {
			self::put( $out, array( $day, (string) $path, $views ) );
		}
	}

	/**
	 * One CSV line, with the formula guard on text cells (SPEC §13).
	 *
	 * @param resource         $out   Stream.
	 * @param array<int,mixed> $cells Cells.
	 */
	private static function put( $out, array $cells ): void {
		foreach ( $cells as $i => $cell ) {
			if ( is_string( $cell ) && '' !== $cell && false !== strpos( '=+-@', $cell[0] ) ) {
				$cells[ $i ] = "'" . $cell;
			}
		}
		fputcsv( $out, $cells, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
