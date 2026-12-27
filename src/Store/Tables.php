<?php
/**
 * The tables: schema, create and verify.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Store;

use Performant\PrivateAnalytics\Lifecycle;

/**
 * Per-site tables (SPEC §9). No row here is ever per visit.
 */
final class Tables {

	/**
	 * The short names, in the order they are created.
	 *
	 * @var string[]
	 */
	private const SHORT_NAMES = array( 'paths', 'page_days', 'referrer_days', 'notfound_days' );

	/**
	 * Full table names for the current site, keyed by short name.
	 *
	 * @return array<string,string>
	 */
	public static function names(): array {
		global $wpdb;
		$names = array();
		foreach ( self::SHORT_NAMES as $short ) {
			$names[ $short ] = $wpdb->prefix . 'perfanalytics_' . $short;
		}
		return $names;
	}

	/**
	 * Create or update the tables, then check they exist. Never throws or prints.
	 *
	 * @return bool Whether all exist.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppressed = $wpdb->suppress_errors( true );
		dbDelta( self::schema() );
		$missing = self::verify();
		$wpdb->suppress_errors( $suppressed );

		self::record_error( array() === $missing ? '' : 'tables_missing' );
		return array() === $missing;
	}

	/**
	 * Names of the tables that don't exist (empty when all do).
	 *
	 * @return string[]
	 */
	public static function verify(): array {
		global $wpdb;
		$missing = array();
		foreach ( self::names() as $name ) {
			// Table names are built from the prefix and a constant; esc_like keeps the underscores literal.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $found !== $name ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Add views to the (day, path id) rows, in chunks of at most 500 rows.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $rows Each [ 'Y-m-d', path id, views ].
	 * @return int Rows written, or -1 on a database error.
	 */
	public static function upsert_page_days( array $rows ): int {
		return self::upsert( 'page_days', 'path_id', '(%s, %d, %d)', $rows );
	}

	/**
	 * Add views to the (day, domain) rows, in chunks of at most 500 rows.
	 *
	 * @param array<int,array{0:string,1:string,2:int}> $rows Each [ 'Y-m-d', domain, views ].
	 * @return int Rows written, or -1 on a database error.
	 */
	public static function upsert_referrer_days( array $rows ): int {
		return self::upsert( 'referrer_days', 'domain', '(%s, %s, %d)', $rows );
	}

	/**
	 * Add views to the not-found (day, path id) rows, in chunks of at most 500 rows (SPEC §8 F11).
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $rows Each [ 'Y-m-d', path id, views ].
	 * @return int Rows written, or -1 on a database error.
	 */
	public static function upsert_notfound_days( array $rows ): int {
		return self::upsert( 'notfound_days', 'path_id', '(%s, %d, %d)', $rows );
	}

	/**
	 * Forget the last database error.
	 */
	public static function clear_error(): void {
		global $wpdb;
		$wpdb->last_error = '';
	}

	/**
	 * Whether the last statement failed.
	 *
	 * @return bool
	 */
	public static function has_error(): bool {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * The shared chunked upsert. A missing table gives -1, never a PHP warning.
	 *
	 * @param string                                   $short  Table short name.
	 * @param string                                   $column Key column next to day.
	 * @param string                                   $format Row placeholders, e.g. "(%s, %d, %d)".
	 * @param array<int,array{0:string,1:mixed,2:int}> $rows   Rows.
	 * @return int
	 */
	private static function upsert( string $short, string $column, string $format, array $rows ): int {
		global $wpdb;
		$table      = self::names()[ $short ];
		$written    = 0;
		$suppressed = $wpdb->suppress_errors( true );
		foreach ( array_chunk( array_values( $rows ), 500 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				$values[] = $wpdb->prepare( $format, $row[0], $row[1], $row[2] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
			}
			self::clear_error();
			$sql = "INSERT INTO {$table} (day, {$column}, views) VALUES " . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)';
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( self::has_error() ) {
				$wpdb->suppress_errors( $suppressed );
				return -1;
			}
			$written += count( $chunk );
		}
		$wpdb->suppress_errors( $suppressed );
		return $written;
	}

	/**
	 * The CREATE TABLE statements, in the form dbDelta reads.
	 *
	 * @return string
	 */
	private static function schema(): string {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$names   = self::names();
		// Paths compare byte for byte: /a, /A and /a/ are three pages (SPEC §12).
		$charset_bin = $wpdb->charset ? "CHARACTER SET {$wpdb->charset} COLLATE {$wpdb->charset}_bin" : 'COLLATE utf8mb4_bin';

		return "CREATE TABLE {$names['paths']} (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  path VARCHAR(255) {$charset_bin} NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY path (path)
) {$charset};
CREATE TABLE {$names['page_days']} (
  day DATE NOT NULL,
  path_id INT UNSIGNED NOT NULL,
  views INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,path_id),
  KEY path_id (path_id)
) {$charset};
CREATE TABLE {$names['referrer_days']} (
  day DATE NOT NULL,
  domain VARCHAR(191) NOT NULL,
  views INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,domain)
) {$charset};
CREATE TABLE {$names['notfound_days']} (
  day DATE NOT NULL,
  path_id INT UNSIGNED NOT NULL,
  views INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,path_id),
  KEY path_id (path_id)
) {$charset};";
	}

	/**
	 * Keep the last error in the state option. '' clears only "tables_missing": other errors clear on the next good flush.
	 *
	 * @param string $code Error code (`tables_missing`, `flush_failed`), '' to clear.
	 */
	public static function record_error( string $code ): void {
		$state = get_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		$state = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array() );
		if ( '' !== $code || 'tables_missing' === $state['last_error'] ) {
			$state['last_error'] = $code;
			update_option( 'perfanalytics_state', $state, false );
		}
	}
}
