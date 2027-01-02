<?php
/**
 * The beacon printer.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use WP_UnitTestCase;

/**
 * Covers Beacon\Printer: where the beacon is and isn't printed.
 */
class PrinterTest extends WP_UnitTestCase {

	/**
	 * The post the tests view.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	public function set_up() {
		parent::set_up();
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'Hello' ) );
		update_option( 'perfanalytics_count_logged_in', '0' );
		update_option( 'perfanalytics_count_other', '0' ); // Excluded pages below rely on the default, whatever an earlier class committed.
	}

	private function footer( bool $core_hooks = true ): string {
		if ( $core_hooks ) {
			$this->setExpectedDeprecated( 'the_block_template_skip_link' );
		}
		ob_start();
		do_action( 'wp_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return (string) ob_get_clean();
	}

	private function count_in( string $html ): int {
		return substr_count( $html, 'id="perfanalytics-beacon"' );
	}

	public function test_single_post_gets_one_beacon(): void {
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertSame( 1, $this->count_in( $this->footer() ) );
	}

	/**
	 * Pages that must not be counted.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function excluded_urls(): array {
		return array(
			'feed'   => array( '/?feed=rss2' ),
			'404'    => array( '/?p=999999' ),
			'search' => array( '/?s=hello' ),
			'robots' => array( '/?robots=1' ),
		);
	}

	/**
	 * Excluded pages print nothing.
	 *
	 * @dataProvider excluded_urls
	 * @param string $url Page to visit.
	 */
	public function test_excluded_pages_get_none( string $url ): void {
		$this->go_to( $url );
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
	}

	public function test_preview_embed_customizer_get_none(): void {
		$this->go_to( get_permalink( $this->post_id ) );
		global $wp_query;
		$wp_query->is_preview = true;
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		$wp_query->is_preview = false;

		$wp_query->is_embed = true;
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		$wp_query->is_embed = false;

		global $wp_customize;
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		$wp_customize = new \WP_Customize_Manager(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_customize->start_previewing_theme();
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		$wp_customize->stop_previewing_theme();
		$wp_customize = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function test_admin_ajax_login_rest_get_none(): void {
		$this->go_to( get_permalink( $this->post_id ) );

		set_current_screen( 'dashboard' );
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		set_current_screen( 'front' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$GLOBALS['pagenow'] = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( 1, $this->count_in( $this->footer() ) );
	}

	/**
	 * A REST request prints nothing (SPEC §6 rule 5). REST_REQUEST can't be undefined once set,
	 * so the request is simulated in its own process: the public view prints first, then the constant is set.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rest_request_gets_none(): void {
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertSame( 1, $this->count_in( $this->footer() ) );

		define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, set by a REST request.
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
	}

	public function test_logged_in_follows_the_option(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
		update_option( 'perfanalytics_count_logged_in', '1' );
		$this->assertSame( 1, $this->count_in( $this->footer() ) );
	}

	public function test_filter_removes_it(): void {
		$this->go_to( get_permalink( $this->post_id ) );
		add_filter( 'perfanalytics_should_print_beacon', '__return_false' );
		$this->assertSame( 0, $this->count_in( $this->footer() ) );
	}

	public function test_printing_runs_no_queries(): void {
		global $wpdb;
		$this->go_to( get_permalink( $this->post_id ) );
		get_option( 'perfanalytics_count_logged_in' );
		remove_all_actions( 'wp_footer' ); // Core and theme footer hooks run their own queries; measure ours.
		\Performant\PrivateAnalytics\Beacon\Printer::register();
		$this->footer( false ); // Warm the object cache as a real request has (options are autoloaded).
		$before = $wpdb->num_queries;
		$this->assertSame( 1, $this->count_in( $this->footer( false ) ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
