<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFANALYTICS_VERSION' ) );
		$this->assertTrue( defined( 'PERFANALYTICS_FILE' ) );
		$this->assertTrue( defined( 'PERFANALYTICS_DIR' ) );
		$this->assertFileExists( PERFANALYTICS_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFANALYTICS_FILE, false, false );
		$this->assertSame( $data['Version'], PERFANALYTICS_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFANALYTICS_VERSION . "\n", (string) file_get_contents( PERFANALYTICS_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfanalytics_loaded' ) );
	}

	public function test_woocommerce_compatibility_hook_is_registered() {
		Plugin::boot();
		$this->assertNotFalse(
			has_action( 'before_woocommerce_init', array( Plugin::class, 'declare_woocommerce_compatibility' ) )
		);
	}

	public function test_woocommerce_compatibility_is_safe_without_woocommerce() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			$this->markTestSkipped( 'WooCommerce is loaded; the no-WooCommerce path cannot run here.' );
		}
		Plugin::declare_woocommerce_compatibility();
		$this->assertTrue( true );
	}

	public function test_woocommerce_declares_hpos_and_block_checkout_compatible() {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			$this->markTestSkipped( 'WooCommerce not loaded' );
		}
		Plugin::declare_woocommerce_compatibility();
		$basename = plugin_basename( PERFANALYTICS_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$compatible = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( $feature );
			$this->assertContains( $basename, $compatible['compatible'], $feature );
		}
	}
}
