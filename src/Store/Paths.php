<?php
/**
 * Path to id, under a cap.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Store;

use Performant\PrivateAnalytics\Collect\Kind;

/**
 * Maps paths to ids. Past the cap a new path is counted under "(other)" (SPEC §6 rule 6, §8 F10).
 * "(search)" is reserved beside it (SPEC §9): outside the cap, so it is never refused.
 */
final class Paths {

	/**
	 * The reserved path that counts everything past the cap.
	 */
	public const OTHER = '(other)';

	/**
	 * Default cap on rows in the paths table.
	 */
	public const DEFAULT = 50000;

	/**
	 * Maximum rows in the paths table, "(other)" included, "(search)" not.
	 *
	 * @var int
	 */
	private int $cap;

	/**
	 * Set the cap.
	 *
	 * @param int $cap Maximum rows in the paths table, "(search)" not counted.
	 */
	public function __construct( int $cap = self::DEFAULT ) {
		$this->cap = $cap;
	}

	/**
	 * Id for each path.
	 *
	 * @param array<int|string,int|string> $paths Either path => views, or a list of paths (one view each).
	 *                                            Views decide who gets a row when only some new paths fit.
	 * @return array<string,int> Path => id. Empty on a database error.
	 */
	public function ids( array $paths ): array {
		global $wpdb;
		$views = array();
		foreach ( $paths as $key => $value ) {
			$path           = is_int( $key ) ? (string) $value : $key;
			$count          = is_int( $key ) ? 1 : (int) $value;
			$views[ $path ] = ( $views[ $path ] ?? 0 ) + $count;
		}
		if ( array() === $views ) {
			return array();
		}

		$table      = Tables::names()['paths'];
		$suppressed = $wpdb->suppress_errors( true );
		Tables::clear_error();

		$ids   = $this->lookup( $table, array_keys( $views ) ) ?? array();
		$fresh = array_diff_key( $views, $ids );
		if ( array() !== $fresh && ! Tables::has_error() ) {
			$ids = $ids + $this->add( $table, $fresh );
		}

		// add() stops at the first failed statement, so the error is still the last one set here.
		$failed = Tables::has_error();
		$wpdb->suppress_errors( $suppressed );
		return $failed ? array() : $ids;
	}

	/**
	 * Known paths, 500 per query.
	 *
	 * @param string   $table Table.
	 * @param string[] $paths Paths.
	 * @return array<string,int>|null Path => id, or null on a database error.
	 */
	private function lookup( string $table, array $paths ): ?array {
		global $wpdb;
		$found = array();
		foreach ( array_chunk( $paths, 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, path FROM {$table} WHERE path IN ({$marks})", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( Tables::has_error() ) {
				return null;
			}
			foreach ( (array) $rows as $row ) {
				$found[ $row['path'] ] = (int) $row['id'];
			}
		}
		return $found;
	}

	/**
	 * Insert the new paths that fit, send the rest to "(other)".
	 *
	 * @param string            $table Table.
	 * @param array<string,int> $fresh New path => views.
	 * @return array<string,int>
	 */
	private function add( string $table, array $fresh ): array {
		global $wpdb;
		$stored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE path <> %s", Kind::SEARCH_LABEL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( Tables::has_error() ) {
			return array();
		}
		$other_stored = $this->lookup( $table, array( self::OTHER ) );
		if ( null === $other_stored ) {
			return array();
		}

		// "(other)" is one of the cap's rows. Until it exists, keep one slot free for it, so the first spill always has a row.
		$other_pending = array() === $other_stored && ! isset( $fresh[ self::OTHER ] );
		$room          = max( 0, $this->cap - $stored - ( $other_pending ? 1 : 0 ) );

		// "(search)" always gets its row and takes no room.
		$reserved = isset( $fresh[ Kind::SEARCH_LABEL ] ) ? array( Kind::SEARCH_LABEL ) : array();
		unset( $fresh[ Kind::SEARCH_LABEL ] );

		// Busiest first, then byte order, so the busiest new pages get their own row.
		$order = array_keys( $fresh );
		usort(
			$order,
			static fn( string $a, string $b ): int => ( $fresh[ $b ] <=> $fresh[ $a ] ) !== 0 ? $fresh[ $b ] <=> $fresh[ $a ] : strcmp( $a, $b )
		);

		$fit   = array_merge( $reserved, array_slice( $order, 0, $room ) );
		$spill = array_slice( $order, $room );
		$need  = array() === $spill ? $fit : array_values( array_unique( array_merge( $fit, array( self::OTHER ) ) ) );

		if ( ! $this->insert( $table, $need ) ) {
			return array();
		}
		$ids = $this->lookup( $table, $need );
		if ( null === $ids ) {
			return array();
		}

		$result = array();
		foreach ( $fit as $path ) {
			if ( isset( $ids[ $path ] ) ) {
				$result[ $path ] = $ids[ $path ];
			}
		}
		foreach ( $spill as $path ) {
			if ( isset( $ids[ self::OTHER ] ) ) {
				$result[ $path ] = $ids[ self::OTHER ];
			}
		}
		return $result;
	}

	/**
	 * INSERT IGNORE, 500 per statement. Stops at the first failed statement.
	 *
	 * @param string   $table Table.
	 * @param string[] $paths Paths.
	 * @return bool Whether every statement succeeded.
	 */
	private function insert( string $table, array $paths ): bool {
		global $wpdb;
		foreach ( array_chunk( $paths, 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '(%s)' ) );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (path) VALUES {$marks}", $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( Tables::has_error() ) {
				return false;
			}
		}
		return true;
	}
}
