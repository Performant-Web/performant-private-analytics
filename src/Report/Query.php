<?php
/**
 * The read side: every number the screen and the export show, for a date range.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Report;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Collect\Kind;
use Performant\PrivateAnalytics\Store\Tables;
use WP_Error;

/**
 * SPEC §9 component 12. Dates are site-time-zone `Y-m-d`, both ends inclusive. Each method is one query
 * and returns a WP_Error, never a PHP warning, when a table is missing or the database fails.
 */
final class Query {

	/**
	 * Most rows one list page returns.
	 */
	public const MAX_PER_PAGE = 100;

	/**
	 * Longest custom range, in months.
	 */
	private const MAX_MONTHS = 120;

	/**
	 * Preset => how far back the first day is, relative to today.
	 */
	private const PRESETS = array(
		'7d'  => '-6 days',
		'30d' => '-29 days',
		'90d' => '-89 days',
		'12m' => '-12 months +1 day',
	);

	/**
	 * Turn a preset, or a custom from and to, into a checked range.
	 *
	 * @param string      $preset `7d`, `30d`, `90d`, `12m`; ignored when $from or $to is given.
	 * @param string|null $from   Custom first day, Y-m-d.
	 * @param string|null $to     Custom last day, Y-m-d.
	 * @return array{from:string,to:string}|WP_Error
	 */
	public static function range( string $preset, ?string $from = null, ?string $to = null ) {
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		if ( null === $from && null === $to ) {
			$preset = '' === $preset ? '30d' : $preset;
			if ( ! isset( self::PRESETS[ $preset ] ) ) {
				return self::bad_range();
			}
			return array(
				'from' => $today->modify( self::PRESETS[ $preset ] )->format( 'Y-m-d' ),
				'to'   => $today->format( 'Y-m-d' ),
			);
		}
		$start = self::date( (string) $from );
		$end   = self::date( (string) $to );
		if ( null === $start || null === $end || $start > $end || $end > $today ) {
			return self::bad_range();
		}
		if ( $start <= $end->modify( '-' . self::MAX_MONTHS . ' months' ) ) {
			return self::bad_range();
		}
		return array(
			'from' => $start->format( 'Y-m-d' ),
			'to'   => $end->format( 'Y-m-d' ),
		);
	}

