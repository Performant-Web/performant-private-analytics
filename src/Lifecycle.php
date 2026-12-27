<?php
/**
 * Activation, deactivation, upgrades and new sites.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Store\Tables;
use WP_Site;

/**
 * CORE C12. Everything here is idempotent; nothing runs on a public request except the cron_schedules filter.
 */
final class Lifecycle {

	/**
	 * Schema version the code expects. Bump it and add a migration.
	 */
	public const DB_VERSION = '2';

	/**
	 * Empty value of the perfanalytics_state option.
	 */
	public const STATE_DEFAULTS = array(
		'last_flush'     => 0,
		'last_error'     => '',
		'dropped'        => 0,
		'trimmed_before' => '',
	);

	/**
	 * Our cron events and their recurrence.
	 */
	private const EVENTS = array(
		'perfanalytics_flush'   => 'perfanalytics_minute',
		'perfanalytics_cleanup' => 'daily',
	);

	/**
	 * Every option we store (SPEC §9). Uninstall removes them all.
	 */
	private const OPTIONS = array(
		'perfanalytics_count_logged_in',
		'perfanalytics_count_other',
		'perfanalytics_retention_months',
		'perfanalytics_keep_data',
		'perfanalytics_state',
		'perfanalytics_db_version',
	);

	/**
	 * Options that describe the buffer and events, so they go even when the data is kept.
	 */
	private const BUFFER_OPTIONS = array( 'perfanalytics_state' );

	/**
	 * Our folder in the uploads base directory (the buffer).
	 */
	public const UPLOADS_FOLDER = 'performant-private-analytics';

	/**
	 * Hook the pieces that run outside activation.
	 */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected, WordPress.WP.CronInterval.CronSchedulesInterval -- Every minute on purpose (SPEC §9).
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ) );
		// Before core drops the site's options table (priority 10).
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 5 );
	}

	/**
	 * Add the every-minute interval.
	 *
	 * @param array<string,array{interval:int,display:string}> $schedules Existing schedules.
	 * @return array<string,array{interval:int,display:string}>
	 */
	public static function add_schedule( $schedules ): array {
		$schedules['perfanalytics_minute'] = array(
			'interval' => 60, // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Every minute on purpose (SPEC §9).
			'display'  => __( 'Every minute', 'performant-private-analytics' ),
		);
		return $schedules;
	}

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected, WordPress.WP.CronInterval.CronSchedulesInterval
		if ( $network_wide && is_multisite() ) {
			self::for_each_site( array( self::class, 'install_site' ) );
			return;
		}
		self::install_site();
	}

	/**
	 * Deactivation hook: stop the events, keep everything else.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::for_each_site( array( self::class, 'clear_events' ) );
			return;
		}
		self::clear_events();
	}

	/**
	 * Admin only: run migrations when the stored schema version is behind.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'perfanalytics_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::migrate();
	}

	/**
	 * A site created while the plugin is network-active.
	 *
	 * @param WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( plugin_basename( PERFANALYTICS_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * A deleted site on multisite: nothing to keep (SPEC §11).
	 *
	 * @param WP_Site $site The site being deleted.
	 */
	public static function uninitialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::remove_site_data( false );
		restore_current_blog();
	}

	/**
	 * Uninstall: every site's data, each honouring its own "keep data" option.
	 */
	public static function uninstall(): void {
		$callback = static function (): void {
			self::remove_site_data( '1' === get_option( 'perfanalytics_keep_data' ) );
		};
		if ( is_multisite() ) {
			self::for_each_site( $callback );
			return;
		}
		$callback();
	}

	/**
	 * Remove what we stored on the current site. The events, the buffer folder and the buffer's state
	 * always go; the tables and settings stay when $keep_data. Safe to run twice.
	 *
	 * @param bool $keep_data Keep the tables and settings.
	 */
	public static function remove_site_data( bool $keep_data ): void {
		global $wpdb;
		self::clear_events();
		self::delete_uploads_folder();
		$options = $keep_data ? self::BUFFER_OPTIONS : self::OPTIONS;
		foreach ( $options as $option ) {
			delete_option( $option );
		}
		if ( $keep_data ) {
			return;
		}
		foreach ( Tables::names() as $name ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Delete our uploads folder and everything in it; a missing folder is fine.
	 */
	private static function delete_uploads_folder(): void {
		$folder = wp_upload_dir( null, false )['basedir'] . '/' . self::UPLOADS_FOLDER;
		if ( ! file_exists( $folder ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		// The direct method on purpose: uninstall and site deletion can't ask for FTP credentials.
		( new \WP_Filesystem_Direct( null ) )->delete( $folder, true );
	}

	/**
	 * Tables, options, version and cron for the current site.
	 */
	private static function install_site(): void {
		self::migrate( true );
		( new File() )->ensure_dir();
		foreach ( self::EVENTS as $hook => $recurrence ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time(), $recurrence, $hook );
			}
		}
	}

	/**
	 * Run the migrations in order; the version is stored only when all succeed.
	 *
	 * @param bool $all Run every migration, not only those past the stored version (activation re-checks).
	 */
	private static function migrate( bool $all = false ): void {
		$stored = $all ? '0' : (string) get_option( 'perfanalytics_db_version', '0' );
		foreach ( self::migrations() as $version => $method ) {
			if ( version_compare( (string) $version, $stored, '<=' ) ) {
				continue;
			}
			if ( ! self::$method() ) {
				return;
			}
		}
		// Autoload: admin_init reads it on every wp-admin screen, and a lone cold read is a query (SPEC §10).
		update_option( 'perfanalytics_db_version', self::DB_VERSION, true );
	}

	/**
	 * Version => idempotent callable returning success.
	 *
	 * @return array<int|string,string> Method names.
	 */
	private static function migrations(): array {
		return array(
			'1' => 'migrate_to_1',
			'2' => 'migrate_to_2',
		);
	}

	/**
	 * The initial schema and options.
	 *
	 * @return bool
	 */
	private static function migrate_to_1(): bool {
		add_option( 'perfanalytics_count_logged_in', '0', '', true ); // Read on every public page: autoload.
		add_option( 'perfanalytics_retention_months', 24, '', false );
		add_option( 'perfanalytics_state', self::STATE_DEFAULTS, '', false );
		return Tables::install();
	}

	/**
	 * Version 2 (v0.2): the not-found table and its setting (SPEC §8 F11). Adds an empty table; changes no existing row.
	 *
	 * @return bool
	 */
	private static function migrate_to_2(): bool {
		add_option( 'perfanalytics_count_other', '0', '', true ); // Read on every public 404 and search page: autoload.
		return Tables::install();
	}

	/**
	 * Unschedule our events on the current site.
	 */
	private static function clear_events(): void {
		foreach ( array_keys( self::EVENTS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Run a callback on every site of the network.
	 *
	 * @param callable $callback What to run.
	 */
	private static function for_each_site( callable $callback ): void {
		$ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			call_user_func( $callback );
			restore_current_blog();
		}
	}
}
