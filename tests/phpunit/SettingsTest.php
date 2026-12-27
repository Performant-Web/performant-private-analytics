<?php
/**
 * Admin\Tools settings: POST /settings and the shared save() (SPEC §8 F7, F8, F9).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\Tools;
use Performant\PrivateAnalytics\Store\Tables;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The route and save() share one validation.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'perfanalytics_retention_months', 24, false );
		update_option( 'perfanalytics_count_logged_in', '0', true );
		update_option( 'perfanalytics_keep_data', '0', false );
		update_option( 'perfanalytics_count_other', '0', true );
		Tables::install();
	}

	/**
	 * Post to the route.
	 *
	 * @param array<string,mixed> $body  JSON body.
	 * @param bool                $nonce Send the REST nonce.
	 */
	private function post( array $body, bool $nonce = true ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-private-analytics/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function assert_unchanged(): void {
		$this->assertSame( 24, (int) get_option( 'perfanalytics_retention_months' ) );
		$this->assertSame( '0', get_option( 'perfanalytics_count_logged_in' ) );
		$this->assertSame( '0', get_option( 'perfanalytics_keep_data' ) );
		$this->assertSame( '0', get_option( 'perfanalytics_count_other' ) );
	}

	public function test_saving_stores_values_and_autoload(): void {
		$response = $this->post(
			array(
				'retention_months' => 6,
				'count_logged_in'  => true,
				'keep_data'        => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'retention_months' => 6,
				'count_logged_in'  => true,
				'keep_data'        => true,
				'count_other'      => false,
			),
			$response->get_data()
		);
		$this->assertSame( 6, (int) get_option( 'perfanalytics_retention_months' ) );
		$this->assertSame( '1', get_option( 'perfanalytics_count_logged_in' ) );
		$this->assertSame( '1', get_option( 'perfanalytics_keep_data' ) );
		wp_cache_delete( 'alloptions', 'options' );
		$autoloaded = wp_load_alloptions();
		$this->assertArrayHasKey( 'perfanalytics_count_logged_in', $autoloaded );
		$this->assertArrayNotHasKey( 'perfanalytics_retention_months', $autoloaded );
		$this->assertArrayNotHasKey( 'perfanalytics_keep_data', $autoloaded );
	}

	/**
	 * Retention values that must be refused.
	 *
	 * @return array<string,array{mixed}>
	 */
	public function bad_retention(): array {
		return array(
			'zero'     => array( 0 ),
			'too high' => array( 121 ),
			'text'     => array( 'abc' ),
			'decimal'  => array( 6.5 ),
			'missing'  => array( null ),
		);
	}

	/**
	 * A bad retention is a 400 and nothing is stored.
	 *
	 * @dataProvider bad_retention
	 * @param mixed $value Retention value.
	 */
	public function test_bad_retention_is_refused_and_nothing_changes( $value ): void {
		$response = $this->post(
			array(
				'retention_months' => $value,
				'count_logged_in'  => true,
				'keep_data'        => true,
				'count_other'      => true,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfanalytics_bad_retention', $response->as_error()->get_error_code() );
		$this->assertSame( 'Keep data for must be a whole number of months from 1 to 120.', $response->as_error()->get_error_message() );
		$this->assert_unchanged();
		$this->assertTrue( is_wp_error( Tools::save( (string) $value, true, true ) ) );
		$this->assert_unchanged();
	}

	public function test_count_other_is_stored_autoloaded_and_answered(): void {
		$response = $this->post(
			array(
				'retention_months' => 24,
				'count_other'      => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['count_other'] );
		$this->assertSame( '1', get_option( 'perfanalytics_count_other' ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayHasKey( 'perfanalytics_count_other', wp_load_alloptions() );
	}

	public function test_count_other_absent_means_off(): void {
		update_option( 'perfanalytics_count_other', '1', true );
		$response = $this->post( array( 'retention_months' => 24 ) );
		$this->assertFalse( $response->get_data()['count_other'] );
		$this->assertSame( '0', get_option( 'perfanalytics_count_other' ) );
	}

	public function test_form_save_maps_count_other_to_the_stored_value(): void {
		$this->assertSame( true, Tools::save( '24', false, false, true )['count_other'] );
		$this->assertSame( '1', get_option( 'perfanalytics_count_other' ) );
		$this->assertSame( false, Tools::save( '24', false, false, false )['count_other'] );
		$this->assertSame( '0', get_option( 'perfanalytics_count_other' ) );
	}

	public function test_turning_count_other_off_deletes_no_not_found_rows(): void {
		Tables::upsert_notfound_days( array( array( gmdate( 'Y-m-d' ), 1, 3 ) ) );
		$table  = Tables::names()['notfound_days'];
		$before = (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$this->assertGreaterThan( 0, $before );
		update_option( 'perfanalytics_count_other', '1', true );
		$this->post(
			array(
				'retention_months' => 24,
				'count_other'      => false,
			)
		);
		$this->assertSame( '0', get_option( 'perfanalytics_count_other' ) );
		$this->assertSame( $before, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	public function test_settings_tab_checks_the_count_other_box_when_on(): void {
		update_option( 'perfanalytics_count_other', '1', true );
		ob_start();
		Tools::render_settings();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="perfanalytics-count_other" name="count_other" value="1" checked=.checked.>/', $html );
		$this->assertStringContainsString( 'Also count 404 and search-result pages', $html );
		$this->assertStringContainsString( 'Search terms are never stored.', $html );
	}

	public function test_settings_tab_leaves_the_count_other_box_unchecked_when_off(): void {
		ob_start();
		Tools::render_settings();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="perfanalytics-count_other" name="count_other" value="1">/', $html );
	}

	public function test_subscriber_is_refused_count_other(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$response = $this->post(
			array(
				'retention_months' => 24,
				'count_other'      => true,
			)
		);
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( '0', get_option( 'perfanalytics_count_other' ) );
	}

	public function test_the_form_path_accepts_digit_strings_and_the_limits(): void {
		$this->assertIsArray( Tools::save( '1', false, false ) );
		$this->assertIsArray( Tools::save( '120', false, false ) );
		$this->assertTrue( is_wp_error( Tools::save( '6.5', false, false ) ) );
		$this->assertSame( 120, (int) get_option( 'perfanalytics_retention_months' ) );
	}

	public function test_editor_and_missing_nonce_are_refused_and_nothing_changes(): void {
		$body = array(
			'retention_months' => 6,
			'count_logged_in'  => true,
			'keep_data'        => true,
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( $body )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( $body, false )->get_status() );
		$this->assert_unchanged();
	}

	/**
	 * Run the form handler with $_POST and report whether wp_die() refused it.
	 *
	 * @param array<string,string> $post The form fields.
	 */
	private function form_refused( array $post ): bool {
		$_POST = $post;
		try {
			Tools::handle_settings_post();
			return false;
		} catch ( \WPDieException $e ) {
			return true;
		} finally {
			$_POST = array();
		}
	}

	public function test_the_form_is_refused_without_a_nonce_or_for_an_editor(): void {
		$this->assertTrue( $this->form_refused( array( 'retention_months' => '6' ) ) );
		$this->assert_unchanged();
		$nonce = wp_create_nonce( Tools::SETTINGS_ACTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue(
			$this->form_refused(
				array(
					'retention_months' => '6',
					'_wpnonce'         => $nonce,
				)
			)
		);
		$this->assert_unchanged();
	}
}
