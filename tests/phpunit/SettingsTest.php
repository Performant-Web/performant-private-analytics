<?php
/**
 * Admin\Tools settings: POST /settings and the shared save() (SPEC §8 F7, F8, F9).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\Tools;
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
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfanalytics_bad_retention', $response->as_error()->get_error_code() );
		$this->assertSame( 'Keep data for must be a whole number of months from 1 to 120.', $response->as_error()->get_error_message() );
		$this->assert_unchanged();
		$this->assertTrue( is_wp_error( Tools::save( (string) $value, true, true ) ) );
		$this->assert_unchanged();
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
