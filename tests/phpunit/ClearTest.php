<?php
/**
 * Admin\Tools: POST /clear (SPEC §8 F6, §12).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\Tools;
use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables and the real buffer folder.
 */
class ClearTest extends WP_UnitTestCase {

	/**
	 * The real buffer.
	 *
	 * @var File
	 */
	private File $buffer;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Tables::install();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->buffer = new File();
		$this->buffer->ensure_dir();
		$this->buffer->clear();
		AnalyticsFixture::seed_small();
		Tables::upsert_notfound_days( array( array( gmdate( 'Y-m-d' ), 1, 3 ) ) );
		$this->buffer->append( time(), '/a/', '(direct)' );
		$this->buffer->append( time(), '/b/', 'example.com' );
		$this->buffer->rotate();
		$this->buffer->append( time(), '/c/', '(direct)' );
		update_option( 'perfanalytics_retention_months', 6 );
		update_option( 'perfanalytics_count_logged_in', '1' );
		update_option(
			'perfanalytics_state',
			array(
				'last_flush'     => 1700000000,
				'last_error'     => 'db_error',
				'dropped'        => 12,
				'trimmed_before' => '2026-01-01',
			)
		);
	}

	public function tear_down() {
		$this->buffer->clear();
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Rows per table.
	 *
	 * @return array<string,int>
	 */
	private function counts(): array {
		global $wpdb;
		$out = array();
		foreach ( Tables::names() as $short => $name ) {
			$out[ $short ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		return $out;
	}

	private function post( bool $nonce = true ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-private-analytics/v1/clear' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_clear_empties_tables_and_buffer_and_keeps_settings(): void {
		$this->assertSame( 3, $this->buffer->count() );
		$this->assertSame( 1, $this->counts()['notfound_days'] );
		$response = $this->post();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'cleared' => true ), $response->get_data() );
		foreach ( $this->counts() as $table => $rows ) {
			$this->assertSame( 0, $rows, $table );
		}
		$this->assertSame( 0, $this->buffer->count() );
		$this->assertSame( array(), $this->buffer->batches() );
		$this->assertFileDoesNotExist( $this->buffer->dir() . 'buffer.php' );
		$this->assertSame( 0, $this->buffer->take_dropped() );
		$this->assertSame( 6, (int) get_option( 'perfanalytics_retention_months' ) );
		$this->assertSame( '1', get_option( 'perfanalytics_count_logged_in' ) );
		$this->assertSame( array( 'last_flush' => 1700000000 ) + Lifecycle::STATE_DEFAULTS, get_option( 'perfanalytics_state' ) );
	}

	public function test_editor_and_missing_nonce_are_refused_and_nothing_changes(): void {
		$before = $this->counts();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( false )->get_status() );
		$this->assertSame( $before, $this->counts() );
		$this->assertSame( 3, $this->buffer->count() );
	}

	/**
	 * Rows, buffer files and buffer count: what a refused clear must leave alone.
	 *
	 * @return array{0:array<string,int>,1:array<string,string>,2:int}
	 */
	private function state(): array {
		$found = glob( $this->buffer->dir() . '*' );
		$files = array();
		foreach ( false === $found ? array() : $found as $file ) {
			$files[ basename( $file ) ] = (string) md5_file( $file );
		}
		return array( $this->counts(), $files, $this->buffer->count() );
	}

	/**
	 * Run the no-JavaScript handler and return the status wp_die() refused it with.
	 *
	 * @param array<string,string> $post The form fields.
	 * @throws \RuntimeException Carries the refusal status, which the wp_die() filter throws.
	 */
	private function form_refusal_status( array $post ): int {
		add_filter( 'wp_die_handler', static fn() => static fn( $message, $title, $args ) => throw new \RuntimeException( 'died ' . (int) $args['response'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$_POST = $post;
		ob_start();
		try {
			Tools::handle_post();
			$this->fail( 'expected a refusal' );
		} catch ( \RuntimeException $e ) {
			return (int) substr( $e->getMessage(), strlen( 'died ' ) );
		} finally {
			ob_end_clean();
			$_POST = array();
		}
	}

	/**
	 * The confirmed clear form, with the given nonce (or none).
	 *
	 * @param string|null $nonce The nonce, or null to leave it out.
	 * @return array<string,string>
	 */
	private function clear_form( ?string $nonce ): array {
		$form = array(
			'action'    => Tools::ACTION,
			'confirmed' => '1',
		);
		if ( null !== $nonce ) {
			$form['_wpnonce'] = $nonce;
		}
		return $form;
	}

	public function test_form_refuses_an_editor_with_403_and_changes_nothing(): void {
		$before = $this->state();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->form_refusal_status( $this->clear_form( wp_create_nonce( Tools::NONCE ) ) ) );
		$this->assertSame( $before, $this->state() );
	}

	public function test_form_refuses_an_administrator_with_no_nonce_and_changes_nothing(): void {
		$before = $this->state();
		$this->assertSame( 403, $this->form_refusal_status( $this->clear_form( null ) ) );
		$this->assertSame( $before, $this->state() );
	}

	public function test_form_refuses_an_administrator_with_a_wrong_nonce_and_changes_nothing(): void {
		$before = $this->state();
		// A real nonce, but minted for another form: it must not unlock this one.
		$this->assertSame( 403, $this->form_refusal_status( $this->clear_form( wp_create_nonce( Tools::SETTINGS_ACTION ) ) ) );
		$this->assertSame( $before, $this->state() );
	}

	public function test_a_database_error_is_a_500(): void {
		$this->drop_all();
		$response = $this->post();
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfanalytics_clear_failed', $response->as_error()->get_error_code() );
	}
}
