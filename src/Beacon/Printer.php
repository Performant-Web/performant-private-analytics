<?php
/**
 * Decides whether a page gets the beacon, and prints it.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Beacon;

/**
 * Prints the inline beacon in wp_footer on public, countable pages. Runs no queries.
 */
final class Printer {

	/**
	 * Hook into the footer.
	 */
	public static function register(): void {
		add_action( 'wp_footer', array( self::class, 'print_beacon' ), 99 );
	}

	/**
	 * Print the script tag when the page should be counted.
	 */
	public static function print_beacon(): void {
		if ( self::should_print() ) {
			wp_print_inline_script_tag( Script::code( self::kind() ), Script::attributes() );
		}
	}

	/**
	 * The kind of page being viewed: 's' for search results, 'nf' for a 404, else 'page'.
	 */
	public static function kind(): string {
		if ( is_search() ) {
			return 's';
		}
		return is_404() ? 'nf' : 'page';
	}

	/**
	 * A preview, including one on a 404 or search URL, where core's is_preview() is false.
	 */
	private static function is_preview_request(): bool {
		return is_preview() || '' !== get_query_var( 'preview' );
	}

	/**
	 * Whether this request is a countable public view (SPEC §6, F7).
	 */
	public static function should_print(): bool {
		$print = ! (
			is_admin()
			|| 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' )
			|| is_feed()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| wp_doing_ajax()
			|| self::is_preview_request()
			|| is_customize_preview()
			|| ( ( is_404() || is_search() ) && '1' !== get_option( 'perfanalytics_count_other', '0' ) )
			|| is_robots()
			|| is_embed()
			|| ( is_user_logged_in() && '1' !== get_option( 'perfanalytics_count_logged_in', '0' ) )
		);

		/**
		 * Filters whether the beacon is printed on this page.
		 *
		 * @param bool $print Whether to print it.
		 */
		return (bool) apply_filters( 'perfanalytics_should_print_beacon', $print );
	}
}
