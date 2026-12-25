<?php
/**
 * Admin\Diagnostics: the copy-diagnostics block, Site Health section and Tools tab (SPEC §7, CORE C8).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\AnalyticsScreen;
use Performant\PrivateAnalytics\Admin\Diagnostics;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;
use Performant\PrivateAnalytics\Tests\Fixtures\AnalyticsFixture;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/AnalyticsFixture.php';

/**
 * Real tables, as in AnalyticsScreenTest.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	private const LABELS = array(
		'WordPress',
		'Multisite',
		'PHP',
		'Database',
		'Web server',
		'DISABLE_WP_CRON',
		'ALTERNATE_WP_CRON',
		'Home',
		'Plugin version',
		'Database version',
		'Retention months',
		'Count logged-in users',
		'Keep data on uninstall',
		'Active plugins',
		'Theme',
		'Next flush',
		'Next cleanup',
		'Status',
		'Last flush',
		'Last error',
		'Dropped views',
		'Buffered lines',
		'Buffer folder writable',
		'Missing tables',
		'Trimmed before',
		'Table rows (estimate)',
		'Table bytes',
	);

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::install();
		$this->truncate();
		update_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS, false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = array();
		remove_all_filters( 'perfanalytics_view_capability' );
		$this->truncate();
		parent::tear_down();
	}

	private function truncate(): void {
		global $wpdb;
		foreach ( Tables::names() as $name ) {
			$wpdb->query( "TRUNCATE TABLE {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	private function tools_tab(): string {
		$_GET = array( 'tab' => 'tools' );
		ob_start();
		AnalyticsScreen::render();
		return (string) ob_get_clean();
	}

	public function test_block_has_every_label_with_a_value() {
		$lines = Diagnostics::lines();
		foreach ( self::LABELS as $label ) {
			$this->assertArrayHasKey( $label, $lines );
			$this->assertNotSame( '', $lines[ $label ], $label );
		}
		$this->assertStringContainsString( 'Status: green ok', Diagnostics::text() );
	}

	public function test_block_has_no_paths_or_referrer_domains_and_only_the_home_host() {
		global $wpdb;
		AnalyticsFixture::seed_small();
		update_option( 'home', 'http://example.test/blog' );
		$names  = Tables::names();
		$path   = (string) $wpdb->get_var( "SELECT path FROM {$names['paths']} WHERE LENGTH(path) > 1 LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$domain = (string) $wpdb->get_var( "SELECT domain FROM {$names['referrer_days']} WHERE domain LIKE '%.%' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$text   = Diagnostics::text();
		$this->assertNotSame( '', $path );
		$this->assertNotSame( '', $domain );
		$this->assertStringNotContainsString( $path, $text );
		$this->assertStringNotContainsString( $domain, $text );
		$this->assertStringContainsString( 'Home: http://example.test', $text );
		$this->assertStringNotContainsString( '/blog', $text );
	}

	public function test_a_flush_failure_shows_in_status() {
		update_option( 'perfanalytics_state', array_merge( Lifecycle::STATE_DEFAULTS, array( 'last_error' => 'flush_failed' ) ), false );
		$this->assertStringContainsString( 'Status: red flush_failed', Diagnostics::text() );
	}

	public function test_site_health_section_has_the_same_fields() {
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's hook.
		$this->assertArrayHasKey( Diagnostics::SECTION, $info );
		$fields = $info[ Diagnostics::SECTION ]['fields'];
		$this->assertCount( count( Diagnostics::lines() ), $fields );
		foreach ( Diagnostics::lines() as $label => $value ) {
			$this->assertSame( $value, $fields[ sanitize_key( $label ) ]['value'] );
		}
	}

	public function test_tools_tab_holds_the_block_for_an_administrator() {
		$html = $this->tools_tab();
		$this->assertStringContainsString( '<textarea id="perfanalytics-diagnostics"', $html );
		$this->assertStringContainsString( esc_textarea( Diagnostics::text() ), $html );
	}

	public function test_an_editor_does_not_see_the_tab() {
		add_filter( 'perfanalytics_view_capability', static fn() => 'edit_posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringNotContainsString( 'perfanalytics-diagnostics', $this->tools_tab() );
	}
}
