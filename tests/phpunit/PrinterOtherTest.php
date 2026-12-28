<?php
/**
 * The beacon on 404 and search pages (F11).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Beacon\Printer;
use WP_UnitTestCase;

/**
 * Covers Printer with perfanalytics_count_other on and off.
 */
class PrinterOtherTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'perfanalytics_count_logged_in', '0' );
	}

	private function footer(): string {
		$this->setExpectedDeprecated( 'the_block_template_skip_link' );
		ob_start();
		do_action( 'wp_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return (string) ob_get_clean();
	}

	public function test_off_prints_nothing_on_404_or_search(): void {
		update_option( 'perfanalytics_count_other', '0' );
		foreach ( array( '/?p=999999', '/?s=secret+term' ) as $url ) {
			$this->go_to( $url );
			$this->assertStringNotContainsString( 'perfanalytics-beacon', $this->footer(), $url );
		}
	}

	public function test_on_prints_kind_on_404(): void {
		update_option( 'perfanalytics_count_other', '1' );
		$this->go_to( '/?p=999999' );
		$this->assertSame( 'nf', Printer::kind() );
		$html = $this->footer();
		$this->assertStringContainsString( 'perfanalytics-beacon', $html );
		$this->assertStringContainsString( 'var k="nf"', $html );
	}

	public function test_on_prints_kind_on_search_without_the_term(): void {
		update_option( 'perfanalytics_count_other', '1' );
		$this->go_to( '/?s=secret+term' );
		$this->assertSame( 's', Printer::kind() );
		preg_match( '#<script[^>]*id="perfanalytics-beacon".*?</script>#s', $this->footer(), $m );
		$html = $m[0] ?? '';
		$this->assertStringContainsString( 'var k="s"', $html );
		$this->assertStringNotContainsString( 'secret', $html );
		$this->assertStringNotContainsString( 'term', $html );
	}

	public function test_other_exclusions_still_win(): void {
		update_option( 'perfanalytics_count_other', '1' );
		$this->go_to( '/?feed=rss2&s=x' );
		$this->assertFalse( Printer::should_print() );
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$this->go_to( '/?p=999999' );
		$this->assertFalse( Printer::should_print() );
	}

	public function test_preview_on_404_and_search_prints_nothing(): void {
		update_option( 'perfanalytics_count_other', '1' );
		update_option( 'perfanalytics_count_logged_in', '1' ); // Isolates the preview check from the logged-in one.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		foreach ( array( '/?p=999999&preview=true', '/?s=secret+term&preview=true' ) as $url ) {
			$this->go_to( $url );
			$this->assertSame( 'true', get_query_var( 'preview' ), $url );
			$this->assertFalse( Printer::should_print(), $url );
			$this->assertStringNotContainsString( 'perfanalytics-beacon', $this->footer(), $url );
		}
	}

	public function test_no_queries(): void {
		update_option( 'perfanalytics_count_other', '1' );
		$this->go_to( '/?s=secret+term' );
		get_option( 'perfanalytics_count_other' );
		get_option( 'perfanalytics_count_logged_in' );
		get_option( 'permalink_structure' ); // Loaded by core on a real request.
		global $wpdb;
		$before = $wpdb->num_queries;
		$seen   = array();
		add_filter(
			'query',
			static function ( $q ) use ( &$seen ) {
				$seen[] = $q;
				return $q;
			}
		);
		Printer::should_print();
		ob_start();
		Printer::print_beacon();
		ob_end_clean();
		$this->assertSame( $before, $wpdb->num_queries, implode( "\n", $seen ) );
	}
}
