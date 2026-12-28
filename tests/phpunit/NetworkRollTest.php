<?php
/**
 * Network\Roll and Network\Routes (SPEC §8 F12, §9, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Network\Roll;
use Performant\PrivateAnalytics\Store\Tables;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Real tables on each site; the multisite tests skip on a single site.
 */
class NetworkRollTest extends WP_UnitTestCase {

	private const ROUTE = '/performant-private-analytics/v1/network';

	public function test_route_is_not_registered_on_a_single_site() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		$this->assertArrayNotHasKey( self::ROUTE, rest_get_server()->get_routes() );
	}

	public function test_totals_per_site_and_left_out() {
		$this->require_multisite();
		$today = gmdate( 'Y-m-d' );
		$a     = $this->site( 5 );
		$b     = $this->site( 7 );
		$gone  = $this->site( 9 );
		$off   = $this->site( 11, false );
		switch_to_blog( $gone );
		$this->drop_page_days();
		restore_current_blog();
		$start = get_current_blog_id();

		$result = Roll::totals( $today, $today );

		$this->assertSame( $start, get_current_blog_id() );
		$by_id = array_column( $result['sites'], null, 'id' );
		$this->assertSame( 5, $by_id[ $a ]['views'] );
		$this->assertSame( 'ok', $by_id[ $a ]['status'] );
		$this->assertSame( 7, $by_id[ $b ]['views'] );
		$this->assertSame( 'tables_missing', $by_id[ $gone ]['status'] );
		$this->assertNull( $by_id[ $gone ]['views'] );
		$this->assertSame( 'inactive', $by_id[ $off ]['status'] );
		$this->assertNull( $by_id[ $off ]['views'] );
		$this->assertSame( 12, $result['total'] );
		$this->assertSame( count( array_filter( $result['sites'], static fn( $row ) => 'ok' !== $row['status'] ) ), $result['left_out'] );
		$this->assertGreaterThanOrEqual( 2, $result['left_out'] );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 1, $result['pages'] );
		$this->assertStringContainsString( 'page=performant-private-analytics', $by_id[ $a ]['admin_url'] );
	}

	public function test_route_needs_a_super_admin() {
		$this->require_multisite();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status() );

		wp_set_current_user( self::factory()->user->create() );
		grant_super_admin( get_current_user_id() );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'total', $response->get_data() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		$bad = new WP_REST_Request( 'GET', self::ROUTE );
		$bad->set_query_params(
			array(
				'range' => 'custom',
				'from'  => '2030-01-02',
				'to'    => '2030-01-01',
			)
		);
		$this->assertSame( 400, rest_get_server()->dispatch( $bad )->get_status() );
	}

	public function test_the_capability_filter_changes_the_capability() {
		$this->require_multisite();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'perfanalytics_network_capability', static fn() => 'manage_options' );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status() );
	}

	public function test_budget_on_a_101_site_fixture() {
		global $wpdb;
		$this->require_multisite();
		$ids = self::factory()->blog->create_many( 101 );
		$this->assertCount( 101, $ids );
		$today = gmdate( 'Y-m-d' );
		foreach ( array_slice( $ids, 0, 3 ) as $id ) {
			switch_to_blog( $id );
			update_option( 'active_plugins', array( plugin_basename( PERFANALYTICS_FILE ) ) );
			Tables::install();
			restore_current_blog();
		}
		$one = Roll::totals( $today, $today, 1 );
		$two = Roll::totals( $today, $today, 2 );
		$this->assertCount( 100, $one['sites'] );
		$this->assertGreaterThanOrEqual( 1, count( $two['sites'] ) );
		$this->assertSame( $one['pages'], $two['pages'] );

		$active = array();
		foreach ( $one['sites'] as $row ) {
			if ( 'ok' === $row['status'] ) {
				$active[] = $row['id'];
			}
		}
		$this->assertNotEmpty( $active );
		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		Roll::totals( $today, $today, 1 );
		remove_filter( 'query', $capture );

		$ours = array_values( array_filter( $queries, static fn( $q ) => false !== strpos( $q, 'perfanalytics_page_days' ) ) );
		$this->assertCount( count( $active ), $ours, 'One totals query per counted site.' );
		foreach ( $ours as $q ) {
			$this->assertStringContainsString( 'SUM(', $q );
			$plan = $wpdb->get_results( 'EXPLAIN ' . $q, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// An empty plan would let the loop below pass without checking anything.
			$this->assertNotEmpty( $plan, 'EXPLAIN returned no plan for: ' . $q );
			foreach ( (array) $plan as $step ) {
				$this->assertNotSame( 'ALL', $step['type'] ?? '' );
			}
		}
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * Create a site with the tables and one row of views today.
	 *
	 * @param int  $views  Views to seed.
	 * @param bool $active Whether the plugin is active on the site.
	 */
	private function site( int $views, bool $active = true ): int {
		global $wpdb;
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		update_option( 'active_plugins', $active ? array( plugin_basename( PERFANALYTICS_FILE ) ) : array() );
		Tables::install();
		$names = Tables::names();
		$wpdb->insert( $names['paths'], array( 'path' => '/a' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		Tables::upsert_page_days( array( array( gmdate( 'Y-m-d' ), (int) $wpdb->insert_id, $views ) ) );
		restore_current_blog();
		return $id;
	}

	private function drop_page_days(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Tables::names()['page_days'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
