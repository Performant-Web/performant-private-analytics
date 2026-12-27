<?php
/**
 * Plugin entry point.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Beacon\Printer::register();
		Collect\HitRoute::register();
		Aggregate\Flusher::register();
		Retention\Cleaner::register();
		Report\Routes::register();
		Admin\Status::register();
		Admin\AnalyticsScreen::register();
		Admin\Tools::register();
		Admin\Diagnostics::register();
		Admin\PrivacyText::register();
		Export\Csv::register();
		if ( is_multisite() ) {
			Network\Routes::register();
			Network\Screen::register();
		}

		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfanalytics_loaded' );
	}

	/**
	 * Declare HPOS and block checkout compatible, so WooCommerce stops listing us as unknown.
	 * We never read order data, so there is nothing for HPOS to migrate. Does nothing without WooCommerce.
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFANALYTICS_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFANALYTICS_FILE, true );
	}
}
