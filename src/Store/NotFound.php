<?php
/**
 * Not-found path to id, under the not-found cap.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Store;

use Performant\PrivateAnalytics\Collect\Kind;

/**
 * The not-found table's paths (SPEC §8 F11, §9). Paths share the paths table; a separate cap counts the
 * distinct paths in use in the not-found table, "(other)" and "(search)" not counted. Past it, a new
 * not-found path counts under "(other)".
 */
final class NotFound {

	/**
	 * Default cap on distinct not-found paths.
	 */
	public const DEFAULT = 5000;

	/**
	 * Maximum distinct paths in use in the not-found table.
	 *
	 * @var int
	 */
	private int $cap;

	/**
	 * The shared paths, with their own cap and "(other)" rule applied first.
	 *
	 * @var Paths
	 */
	private Paths $paths;

	/**
	 * Set the cap.
	 *
	 * @param int        $cap   Maximum distinct not-found paths.
	 * @param Paths|null $paths The shared paths store.
	 */
	public function __construct( int $cap = self::DEFAULT, ?Paths $paths = null ) {
		$this->cap   = $cap;
		$this->paths = $paths ?? new Paths();
	}

	/**
	 * Id for each not-found path.
	 *
	 * @param array<int|string,int|string> $paths Either path => views, or a list of paths (one view each).
	 *                                            Views decide who gets an id when only some new paths fit.
	 * @return array<string,int>|null Path => id, or null on a database error (recorded as flush_failed).
	 */
	public function ids( array $paths ): ?array {
		global $wpdb;
		$views = array();
		foreach ( $paths as $key => $value ) {
			$path           = is_int( $key ) ? (string) $value : $key;
			$views[ $path ] = ( $views[ $path ] ?? 0 ) + ( is_int( $key ) ? 1 : (int) $value );
		}
		if ( array() === $views ) {
			return array();
		}

		$suppressed = $wpdb->suppress_errors( true );
		Tables::clear_error();
		$ids = $this->resolve( $views );
		$wpdb->suppress_errors( $suppressed );

		if ( null === $ids ) {
			Tables::record_error( 'flush_failed' );
		}
		return $ids;
	}

	/**
	 * The not-found table rows for summed lines: paths first through the not-found cap, then the search row.
	 *
	 * @param array<int|string,array<string,int>> $by_day Day => path => views.
	 * @param array<int|string,int>               $search Day => search views.
	 * @return array<int,array{0:string,1:int,2:int}>|null Rows (day, path id, views), or null on a database error.
	 */
	public function rows( array $by_day, array $search ): ?array {
		$sum = array();
		foreach ( $by_day as $by_path ) {
			foreach ( $by_path as $path => $views ) {
				$sum[ (string) $path ] = ( $sum[ (string) $path ] ?? 0 ) + $views;
			}
		}
		$ids = $this->ids( $sum );
		if ( null === $ids ) {
			return null;
		}
		$rows = array();
		foreach ( $by_day as $day => $by_path ) {
			foreach ( $by_path as $path => $views ) {
				$id = $ids[ $path ] ?? null;
				if ( null === $id ) {
					return null;
				}
				$key          = $day . ' ' . $id; // Two paths can share "(other)".
				$rows[ $key ] = array( (string) $day, $id, $views + ( $rows[ $key ][2] ?? 0 ) );
			}
		}
		if ( array() !== $search ) {
			$id = $this->search_id();
			if ( null === $id ) {
				return null;
			}
			foreach ( $search as $day => $views ) {
				$rows[] = array( (string) $day, $id, $views );
			}
		}
		return array_values( $rows );
	}

	/**
	 * Id of "(search)", the path every search view is counted under.
	 *
	 * @return int|null Null on a database error (recorded as flush_failed).
	 */
	public function search_id(): ?int {
		$ids = $this->paths->ids( array( Kind::SEARCH_LABEL ) );
		if ( ! isset( $ids[ Kind::SEARCH_LABEL ] ) ) {
			Tables::record_error( 'flush_failed' );
			return null;
		}
		return $ids[ Kind::SEARCH_LABEL ];
	}

	/**
	 * Paths already counted keep their id; new ones get one while there is room, the rest "(other)"'s.
	 *
	 * @param array<string,int> $views Path => views.
	 * @return array<string,int>|null
	 */
	private function resolve( array $views ): ?array {
		$used = $this->used( array_keys( $views ) );
		if ( null === $used ) {
			return null;
		}
		$fresh = array_diff_key( $views, $used );
		if ( array() === $fresh ) {
			return $used;
		}
		$count = $this->count_used();
		if ( null === $count ) {
			return null;
		}

		$reserved = array_intersect_key( $fresh, array_flip( array( Paths::OTHER, Kind::SEARCH_LABEL ) ) );
		$order    = array_keys( array_diff_key( $fresh, $reserved ) );
		// Busiest first, then byte order, as Paths does.
		usort(
			$order,
			static fn( string $a, string $b ): int => ( $fresh[ $b ] <=> $fresh[ $a ] ) !== 0 ? $fresh[ $b ] <=> $fresh[ $a ] : strcmp( $a, $b )
		);
		$room  = max( 0, $this->cap - $count );
		$fit   = array_merge( array_keys( $reserved ), array_slice( $order, 0, $room ) );
		$spill = array_slice( $order, $room );

		$want = array_intersect_key( $fresh, array_flip( $fit ) );
		if ( array() !== $spill ) {
			$want[ Paths::OTHER ] = ( $want[ Paths::OTHER ] ?? 0 ) + 1;
		}
		$mapped = $this->paths->ids( $want );
		if ( array() === $mapped ) {
			return null;
		}

		$result = $used;
		foreach ( $fit as $path ) {
			$result[ $path ] = $mapped[ $path ];
		}
		foreach ( $spill as $path ) {
			$result[ $path ] = $mapped[ Paths::OTHER ];
		}
		return $result;
	}

	/**
	 * Of these paths, those already in the not-found table, 500 per query.
	 *
	 * @param string[] $paths Paths.
	 * @return array<string,int>|null Path => id, or null on a database error.
	 */
	private function used( array $paths ): ?array {
		global $wpdb;
		$names = Tables::names();
		$found = array();
		foreach ( array_chunk( $paths, 500 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// The placeholder count depends on the chunk, so the sniff cannot count the arguments; they are the table names and the paths.
			$args = array_merge( array( $names['paths'] ), $chunk, array( $names['notfound_days'] ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.id, p.path FROM %i p WHERE p.path IN ({$marks}) AND EXISTS (SELECT 1 FROM %i n WHERE n.path_id = p.id)", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
	 * Distinct paths in use in the not-found table, "(other)" and "(search)" not counted.
	 *
	 * @return int|null Null on a database error.
	 */
	private function count_used(): ?int {
		global $wpdb;
		$names = Tables::names();
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT n.path_id) FROM %i n JOIN %i p ON p.id = n.path_id WHERE p.path NOT IN (%s, %s)', $names['notfound_days'], $names['paths'], Paths::OTHER, Kind::SEARCH_LABEL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return Tables::has_error() ? null : (int) $count;
	}
}
