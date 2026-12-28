<?php
/**
 * The public hit route.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Collect\HitRoute;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Collect\HitRoute.
 */
class HitRouteTest extends WP_UnitTestCase {

	private const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';

	private function wipe(): void {
		$dir = ( new File() )->dir();
		foreach ( (array) glob( $dir . '{,.}*', GLOB_BRACE ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	public function set_up() {
		parent::set_up();
		( new File() )->ensure_dir();
		$this->wipe();
		$_SERVER['HTTP_USER_AGENT'] = self::UA;
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_USER_AGENT'] );
		$this->wipe();
		parent::tear_down();
	}

	private function post( $body, string $method = 'POST' ) {
		$request = new WP_REST_Request( $method, '/performant-private-analytics/v1/hit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( is_string( $body ) ? $body : (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	private function buffer_text(): string {
		$file = ( new File() )->dir() . 'buffer.php';
		return file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_valid_post_answers_204_and_appends_one_line() {
		$response = $this->post(
			array(
				'p' => '/hello-world/',
				'r' => 'news.example.net',
			)
		);
		$this->assertSame( 204, $response->get_status() );
		$this->assertNull( $response->get_data() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 1, ( new File() )->count() );
		$this->assertMatchesRegularExpression( "#\t/hello-world/\tnews.example.net\n#", $this->buffer_text() );
	}

	public function test_query_and_fragment_are_not_stored() {
		$this->post(
			array(
				'p' => '/hello-world/?email=a@b.test#top',
				'r' => '',
			)
		);
		$text = $this->buffer_text();
		$this->assertStringContainsString( "\t/hello-world/\t", $text );
		$this->assertStringNotContainsString( 'email', $text );
	}

	public function test_own_host_referrer_is_counted_without_a_domain() {
		$this->post(
			array(
				'p' => '/a/',
				'r' => wp_parse_url( home_url(), PHP_URL_HOST ),
			)
		);
		$this->assertMatchesRegularExpression( "#\t/a/\t\n#", $this->buffer_text() );
	}

	/**
	 * A bad body is refused and nothing is stored.
	 *
	 * @dataProvider bad_bodies
	 * @param mixed $body Body or array.
	 */
	public function test_bad_bodies_answer_400_and_store_nothing( $body ) {
		$response = $this->post( $body );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 0, ( new File() )->count() );
		$this->assertSame( '', $this->buffer_text() );
	}

	/**
	 * Bodies the route must refuse.
	 */
	public function bad_bodies(): array {
		return array(
			'long path'     => array( array( 'p' => '/' . str_repeat( 'a', 255 ) ) ),
			'no slash'      => array( array( 'p' => 'hello' ) ),
			'array path'    => array( array( 'p' => array( '/a' ) ) ),
			'number path'   => array( array( 'p' => 5 ) ),
			'array referer' => array( array( 'p' => '/a', 'r' => array( 'x' ) ) ), // phpcs:ignore
			'missing path'  => array( array( 'r' => 'x.org' ) ),
			'big body'      => array( '{"p":"/a","r":"","x":"' . str_repeat( 'x', 1030 ) . '"}' ),
			'not json'      => array( 'p=/a' ),
		);
	}

	public function test_get_is_refused_and_writes_nothing() {
		$response = $this->post( array( 'p' => '/a' ), 'GET' );
		$this->assertContains( $response->get_status(), array( 404, 405 ) );
		$this->assertSame( 0, ( new File() )->count() );
	}

	public function test_bot_is_answered_204_and_the_agent_is_stored_nowhere() {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
		$response                   = $this->post( array( 'p' => '/a' ) );
		$this->assertSame( 204, $response->get_status() );
		$this->assertSame( 0, ( new File() )->count() );
		$this->assertSame( '', $this->buffer_text() );
		foreach ( (array) glob( ( new File() )->dir() . '*' ) as $f ) {
			$this->assertStringNotContainsString( 'Googlebot', (string) file_get_contents( $f ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A test searching every option.
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE '%Googlebot%'" ) );
	}

	public function test_full_buffer_answers_204_and_counts_a_drop() {
		add_filter( 'perfanalytics_buffer_cap', static fn() => 1 );
		$this->post( array( 'p' => '/first' ) );
		$response = $this->post( array( 'p' => '/second' ) );
		$this->assertSame( 204, $response->get_status() );
		$this->assertSame( 1, ( new File() )->count() );
		$this->assertStringNotContainsString( '/second', $this->buffer_text() );
		$this->assertSame( 1, ( new File() )->take_dropped() );
	}

	private function set_other( string $value ): void {
		update_option( 'perfanalytics_count_other', $value );
	}

	public function test_nf_hit_stores_the_stripped_path_and_kind() {
		$this->set_other( '1' );
		$response = $this->post( '{"p":"/no-such-page/?x=1#a","k":"nf"}' );
		$this->assertSame( 204, $response->get_status() );
		$this->assertStringContainsString( "\t/no-such-page/\t\tnf\n", $this->buffer_text() );
		$this->assertSame( array( array( 1, '/no-such-page/', '', 'nf' ) ), $this->read_lines() );
	}

	public function test_search_hit_stores_an_empty_path_even_when_one_is_sent() {
		$this->set_other( '1' );
		$this->assertSame( 204, $this->post( '{"k":"s"}' )->get_status() );
		$this->assertSame( 204, $this->post( '{"k":"s","p":"/?s=secret"}' )->get_status() );
		$lines = $this->read_lines();
		$this->assertCount( 2, $lines );
		foreach ( $lines as $line ) {
			$this->assertSame( array( '', '', 's' ), array_slice( $line, 1 ) );
		}
		$this->assertStringNotContainsString( 'secret', $this->buffer_text() );
	}

	/**
	 * Each kind takes the same route.
	 *
	 * @dataProvider bad_kinds
	 * @param string $body Request body.
	 */
	public function test_a_bad_kind_or_a_nf_without_a_path_is_400_and_stores_nothing( string $body ) {
		$this->set_other( '1' );
		$this->assertSame( 400, $this->post( $body )->get_status() );
		$this->assertSame( '', $this->buffer_text() );
	}

	public function bad_kinds(): array {
		return array(
			array( '{"p":"/a/","k":"x"}' ),
			array( '{"p":"/a/","k":""}' ),
			array( '{"p":"/a/","k":"page"}' ),
			array( '{"p":"/a/","k":1}' ),
			array( '{"k":"nf"}' ),
			'number path, k s'   => array( '{"k":"s","p":5}' ),
			'path over 255, k s' => array( '{"k":"s","p":"' . str_repeat( 'a', 1100 ) . '"}' ),
		);
	}

	/**
	 * A valid not-found hit padded past the body cap is refused by the cap alone: its path is under 255 characters.
	 */
	public function test_a_nf_body_over_the_cap_with_a_valid_path_is_400_and_stores_nothing() {
		$this->set_other( '1' );
		$body = '{"p":"/no-such-page/","k":"nf","x":"' . str_repeat( 'x', 1000 ) . '"}';
		$this->assertGreaterThan( HitRoute::MAX_BODY, strlen( $body ) );
		$this->assertSame( 400, $this->post( $body )->get_status() );
		$this->assertSame( 0, ( new File() )->count() );
		$this->assertSame( '', $this->buffer_text() );
	}

	public function test_with_the_setting_off_nf_and_s_hits_answer_204_and_store_nothing() {
		$this->set_other( '0' );
		$this->assertSame( 204, $this->post( '{"p":"/gone/","k":"nf"}' )->get_status() );
		$this->assertSame( 204, $this->post( '{"k":"s"}' )->get_status() );
		$this->assertSame( '', $this->buffer_text() );
	}

	/**
	 * Parsed lines of the buffer.
	 *
	 * @return array<int,array<int,mixed>>
	 */
	private function read_lines(): array {
		$buffer = new File();
		$buffer->rotate();
		$batches = $buffer->batches();
		return array() === $batches ? array() : array_map(
			static fn( array $l ): array => array( 1, $l[1], $l[2], $l[3] ),
			$buffer->read( $batches[0], 10 )
		);
	}
}
