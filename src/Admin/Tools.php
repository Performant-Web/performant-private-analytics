<?php
/**
 * Analytics → Tools: the CSV export form and Clear all data.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Export\Csv;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Report\Routes;
use Performant\PrivateAnalytics\Store\Tables;
use WP_Error;
use WP_REST_Response;

/**
 * SPEC §9 component 17, §8 F5 and F6. With JavaScript, Clear all data is a confirm() and POST /clear;
 * without it, the button posts to a confirmation page (design-guidance 12).
 */
final class Tools {

	public const ROUTE  = '/clear';
	public const ACTION = 'perfanalytics_clear_confirm';
	public const NONCE  = 'perfanalytics_clear';

	/**
	 * Hook the route and the no-JavaScript action.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add_route' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_post' ) );
	}

	/**
	 * Register POST /clear.
	 */
	public static function add_route(): void {
		register_rest_route(
			Routes::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_rest' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ) ? true : new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to clear the data.', 'performant-private-analytics' ), array( 'status' => rest_authorization_required_code() ) ),
			)
		);
	}

	/**
	 * Clear, and answer.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_rest() {
		if ( ! self::clear() ) {
			return new WP_Error( 'perfanalytics_clear_failed', __( 'The data could not be deleted. Try again, or ask your host to check the database.', 'performant-private-analytics' ), array( 'status' => 500 ) );
		}
		return new WP_REST_Response( array( 'cleared' => true ) );
	}

	/**
	 * Without JavaScript: show the confirmation page, or clear when it was confirmed. Ends the request.
	 */
	public static function handle_post(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		$back = admin_url( 'index.php?page=' . AnalyticsScreen::SLUG . '&tab=tools' );
		if ( ! isset( $_POST['confirmed'] ) ) {
			$form  = '<p>' . esc_html__( "Delete all analytics data? This can't be undone.", 'performant-private-analytics' ) . '</p>';
			$form .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="confirmed" value="1">';
			$form .= wp_nonce_field( self::NONCE, '_wpnonce', true, false );
			$form .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, delete all data', 'performant-private-analytics' ) . '</button> <a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'performant-private-analytics' ) . '</a></p></form>';
			wp_die( $form, esc_html__( 'Clear all data', 'performant-private-analytics' ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		}
		wp_safe_redirect( add_query_arg( 'perfanalytics_cleared', self::clear() ? '1' : '0', $back ) );
		exit;
	}

	/**
	 * Empty the three tables and the buffer; reset the state but keep last_flush. Settings stay.
	 */
	public static function clear(): bool {
		global $wpdb;
		$ok = array() === Tables::verify();
		if ( $ok ) {
			$suppressed = $wpdb->suppress_errors( true );
			foreach ( Tables::names() as $name ) {
				// TRUNCATE needs the DROP privilege some hosts withhold; DELETE does the same job, slower.
				if ( false === $wpdb->query( "TRUNCATE TABLE {$name}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
					$ok = false !== $wpdb->query( "DELETE FROM {$name}" ) && $ok; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}
			}
			$wpdb->suppress_errors( $suppressed );
		}
		$ok    = ( new File() )->clear() && $ok;
		$state = get_option( 'perfanalytics_state', array() );
		$last  = is_array( $state ) ? (int) ( $state['last_flush'] ?? 0 ) : 0;
		update_option( 'perfanalytics_state', array( 'last_flush' => $last ) + Lifecycle::STATE_DEFAULTS, false );
		return $ok;
	}

	/**
	 * Print the tab: the export form and the Clear all data section.
	 */
	public static function render(): void {
		if ( isset( $_GET['perfanalytics_cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			$done = '1' === $_GET['perfanalytics_cleared']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice inline ' . ( $done ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $done ? __( 'All analytics data was deleted.', 'performant-private-analytics' ) : __( 'The data could not be deleted. Try again, or ask your host to check the database.', 'performant-private-analytics' ) ) . '</p></div>';
		}
		echo '<h2>' . esc_html__( 'Export', 'performant-private-analytics' ) . '</h2>';
		echo '<form method="post" class="perfanalytics-export" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( Csv::ACTION ) . '">';
		wp_nonce_field( Csv::ACTION );
		echo '<p>';
		AnalyticsScreen::range_fields( '30d', '', '' );
		echo '</p><p><button type="submit" name="type" value="pages" class="button">' . esc_html__( 'Export pages (CSV)', 'performant-private-analytics' ) . '</button> ';
		echo '<button type="submit" name="type" value="referrers" class="button">' . esc_html__( 'Export referrers (CSV)', 'performant-private-analytics' ) . '</button></p></form>';

		echo '<h2>' . esc_html__( 'Clear all data', 'performant-private-analytics' ) . '</h2>';
		echo '<p>' . esc_html__( "Deletes every stored view and referrer count, and any views not yet counted. Settings are kept. This can't be undone.", 'performant-private-analytics' ) . '</p>';
		echo '<div class="notice inline perfanalytics-clear-notice" role="status" hidden><p></p></div>';
		echo '<form method="post" class="perfanalytics-clear" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-confirm="' . esc_attr__( "Delete all analytics data? This can't be undone.", 'performant-private-analytics' ) . '" data-done="' . esc_attr__( 'All analytics data was deleted.', 'performant-private-analytics' ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Clear all data', 'performant-private-analytics' ) . '</button></form>';
	}
}
