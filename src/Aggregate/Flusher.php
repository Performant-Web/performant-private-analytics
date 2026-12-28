<?php
/**
 * The minute job that sums the buffer into the day tables.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Aggregate;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Collect\Kind;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\NotFound;
use Performant\PrivateAnalytics\Store\Paths;
use Performant\PrivateAnalytics\Store\Tables;

/**
 * SPEC §9 component 8. Lines are summed in memory per (site-time-zone day, path) and per (day, referrer
 * domain), written in one transaction, and only then taken out of the buffer: a failed run counts nothing
 * and a retry never counts twice.
 */
final class Flusher {

	/**
	 * Most lines one run takes (SPEC §10).
	 */
	public const MAX_LINES = 100000;

	/**
	 * Most seconds one run spends reading.
	 */
	public const MAX_SECONDS = 20;

	/**
	 * The buffer.
	 *
	 * @var File
	 */
	private File $buffer;

	/**
	 * Path ids.
	 *
	 * @var Paths
	 */
	private Paths $paths;

	/**
	 * Not-found paths, under their own cap.
	 *
	 * @var NotFound
	 */
	private NotFound $not_found;

	/**
	 * Set the parts.
	 *
	 * @param File|null     $buffer    The buffer.
	 * @param Paths|null    $paths     Path ids.
	 * @param NotFound|null $not_found Not-found path ids.
	 */
	public function __construct( ?File $buffer = null, ?Paths $paths = null, ?NotFound $not_found = null ) {
		$this->buffer    = $buffer ?? new File();
		$this->paths     = $paths ?? new Paths();
		$this->not_found = $not_found ?? new NotFound( NotFound::DEFAULT, $this->paths );
	}

	/**
	 * Hook the minute event.
	 */
	public static function register(): void {
		add_action(
			'perfanalytics_flush',
			static function (): void {
				( new self() )->run();
			}
		);
	}

