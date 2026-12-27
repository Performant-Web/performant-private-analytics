<?php
/**
 * Network\Screen (SPEC §8 F12, §9 component 21).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Network\Screen;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * Multisite tests skip on a single site.
 */
class NetworkScreenTest extends WP_UnitTestCase {

	public function test_single_site_adds_no_menu() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		remove_all_actions( 'network_admin_menu' );
		Screen::register();
		$this->assertFalse( has_action( 'network_admin_menu', array( Screen::class, 'add_menu' ) ) );
	}

	public function test_lists_sites_total_and_left_out_escaped_and_linked() {
		$this->require_multisite();
		$a   = $this->site( 5, 'Alpha' );
		$b   = $this->site( 7, '<script>x</script>' );
		$bad = $this->site( 9, 'Broken' );
		switch_to_blog( $bad );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Tables::names()['page_days'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		restore_current_blog();
		$this->super_admin();

		$html = $this->render();

		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>x</script>', $html );
		$this->assertStringContainsString( 'Not counting: its analytics tables are missing', $html );
		$this->assertMatchesRegularExpression( '/\d+ sites? (is|are) not counted in the total/', $html );
		$this->assertStringContainsString( '<th>12</th>', $html );
		$this->assertStringContainsString( esc_url( get_admin_url( $a, 'index.php?page=performant-private-analytics' ) ), $html );
		$this->assertStringContainsString( esc_url( get_admin_url( $b, 'index.php?page=performant-private-analytics' ) ), $html );
	}

	public function test_menu_is_absent_for_a_site_admin() {
		$this->require_multisite();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( current_user_can( Screen::capability() ) );
		$this->expectException( \WPDieException::class );
		$this->render();
	}

	public function test_menu_is_added_for_a_super_admin() {
		$this->require_multisite();
		$this->super_admin();
		global $submenu;
		Screen::add_menu();
		$slugs = array_column( $submenu['index.php'] ?? array(), 2 );
		$this->assertContains( Screen::SLUG, $slugs );
	}

	private function render(): string {
		ob_start();
		try {
			Screen::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	private function super_admin(): void {
		wp_set_current_user( self::factory()->user->create() );
		grant_super_admin( get_current_user_id() );
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	private function site( int $views, string $name ): int {
		global $wpdb;
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		update_option( 'blogname', $name );
		update_option( 'active_plugins', array( plugin_basename( PERFANALYTICS_FILE ) ) );
		Tables::install();
		$wpdb->insert( Tables::names()['paths'], array( 'path' => '/a' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		Tables::upsert_page_days( array( array( gmdate( 'Y-m-d' ), (int) $wpdb->insert_id, $views ) ) );
		restore_current_blog();
		return $id;
	}
}
