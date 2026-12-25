<?php
/**
 * The three tables: schema, create and verify.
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
	private const SHORT_NAMES = array( 'paths', 'page_days', 'referrer_days' );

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
	 * @return bool Whether all three exist.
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
) {$charset};";
	}

	/**
	 * Keep the last error in the state option.
	 *
	 * @param string $code Error code, '' to clear.
	 */
	private static function record_error( string $code ): void {
		$state = get_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		$state = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array() );
		if ( 'tables_missing' === $code || 'tables_missing' === $state['last_error'] ) {
			$state['last_error'] = $code;
			update_option( 'perfanalytics_state', $state, false );
		}
	}
}
