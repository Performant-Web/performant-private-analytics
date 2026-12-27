<?php
/**
 * The hit buffer: a guarded, capped file in the uploads folder.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Buffer;

use Performant\PrivateAnalytics\Collect\Kind;
use Performant\PrivateAnalytics\Lifecycle;

/**
 * SPEC §9 component 7. A hit appends one line and runs no database query. Every data file is a `.php`
 * file whose first line is `<?php exit; ?>`, so servers that ignore .htaccess still can't show it.
 * One lock file serialises append, rotate and consume; the unflushed line count and the dropped-hit
 * count live in small files beside it, so a hit never reads the buffer.
 */
final class File {

	/**
	 * SPEC §9: past this many unflushed lines, hits are dropped.
	 */
	public const DEFAULT_CAP = 200000;

	private const GUARD = "<?php exit; ?>\n";

	/**
	 * Unflushed line cap.
	 *
	 * @var int
	 */
	private int $cap;

	/**
	 * Set the cap.
	 *
	 * @param int $cap Unflushed line cap.
	 */
	public function __construct( int $cap = self::DEFAULT_CAP ) {
		$this->cap = $cap;
	}

	/**
	 * The folder, with a trailing slash.
	 */
	public function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/' . Lifecycle::UPLOADS_FOLDER . '/';
	}

	/**
	 * Create the folder with its guards. False when it can't be done.
	 */
	public function ensure_dir(): bool {
		$dir = $this->dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$guards = array(
			'index.php' => "<?php // Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! file_exists( $dir . $name ) && false === $this->put( $dir . $name, $content ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether hits can be written now (F4).
	 */
	public function is_writable(): bool {
		return is_dir( $this->dir() ) && wp_is_writable( $this->dir() );
	}

	/**
	 * Append one hit. No query. False when the folder isn't usable or the cap is reached.
	 *
	 * @param int    $time   UTC unix time.
	 * @param string $path   Validated path.
	 * @param string $domain Validated referrer domain, or ''.
	 * @param string $kind   Kind::PAGE, Kind::NOT_FOUND or Kind::SEARCH. A search line never carries a path.
	 */
	public function append( int $time, string $path, string $domain, string $kind = Kind::PAGE ): bool {
		if ( ! is_dir( $this->dir() ) && ! $this->ensure_dir() ) {
			return false;
		}
		if ( ! wp_is_writable( $this->dir() ) ) {
			return false;
		}
		$lock = $this->lock();
		if ( null === $lock ) {
			return false;
		}
		$ok    = false;
		$count = $this->read_count(); // Before the write: a missing counter file is recounted from the files.
		if ( $count >= $this->cap ) {
			$this->write_number( 'dropped.php', $this->read_number( 'dropped.php' ) + 1 );
		} else {
			$file = $this->dir() . 'buffer.php';
			$line = $this->format( $time, $path, $domain, $kind );
			$data = file_exists( $file ) ? $line : self::GUARD . $line;
			$ok   = false !== $this->put( $file, $data, FILE_APPEND );
			if ( $ok ) {
				$this->write_number( 'count.php', $count + 1 );
			}
		}
		$this->unlock( $lock );
		return $ok;
	}

	/**
	 * One buffer line. A page line keeps v0.1's three fields; the other kinds add a fourth.
	 *
	 * @param int    $time   UTC unix time.
	 * @param string $path   Path.
	 * @param string $domain Referrer domain.
	 * @param string $kind   Kind.
	 */
	private function format( int $time, string $path, string $domain, string $kind ): string {
		if ( Kind::SEARCH === $kind ) {
			return $time . "\t\t\t" . $kind . "\n";
		}
		if ( Kind::NOT_FOUND === $kind ) {
			return $time . "\t" . $path . "\t\t" . $kind . "\n";
		}
		return $time . "\t" . $path . "\t" . $domain . "\n";
	}

	/**
	 * Unflushed lines across the buffer and every batch.
	 */
	public function count(): int {
		return $this->read_count();
	}

	/**
	 * Whether new hits are being dropped.
	 */
	public function is_full(): bool {
		return $this->count() >= $this->cap;
	}

	/**
	 * Dropped hits since the last call; resets to 0.
	 */
	public function take_dropped(): int {
		$lock = $this->lock();
		if ( null === $lock ) {
			return 0;
		}
		$n = $this->read_number( 'dropped.php' );
		if ( $n > 0 ) {
			$this->write_number( 'dropped.php', 0 );
		}
		$this->unlock( $lock );
		return $n;
	}

	/**
	 * Move the buffer to a batch file so new hits start a fresh one.
	 */
	public function rotate(): void {
		$lock = $this->lock();
		if ( null === $lock ) {
			return;
		}
		$buffer = $this->dir() . 'buffer.php';
		if ( file_exists( $buffer ) ) {
			$time = microtime( true );
			do {
				$target = $this->dir() . sprintf( 'batch-%017.6f.php', $time );
				$time  += 0.000001;
			} while ( file_exists( $target ) );
			rename( $buffer, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic on one filesystem.
		}
		$this->unlock( $lock );
	}

	/**
	 * Batch file names (not paths), oldest first.
	 *
	 * @return string[]
	 */
	public function batches(): array {
		$found = glob( $this->dir() . 'batch-*.php' );
		$names = array_map( 'basename', false === $found ? array() : $found );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * The first $max lines of a batch, parsed, in file order. Malformed lines are left out.
	 *
	 * @param string $batch Batch file name.
	 * @param int    $max   Most lines to take.
	 * @return array<int,array{0:int,1:string,2:string,3:string}> Time, path, domain, kind.
	 */
	public function read( string $batch, int $max ): array {
		$out = array();
		foreach ( array_slice( $this->lines( $batch ), 0, max( 0, $max ) ) as $line ) {
			$parts = explode( "\t", rtrim( $line, "\r\n" ) );
			$kind  = $this->kind_of( $parts );
			if ( null !== $kind ) {
				$out[] = array( (int) $parts[0], $parts[1], $parts[2], $kind );
			}
		}
		return $out;
	}

	/**
	 * The kind of a parsed line, or null when it is malformed.
	 *
	 * @param string[] $parts The tab-separated fields.
	 */
	private function kind_of( array $parts ): ?string {
		if ( ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		if ( 3 === count( $parts ) ) {
			return Kind::PAGE;
		}
		if ( 4 !== count( $parts ) || '' !== $parts[2] ) {
			return null;
		}
		if ( Kind::NOT_FOUND === $parts[3] && str_starts_with( $parts[1], '/' ) ) {
			return Kind::NOT_FOUND;
		}
		return Kind::SEARCH === $parts[3] && '' === $parts[1] ? Kind::SEARCH : null;
	}

	/**
	 * Drop the first $lines lines of a batch (malformed ones count): delete it when none are left.
	 *
	 * @param string $batch Batch file name.
	 * @param int    $lines How many lines were used.
	 */
	public function consume( string $batch, int $lines ): void {
		$lock = $this->lock();
		if ( null === $lock ) {
			return;
		}
		$all  = $this->lines( $batch );
		$rest = array_slice( $all, max( 0, $lines ) );
		$path = $this->dir() . basename( $batch );
		if ( array() === $rest ) {
			wp_delete_file( $path );
		} elseif ( count( $rest ) < count( $all ) ) {
			$this->put( $path, self::GUARD . implode( '', $rest ) );
		}
		$this->write_number( 'count.php', max( 0, $this->read_count() - ( count( $all ) - count( $rest ) ) ) );
		$this->unlock( $lock );
	}

	/**
	 * Delete the buffer, every batch and the line and dropped counters (Clear all data). False if any stays.
	 */
	public function clear(): bool {
		$lock = $this->lock();
		if ( null === $lock ) {
			return ! is_dir( $this->dir() );
		}
		$files = array_merge( array( 'buffer.php', 'count.php', 'dropped.php' ), $this->batches() );
		$ok    = true;
		foreach ( $files as $name ) {
			$path = $this->dir() . $name;
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
				$ok = $ok && ! file_exists( $path );
			}
		}
		$this->unlock( $lock );
		return $ok;
	}

	/**
	 * The data lines of a file (header removed); empty when it's gone.
	 *
	 * @param string $name File name in the folder.
	 * @return string[]
	 */
	private function lines( string $name ): array {
		$path = $this->dir() . basename( $name );
		if ( ! is_file( $path ) ) {
			return array();
		}
		$lines = file( $path );
		return false === $lines ? array() : array_slice( $lines, 1 );
	}

	/**
	 * The stored count; recounted from the files when its file is missing.
	 */
	private function read_count(): int {
		if ( ! is_file( $this->dir() . 'buffer.php' ) && array() === $this->batches() ) {
			return 0; // Everything was deleted behind our back: the stored count is stale.
		}
		if ( is_file( $this->dir() . 'count.php' ) ) {
			return $this->read_number( 'count.php' );
		}
		$total = count( $this->lines( 'buffer.php' ) );
		foreach ( $this->batches() as $batch ) {
			$total += count( $this->lines( $batch ) );
		}
		return $total;
	}

	/**
	 * A number kept in a guarded file.
	 *
	 * @param string $name File name.
	 */
	private function read_number( string $name ): int {
		$lines = $this->lines( $name );
		return isset( $lines[0] ) ? max( 0, (int) $lines[0] ) : 0;
	}

	/**
	 * Store a number in a guarded file.
	 *
	 * @param string $name  File name.
	 * @param int    $value The number.
	 */
	private function write_number( string $name, int $value ): void {
		$this->put( $this->dir() . $name, self::GUARD . $value . "\n" );
	}

	/**
	 * Write without a PHP warning.
	 *
	 * @param string $path  File.
	 * @param string $data  Content.
	 * @param int    $flags file_put_contents flags.
	 * @return int|false
	 */
	private function put( string $path, string $data, int $flags = 0 ) {
		return @file_put_contents( $path, $data, $flags ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The buffer is not a WP_Filesystem job; failure is returned.
	}

	/**
	 * Take the exclusive lock.
	 *
	 * @return resource|null
	 */
	private function lock() {
		$handle = @fopen( $this->dir() . 'lock.php', 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Failure is handled.
		if ( false === $handle ) {
			return null;
		}
		if ( ! flock( $handle, LOCK_EX ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return null;
		}
		return $handle;
	}

	/**
	 * Release the lock.
	 *
	 * @param resource $handle Lock handle.
	 */
	private function unlock( $handle ): void {
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
