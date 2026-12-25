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
		Export\Csv::register();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfanalytics_loaded' );
	}
}
