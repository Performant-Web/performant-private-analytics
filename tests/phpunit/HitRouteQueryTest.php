<?php
/**
 * The hit route runs no query of ours.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Buffer\File;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers SPEC §10 for Collect\HitRoute.
 */
class HitRouteQueryTest extends WP_UnitTestCase {

	public function test_valid_post_runs_no_queries_and_appends_one_line() {
		global $wpdb;
		$buffer = new File();
		$buffer->ensure_dir();
		foreach ( (array) glob( $buffer->dir() . 'buffer.php' ) as $f ) {
			unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';
		wp_set_current_user( 0 );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		home_url(); // Autoloaded options are read before the measurement.
		$before  = $buffer->count();
		$request = new WP_REST_Request( 'POST', '/performant-private-analytics/v1/hit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{"p":"/a/","r":"example.org"}' );
		$queries  = $wpdb->num_queries;
		$response = rest_do_request( $request );
		$this->assertSame( 204, $response->get_status() );
		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( $before + 1, $buffer->count() );
		unset( $_SERVER['HTTP_USER_AGENT'] );
	}

	/**
	 * Each kind takes the same route.
	 *
	 * @dataProvider other_kinds
	 * @param string $body Request body.
	 */
	public function test_nf_and_s_hits_run_no_queries_and_append_one_line( string $body ) {
		global $wpdb;
		$buffer = new File();
		$buffer->ensure_dir();
		update_option( 'perfanalytics_count_other', '1' );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';
		wp_set_current_user( 0 );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		home_url();
		get_option( 'perfanalytics_count_other' );
		$before  = $buffer->count();
		$request = new WP_REST_Request( 'POST', '/performant-private-analytics/v1/hit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );
		$queries = $wpdb->num_queries;
		$this->assertSame( 204, rest_do_request( $request )->get_status() );
		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( $before + 1, $buffer->count() );
		unset( $_SERVER['HTTP_USER_AGENT'] );
	}

	public function other_kinds(): array {
		return array( array( '{"p":"/gone/","k":"nf"}' ), array( '{"k":"s"}' ) );
	}
}