	/**
	 * One run. A second run while one is going exits at once.
	 */
	public function run(): void {
		$lock = $this->take_lock();
		if ( null === $lock ) {
			if ( ! $this->buffer->is_writable() ) { // No folder to lock in: say so (F4), don't count silently wrong.
				$this->save_state( array( 'last_error' => 'buffer_unreadable' ), 0 );
			}
			return;
		}
		try {
			$this->flush();
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * The work, under the lock.
	 */
	private function flush(): void {
		$dropped = $this->buffer->take_dropped();
		if ( ! $this->buffer->is_writable() ) {
			$this->save_state( array( 'last_error' => 'buffer_unreadable' ), $dropped );
			return;
		}
		$this->buffer->rotate();

		$read  = $this->read_batches();
		$taken = $read['taken'];
		$total = $read['total'];

		if ( array() === $taken ) {
			$this->save_state( array( 'last_flush' => time() ), $dropped );
			return;
		}
		$written = $this->write( $read );
		if ( $written < 0 ) {
			$missing = array() !== Tables::verify();
			$this->save_state( array( 'last_error' => $missing ? 'tables_missing' : 'flush_failed' ), $dropped );
			return;
		}
		foreach ( $taken as $item ) {
			$this->buffer->consume( $item[0], $item[1] );
		}
		$this->save_state(
			array(
				'last_flush' => time(),
				'last_error' => '',
			),
			$dropped
		);
		if ( $written > 0 ) {
			/**
			 * Fires after a flush wrote rows.
			 *
			 * @param int $rows_written Page-day, referrer-day and not-found-day rows upserted.
			 */
			do_action( 'perfanalytics_flushed', $written );
		}
	}

	/**
	 * Read batches oldest first, up to the line and time caps, and sum them in memory.
	 *
	 * @return array{pages:array<int|string,array<string,int>>,refs:array<int|string,array<string,int>>,nf:array<int|string,array<string,int>>,search:array<int|string,int>,taken:array<int,array{0:string,1:int}>,total:int}
	 */
	private function read_batches(): array {
		$pages  = array();
		$refs   = array();
		$nf     = array();
		$search = array();
		$taken  = array();
		$total  = 0;
		$start  = microtime( true );
		foreach ( $this->buffer->batches() as $batch ) {
			$room  = self::MAX_LINES - $total;
			$lines = $this->buffer->read( $batch, $room );
			foreach ( $lines as $line ) {
				$day = wp_date( 'Y-m-d', $line[0] );
				if ( Kind::SEARCH === $line[3] ) {
					$search[ $day ] = ( $search[ $day ] ?? 0 ) + 1;
					continue;
				}
				if ( Kind::NOT_FOUND === $line[3] ) {
					$nf[ $day ][ $line[1] ] = ( $nf[ $day ][ $line[1] ] ?? 0 ) + 1;
					continue;
				}
				$pages[ $day ][ $line[1] ] = ( $pages[ $day ][ $line[1] ] ?? 0 ) + 1;
				if ( '' !== $line[2] ) { // Empty is the site's own host: not a referrer (F2).
					$refs[ $day ][ $line[2] ] = ( $refs[ $day ][ $line[2] ] ?? 0 ) + 1;
				}
			}
			$taken[] = array( $batch, $room );
			$total  += count( $lines );
			if ( $total >= self::MAX_LINES || microtime( true ) - $start >= self::MAX_SECONDS ) {
				break;
			}
		}
		return array(
			'pages'  => $pages,
			'refs'   => $refs,
			'nf'     => $nf,
			'search' => $search,
			'taken'  => $taken,
			'total'  => $total,
		);
	}

	/**
	 * Write the sums in one transaction.
	 *
	 * @param array{pages:array<int|string,array<string,int>>,refs:array<int|string,array<string,int>>,nf:array<int|string,array<string,int>>,search:array<int|string,int>,total:int} $read The sums from read_batches().
	 * @return int Rows written, or -1 when nothing was.
	 */
	private function write( array $read ): int {
		global $wpdb;
		$pages = $read['pages'];
		$refs  = $read['refs'];
		if ( 0 === $read['total'] ) {
			return 0;
		}
		$ids = array() === $pages ? array() : $this->paths->ids( $this->path_views( $pages ) );
		if ( array() === $ids && array() !== $pages ) {
			return -1;
		}
		$nf_rows = $this->not_found->rows( $read['nf'], $read['search'] );
		if ( null === $nf_rows ) {
			return -1;
		}
		$page_rows = array();
		foreach ( $pages as $day => $by_path ) {
			foreach ( $by_path as $path => $views ) {
				if ( ! isset( $ids[ $path ] ) ) {
					return -1;
				}
				$page_rows[] = array( (string) $day, $ids[ $path ], $views );
			}
		}
		$ref_rows = array();
		foreach ( $refs as $day => $by_domain ) {
			foreach ( $by_domain as $domain => $views ) {
				$ref_rows[] = array( (string) $day, (string) $domain, $views );
			}
		}

		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$a = Tables::upsert_page_days( $page_rows );
		$b = $a < 0 ? -1 : Tables::upsert_referrer_days( $ref_rows );
		$c = $b < 0 ? -1 : Tables::upsert_notfound_days( $nf_rows );
		// Two literal statements, not a variable: the statement text is visible to review and Plugin Check.
		if ( $c < 0 ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		$wpdb->suppress_errors( $suppressed );
		return $c < 0 ? -1 : $a + $b + $c;
	}

	/**
	 * Path => views across days.
	 *
	 * @param array<int|string,array<string,int>> $pages Day => path => views.
	 * @return array<string,int>
	 */
	private function path_views( array $pages ): array {
		$sum = array();
		foreach ( $pages as $by_path ) {
			foreach ( $by_path as $path => $views ) {
				$sum[ (string) $path ] = ( $sum[ (string) $path ] ?? 0 ) + $views;
			}
		}
		return $sum;
	}

	/**
	 * Merge into the state option.
	 *
	 * @param array<string,mixed> $changes Keys to set.
	 * @param int                 $dropped Hits dropped since the last run.
	 */
	private function save_state( array $changes, int $dropped ): void {
		$state = get_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		$state = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array(), $changes );

		$state['dropped'] = (int) $state['dropped'] + $dropped;
		update_option( 'perfanalytics_state', $state, false );
	}

	/**
	 * A non-blocking lock; null when another run holds it.
	 *
	 * @return resource|null
	 */
	private function take_lock() {
		if ( ! $this->buffer->ensure_dir() ) {
			return null;
		}
		$path = $this->buffer->dir() . 'flush.lock.php';
		if ( ! file_exists( $path ) ) {
			@file_put_contents( $path, "<?php exit; ?>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$handle = @fopen( $path, 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return null;
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return null;
		}
		return $handle;
	}
}
