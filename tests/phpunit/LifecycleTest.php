<?php
/**
 * Activation, deactivation, upgrade, new sites.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Covers Lifecycle. Real tables (see TablesSchemaTest).
 */
class LifecycleTest extends WP_UnitTestCase {

	private const OPTIONS = array( 'perfanalytics_count_logged_in', 'perfanalytics_count_other', 'perfanalytics_retention_months', 'perfanalytics_state', 'perfanalytics_db_version' );

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->reset();
	}

	public function tear_down() {
		$this->reset();
		parent::tear_down();
	}

	private function reset(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( 'perfanalytics_flush' );
		wp_clear_scheduled_hook( 'perfanalytics_cleanup' );
	}

	private function count_events( string $hook ): int {
		$n = 0;
		foreach ( _get_cron_array() as $events ) {
			$n += isset( $events[ $hook ] ) ? count( $events[ $hook ] ) : 0;
		}
		return $n;
	}

	public function test_activation_creates_options_with_autoload_and_schedules_once() {
		// Two activations in one second give the same timestamp, and the cron array would merge a duplicate,
		// so count the calls to wp_schedule_event instead of the events.
		$scheduled = array();
		$probe     = static function ( $pre, $event ) use ( &$scheduled ) {
			$scheduled[] = $event->hook;
			return $pre;
		};
		add_filter( 'pre_schedule_event', $probe, 10, 2 );
		Lifecycle::activate();
		Lifecycle::activate();
		remove_filter( 'pre_schedule_event', $probe, 10 );
		$this->assertSame( array( 'perfanalytics_flush', 'perfanalytics_cleanup' ), $scheduled );

		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( '0', get_option( 'perfanalytics_count_logged_in' ) );
		$this->assertSame( 24, get_option( 'perfanalytics_retention_months' ) );
		$this->assertSame( Lifecycle::STATE_DEFAULTS, get_option( 'perfanalytics_state' ) );
		$this->assertSame( Lifecycle::DB_VERSION, get_option( 'perfanalytics_db_version' ) );
		$this->assertFalse( get_option( 'perfanalytics_keep_data' ) );

		wp_cache_delete( 'alloptions', 'options' );
		$autoloaded = wp_load_alloptions();
		// The version is read on every wp-admin screen, so it autoloads too (SPEC §9, §10).
		$this->assertArrayHasKey( 'perfanalytics_count_logged_in', $autoloaded );
		$this->assertArrayHasKey( 'perfanalytics_db_version', $autoloaded );
		$this->assertSame( '0', $autoloaded['perfanalytics_count_other'] );
		foreach ( array( 'perfanalytics_retention_months', 'perfanalytics_state' ) as $option ) {
			$this->assertArrayNotHasKey( $option, $autoloaded, $option );
		}

		$this->assertSame( 1, $this->count_events( 'perfanalytics_flush' ) );
		$this->assertSame( 1, $this->count_events( 'perfanalytics_cleanup' ) );
		$this->assertSame( 'perfanalytics_minute', wp_get_schedule( 'perfanalytics_flush' ) );
		$this->assertSame( 'daily', wp_get_schedule( 'perfanalytics_cleanup' ) );
	}

	public function test_activation_keeps_an_existing_retention() {
		update_option( 'perfanalytics_retention_months', 6, false );
		Lifecycle::activate();
		$this->assertSame( 6, get_option( 'perfanalytics_retention_months' ) );
	}

	public function test_deactivation_removes_events_and_keeps_data() {
		Lifecycle::activate();
		Lifecycle::deactivate();

		$this->assertSame( 0, $this->count_events( 'perfanalytics_flush' ) );
		$this->assertSame( 0, $this->count_events( 'perfanalytics_cleanup' ) );
		$this->assertSame( array(), Tables::verify() );
		foreach ( self::OPTIONS as $option ) {
			$this->assertNotFalse( get_option( $option ), $option );
		}
	}

	public function test_admin_init_upgrades_when_the_version_is_older() {
		update_option( 'perfanalytics_db_version', '0', false );
		Lifecycle::maybe_upgrade();
		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( Lifecycle::DB_VERSION, get_option( 'perfanalytics_db_version' ) );
	}

	public function test_upgrade_from_version_1_adds_the_notfound_table_and_keeps_every_row() {
		global $wpdb;
		$this->make_version_1_site();
		$before = $this->rows();

		Lifecycle::maybe_upgrade();

		$this->assertSame( '2', Lifecycle::DB_VERSION );
		$this->assertSame( '2', get_option( 'perfanalytics_db_version' ) );
		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( $before, $this->rows() );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::names()['notfound_days'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keys = array();
		foreach ( $wpdb->get_results( 'SHOW INDEX FROM ' . Tables::names()['notfound_days'], ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$keys[ $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
		}
		$this->assertSame(
			array(
				'PRIMARY' => array( 'day', 'path_id' ),
				'path_id' => array( 'path_id' ),
			),
			$keys
		);
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( '0', wp_load_alloptions()['perfanalytics_count_other'] ?? null );

		// Again, and again from a stored version of 1: nothing changes.
		$create = $this->create_sql();
		Lifecycle::maybe_upgrade();
		update_option( 'perfanalytics_db_version', '1', true );
		Lifecycle::maybe_upgrade();
		$this->assertSame( $before, $this->rows() );
		$this->assertSame( $create, $this->create_sql() );
		$this->assertSame( '2', get_option( 'perfanalytics_db_version' ) );
	}

	public function test_upgrade_keeps_a_count_other_already_on() {
		$this->make_version_1_site();
		add_option( 'perfanalytics_count_other', '1', '', true );
		Lifecycle::maybe_upgrade();
		$this->assertSame( '1', get_option( 'perfanalytics_count_other' ) );
	}

	/**
	 * A site as version 0.1 left it: three tables with a row each, no not-found table, no count_other.
	 */
	private function make_version_1_site(): void {
		global $wpdb;
		Lifecycle::activate();
		$names = Tables::names();
		$wpdb->query( "DROP TABLE {$names['notfound_days']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		delete_option( 'perfanalytics_count_other' );
		update_option( 'perfanalytics_db_version', '1', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( $names['paths'], array( 'path' => '/old/' ) );
		$wpdb->insert(
			$names['page_days'],
			array(
				'day'     => '2026-11-01',
				'path_id' => $wpdb->insert_id,
				'views'   => 7,
			)
		);
		$wpdb->insert(
			$names['referrer_days'],
			array(
				'day'    => '2026-11-01',
				'domain' => 'example.com',
				'views'  => 3,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Every row of the three version 1 tables, keyed by short name.
	 *
	 * @return array<string,array<int,array<string,string>>>
	 */
	private function rows(): array {
		global $wpdb;
		$out = array();
		foreach ( array_diff_key( Tables::names(), array( 'notfound_days' => true ) ) as $short => $name ) {
			$out[ $short ] = $wpdb->get_results( "SELECT * FROM {$name} ORDER BY 1, 2", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		return $out;
	}

	/**
	 * SHOW CREATE TABLE for each table.
	 *
	 * @return array<string,string>
	 */
	private function create_sql(): array {
		global $wpdb;
		$out = array();
		foreach ( Tables::names() as $short => $name ) {
			$out[ $short ] = (string) $wpdb->get_var( "SHOW CREATE TABLE {$name}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		return $out;
	}

	public function test_admin_init_with_the_current_version_adds_no_query_on_a_cold_cache() {
		// Every wp-admin screen runs admin_init (SPEC §10: other admin screens get +0 queries), so
		// the stored version must come with the autoloaded options, not cost a query of its own.
		Lifecycle::activate();
		wp_cache_flush();
		wp_load_alloptions();
		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		Lifecycle::maybe_upgrade();
		remove_filter( 'query', $capture );

		$this->assertSame( array(), $queries );
	}

	public function test_admin_init_with_the_current_version_touches_no_table() {
		global $wpdb;
		Lifecycle::activate();
		get_option( 'perfanalytics_db_version' );
		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		Lifecycle::maybe_upgrade();
		remove_filter( 'query', $capture );

		$this->assertSame( array(), $queries );
		foreach ( $queries as $query ) {
			$this->assertStringNotContainsString( $wpdb->prefix . 'perfanalytics_', $query );
			$this->assertDoesNotMatchRegularExpression( '/^\s*(CREATE|ALTER|SHOW TABLES)/i', $query );
		}
	}

	public function test_network_activation_and_a_new_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$first = self::factory()->blog->create();
		Lifecycle::activate( true );
		foreach ( array( 1, $first ) as $id ) {
			switch_to_blog( $id );
			$this->assertSame( array(), Tables::verify(), "site {$id}" );
			$this->assertSame( 1, $this->count_events( 'perfanalytics_flush' ) );
			restore_current_blog();
		}

		// The plugin is network-active for the new site's hook.
		add_filter(
			'pre_site_option_active_sitewide_plugins',
			static fn() => array( plugin_basename( PERFANALYTICS_FILE ) => time() )
		);
		$second = self::factory()->blog->create();
		switch_to_blog( $second );
		$this->assertSame( array(), Tables::verify() );
		$this->assertSame( 1, $this->count_events( 'perfanalytics_flush' ) );
		restore_current_blog();

		foreach ( array( $first, $second ) as $id ) {
			switch_to_blog( $id );
			$this->reset();
			restore_current_blog();
		}
	}
}