	/**
	 * Total views in the range.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return int|WP_Error
	 */
	public function total( string $from, string $to ) {
		global $wpdb;
		$table = Tables::names()['page_days'];
		$rows  = $this->run( $wpdb->prepare( "SELECT COALESCE(SUM(views), 0) AS views FROM {$table} WHERE day BETWEEN %s AND %s", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? (int) ( $rows[0]['views'] ?? 0 ) : $rows;
	}

	/**
	 * Views per day: every date in the range, in order, 0 for a day with no row.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return array<string,int>|WP_Error
	 */
	public function days( string $from, string $to ) {
		global $wpdb;
		$table = Tables::names()['page_days'];
		$rows  = $this->run( $wpdb->prepare( "SELECT day, SUM(views) AS views FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY day", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		$found = array_column( $rows, 'views', 'day' );
		$days  = array();
		$day   = self::date( $from );
		$last  = self::date( $to );
		while ( null !== $day && null !== $last && $day <= $last ) {
			$key          = $day->format( 'Y-m-d' );
			$days[ $key ] = (int) ( $found[ $key ] ?? 0 );
			$day          = $day->modify( '+1 day' );
		}
		return $days;
	}

	/**
	 * Views per path, most viewed first, then path in byte order.
	 *
	 * @param string $from     First day.
	 * @param string $to       Last day.
	 * @param int    $page     Page number from 1.
	 * @param int    $per_page Rows per page, 1 to 100.
	 * @return array{rows: list<array<string,string|int>>, more: bool}|WP_Error Rows are { path, views }.
	 */
	public function pages( string $from, string $to, int $page = 1, int $per_page = 20 ) {
		global $wpdb;
		$names = Tables::names();
		// Paths are stored with a binary collation, so ORDER BY path is byte order.
		$sql = "SELECT p.path AS name, SUM(d.views) AS views FROM {$names['page_days']} d INNER JOIN {$names['paths']} p ON p.id = d.path_id"
			. ' WHERE d.day BETWEEN %s AND %s GROUP BY d.path_id, p.path ORDER BY views DESC, p.path ASC LIMIT %d OFFSET %d';
		return $this->listing( $sql, 'path', $from, $to, $page, $per_page );
	}

	/**
	 * Not-found views per path, most viewed first, then path in byte order. "(search)" is left out.
	 *
	 * @param string $from     First day.
	 * @param string $to       Last day.
	 * @param int    $page     Page number from 1.
	 * @param int    $per_page Rows per page, 1 to 100.
	 * @return array{rows: list<array<string,string|int>>, more: bool}|WP_Error Rows are { path, views }.
	 */
	public function notfound( string $from, string $to, int $page = 1, int $per_page = 20 ) {
		$names = Tables::names();
		$sql   = "SELECT p.path AS name, SUM(d.views) AS views FROM {$names['notfound_days']} d INNER JOIN {$names['paths']} p ON p.id = d.path_id"
			. " WHERE d.day BETWEEN %s AND %s AND p.path <> '" . Kind::SEARCH_LABEL . "' GROUP BY d.path_id, p.path ORDER BY views DESC, p.path ASC LIMIT %d OFFSET %d";
		return $this->listing( $sql, 'path', $from, $to, $page, $per_page );
	}

	/**
	 * Search-result views in the range: the "(search)" row of the not-found table.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return int|WP_Error
	 */
	public function searches( string $from, string $to ) {
		global $wpdb;
		$names = Tables::names();
		$sql   = "SELECT COALESCE(SUM(d.views), 0) AS views FROM {$names['notfound_days']} d INNER JOIN {$names['paths']} p ON p.id = d.path_id"
			. ' WHERE p.path = %s AND d.day BETWEEN %s AND %s';
		$rows  = $this->run( $wpdb->prepare( $sql, Kind::SEARCH_LABEL, $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? (int) ( $rows[0]['views'] ?? 0 ) : $rows;
	}

	/**
	 * Whether the not-found table holds any row.
	 *
	 * @return bool|WP_Error
	 */
	public function has_notfound_data() {
		$rows = $this->run( 'SELECT 1 AS found FROM ' . Tables::names()['notfound_days'] . ' LIMIT 1' );
		return is_array( $rows ) ? array() !== $rows : $rows;
	}

	/**
	 * Whether the screen and the export show the not-found section: the setting is on, or rows exist.
	 *
	 * @return bool|WP_Error
	 */
	public function shows_notfound() {
		if ( '1' === (string) get_option( 'perfanalytics_count_other', '0' ) ) {
			return true;
		}
		return $this->has_notfound_data();
	}

	/**
	 * Views per referrer domain, most viewed first, then domain in byte order.
	 *
	 * @param string $from     First day.
	 * @param string $to       Last day.
	 * @param int    $page     Page number from 1.
	 * @param int    $per_page Rows per page, 1 to 100.
	 * @return array{rows: list<array<string,string|int>>, more: bool}|WP_Error Rows are { domain, views }.
	 */
	public function referrers( string $from, string $to, int $page = 1, int $per_page = 20 ) {
		$table = Tables::names()['referrer_days'];
		// The domain column uses the site collation; the binary cast makes the tie-break byte order.
		$sql = "SELECT domain AS name, SUM(views) AS views FROM {$table}"
			. ' WHERE day BETWEEN %s AND %s GROUP BY domain ORDER BY views DESC, CAST(domain AS BINARY) ASC LIMIT %d OFFSET %d';
		return $this->listing( $sql, 'domain', $from, $to, $page, $per_page );
	}

	/**
	 * Rows and bytes of our three tables. Rows is the engine's estimate: the screen says "about".
	 *
	 * @return array{rows:int,bytes:int}|WP_Error
	 */
	public function size() {
		global $wpdb;
		$names        = array_values( Tables::names() );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$sql          = 'SELECT COUNT(*) AS tables_found, COALESCE(SUM(TABLE_ROWS), 0) AS row_estimate, COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes'
			. " FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})";
		$rows         = $this->run( $wpdb->prepare( $sql, $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		if ( count( $names ) !== (int) ( $rows[0]['tables_found'] ?? 0 ) ) {
			return self::failed();
		}
		return array(
			'rows'  => (int) $rows[0]['row_estimate'],
			'bytes' => (int) $rows[0]['bytes'],
		);
	}

	/**
	 * One page of a name/views list: fetches one extra row to know whether another page exists.
	 *
	 * @param string $sql      SELECT with name and views, placeholders for from, to, limit, offset.
	 * @param string $key      Name of the name field in the result.
	 * @param string $from     First day.
	 * @param string $to       Last day.
	 * @param int    $page     Page number from 1.
	 * @param int    $per_page Rows per page.
	 * @return array{rows: list<array<string,string|int>>, more: bool}|WP_Error
	 */
	private function listing( string $sql, string $key, string $from, string $to, int $page, int $per_page ) {
		global $wpdb;
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$page     = max( 1, $page );
		$rows     = $this->run( $wpdb->prepare( $sql, $from, $to, $per_page + 1, ( $page - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		$list = array();
		foreach ( array_slice( $rows, 0, $per_page ) as $row ) {
			$list[] = array(
				$key    => (string) $row['name'],
				'views' => (int) $row['views'],
			);
		}
		return array(
			'rows' => $list,
			'more' => count( $rows ) > $per_page,
		);
	}

	/**
	 * Run one SELECT quietly.
	 *
	 * @param string $sql Prepared SQL.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function run( string $sql ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		Tables::clear_error();
		$rows   = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$failed = ! is_array( $rows ) || Tables::has_error();
		$wpdb->suppress_errors( $suppressed );
		return $failed ? self::failed() : $rows;
	}

	/**
	 * A strict Y-m-d date at midnight in the site time zone, or null.
	 *
	 * @param string $value Candidate.
	 */
	private static function date( string $value ): ?DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * The range error.
	 */
	private static function bad_range(): WP_Error {
		return new WP_Error( 'perfanalytics_bad_range', __( 'Choose a valid date range: a start on or before the end, the end not after today, at most 120 months.', 'performant-private-analytics' ) );
	}

	/**
	 * The database error.
	 */
	private static function failed(): WP_Error {
		return new WP_Error( 'perfanalytics_query_failed', __( 'The analytics tables could not be read.', 'performant-private-analytics' ) );
	}
}
