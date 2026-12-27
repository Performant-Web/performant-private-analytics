<?php
/**
 * The daily job that deletes old days and keeps the tables under their caps.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Retention;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;

/**
 * SPEC §9 component 11. Every delete is at most 500 rows; the run stops after its time budget and queues
 * itself a minute later. The work is predicate-based, so the next run needs no saved cursor.
 */
final class Cleaner {

	/**
	 * Most rows one DELETE removes (SPEC §10).
	 */
	public const BATCH = 500;

	/**
	 * Months kept when the setting is not an integer from 1 to 120.
	 */
	public const DEFAULT_MONTHS = 24;

	/**
	 * Page-day row cap.
	 *
	 * @var int
	 */
	private int $page_cap;

	/**
	 * Referrer-day row cap.
	 *
	 * @var int
	 */
	private int $referrer_cap;

	/**
	 * Not-found row cap.
	 *
	 * @var int
	 */
	private int $notfound_cap;

	/**
	 * Seconds one run may spend.
	 *
	 * @var int
	 */
	private int $budget;

	/**
	 * When the run started.
	 *
	 * @var float
	 */
	private float $started = 0.0;

	/**
	 * Set the limits.
	 *
	 * @param int $page_cap     Page-day cap (SPEC §9).
	 * @param int $referrer_cap Referrer-day cap (SPEC §9).
	 * @param int $budget       Seconds per run (SPEC §10).
	 * @param int $notfound_cap Not-found row cap (SPEC §9, F11).
	 */
	public function __construct( int $page_cap = 1000000, int $referrer_cap = 500000, int $budget = 20, int $notfound_cap = 100000 ) {
		$this->page_cap     = $page_cap;
		$this->referrer_cap = $referrer_cap;
		$this->budget       = $budget;
		$this->notfound_cap = $notfound_cap;
	}

	/**
	 * Hook the daily event.
	 */
	public static function register(): void {
		add_action(
			'perfanalytics_cleanup',
			static function (): void {
				( new self() )->run();
			}
		);
	}

	/**
	 * One run. Stops quietly on a missing table or a failed delete; the next run retries.
	 */
	public function run(): void {
		global $wpdb;
		$this->started = microtime( true );
		$names         = Tables::names();
		$suppressed    = $wpdb->suppress_errors( true );
		try {
			$steps = array(
				fn() => $this->delete_before( $names['page_days'], $this->cutoff() ),
				fn() => $this->delete_before( $names['referrer_days'], $this->cutoff() ),
				fn() => $this->delete_before( $names['notfound_days'], $this->cutoff() ),
				fn() => $this->trim_to_cap( $names['page_days'], $this->page_cap ),
				fn() => $this->trim_to_cap( $names['referrer_days'], $this->referrer_cap ),
				fn() => $this->trim_to_cap( $names['notfound_days'], $this->notfound_cap, false ),
				fn() => $this->delete_orphans( $names ),
			);
			foreach ( $steps as $step ) {
				if ( ! $step() ) {
					return;
				}
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * First day kept: the site-time-zone date N months ago.
	 */
	private function cutoff(): string {
		$months = get_option( 'perfanalytics_retention_months', self::DEFAULT_MONTHS );
		$months = is_numeric( $months ) && (int) $months == $months && (int) $months >= 1 && (int) $months <= 120 ? (int) $months : self::DEFAULT_MONTHS; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
		return ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( "-{$months} months" )->format( 'Y-m-d' );
	}

	/**
	 * Delete rows older than a day, in batches.
	 *
	 * @param string $table Table.
	 * @param string $day   First day kept.
	 * @return bool False when the run should end.
	 */
	private function delete_before( string $table, string $day ): bool {
		global $wpdb;
		return $this->batches( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s ORDER BY day ASC LIMIT " . self::BATCH, $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Delete whole days, oldest first, until the table is at or under its cap.
	 *
	 * @param string $table Table.
	 * @param int    $cap   Row cap.
	 * @param bool   $note  Whether the trim sets trimmed_before (the page and referrer lists only, SPEC §8 F8).
	 * @return bool False when the run should end.
	 */
	private function trim_to_cap( string $table, int $cap, bool $note = true ): bool {
		global $wpdb;
		$counts = $wpdb->get_results( "SELECT day, COUNT(*) AS n FROM {$table} GROUP BY day ORDER BY day ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $counts ) || Tables::has_error() ) {
			return false;
		}
		$excess = array_sum( array_column( $counts, 'n' ) ) - $cap;
		if ( $excess <= 0 ) {
			return true;
		}
		$cut = '';
		foreach ( $counts as $i => $row ) {
			$excess -= (int) $row->n;
			if ( $excess <= 0 ) {
				$cut = isset( $counts[ $i + 1 ] ) ? $counts[ $i + 1 ]->day : '';
				break;
			}
		}
		$sql = '' === $cut
			? "DELETE FROM {$table} ORDER BY day ASC LIMIT " . self::BATCH // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s ORDER BY day ASC LIMIT " . self::BATCH, $cut ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$ok  = $this->batches( $sql );
		if ( $note && '' !== $cut ) {
			$this->record_trimmed( $cut );
		}
		return $ok;
	}

	/**
	 * Delete paths that neither page-day nor not-found rows use, in batches. Only ids up to the newest counted path
	 * (either table) are candidates: a flush inserts a new path before its rows, and that path has a higher id, so a
	 * later run takes it.
	 *
	 * @param array<string,string> $names Table names.
	 * @return bool False when the run should end.
	 */
	private function delete_orphans( array $names ): bool {
		global $wpdb;
		Tables::clear_error();
		$newest_page     = (int) $wpdb->get_var( "SELECT COALESCE(MAX(path_id), 0) FROM {$names['page_days']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$newest_notfound = (int) $wpdb->get_var( "SELECT COALESCE(MAX(path_id), 0) FROM {$names['notfound_days']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( Tables::has_error() ) {
			return false;
		}
		$newest = max( $newest_page, $newest_notfound );
		if ( $newest <= 0 ) {
			return true;
		}
		$sql = $wpdb->prepare( "DELETE FROM {$names['paths']} WHERE id <= %d AND NOT EXISTS (SELECT 1 FROM {$names['page_days']} d WHERE d.path_id = {$names['paths']}.id) AND NOT EXISTS (SELECT 1 FROM {$names['notfound_days']} n WHERE n.path_id = {$names['paths']}.id) LIMIT " . self::BATCH, $newest ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return $this->batches( $sql );
	}

	/**
	 * Repeat a limited DELETE until it removes nothing or the time is up.
	 *
	 * @param string $sql A DELETE with LIMIT.
	 * @return bool False when the run should end (error or time up, with the next run queued).
	 */
	private function batches( string $sql ): bool {
		global $wpdb;
		do {
			Tables::clear_error();
			$deleted = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( false === $deleted || Tables::has_error() ) {
				return false;
			}
			if ( $deleted > 0 && microtime( true ) - $this->started >= $this->budget ) {
				if ( ! wp_next_scheduled( 'perfanalytics_cleanup' ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'perfanalytics_cleanup' );
				}
				return false;
			}
		} while ( $deleted > 0 );
		return true;
	}

	/**
	 * Remember the first day kept, for the screen's note.
	 *
	 * @param string $day Y-m-d.
	 */
	private function record_trimmed( string $day ): void {
		$state = get_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		$state = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array() );
		if ( (string) $state['trimmed_before'] < $day ) {
			$state['trimmed_before'] = $day;
			update_option( 'perfanalytics_state', $state, false );
		}
	}
}
