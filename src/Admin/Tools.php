<?php
/**
 * Analytics → Tools and Settings: the CSV export form, Clear all data, and the three settings.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Export\Csv;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Report\Routes;
use Performant\PrivateAnalytics\Store\Tables;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * SPEC §9 component 17, §8 F5 and F6. With JavaScript, Clear all data is a confirm() and POST /clear;
 * without it, the button posts to a confirmation page (design-guidance 12).
 */
final class Tools {

	public const ROUTE  = '/clear';
	public const ACTION = 'perfanalytics_clear_confirm';
	public const NONCE  = 'perfanalytics_clear';

	public const SETTINGS_ROUTE  = '/settings';
	public const SETTINGS_ACTION = 'perfanalytics_save_settings';

	/**
	 * Hook the route and the no-JavaScript action.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add_route' ) );
		add_action( 'rest_api_init', array( self::class, 'add_settings_route' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_post' ) );
		add_action( 'admin_post_' . self::SETTINGS_ACTION, array( self::class, 'handle_settings_post' ) );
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
	 * Register POST /settings.
	 */
	public static function add_settings_route(): void {
		register_rest_route(
			Routes::NAMESPACE,
			self::SETTINGS_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_settings_rest' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ) ? true : new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to change the settings.', 'performant-private-analytics' ), array( 'status' => rest_authorization_required_code() ) ),
			)
		);
	}

	/**
	 * Save from a JSON body and answer with the saved values.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_settings_rest( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();
		$saved  = self::save( $params['retention_months'] ?? null, $params['count_logged_in'] ?? false, $params['keep_data'] ?? false, $params['count_other'] ?? false );
		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
	}

	/**
	 * Save the form (no JavaScript needed) and go back to the tab with a notice. Ends the request.
	 */
	public static function handle_settings_post(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::SETTINGS_ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		$months = isset( $_POST['retention_months'] ) ? sanitize_text_field( wp_unslash( $_POST['retention_months'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$saved  = self::save( $months, isset( $_POST['count_logged_in'] ), isset( $_POST['keep_data'] ), isset( $_POST['count_other'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wp_safe_redirect( add_query_arg( 'perfanalytics_settings', is_wp_error( $saved ) ? 'bad_retention' : 'saved', admin_url( 'index.php?page=' . AnalyticsScreen::SLUG . '&tab=settings' ) ) );
		exit;
	}

	/**
	 * Validate, then store all four. Nothing is stored when retention is not a whole number of 1 to 120.
	 *
	 * @param mixed $months      Months to keep.
	 * @param mixed $count_in    Count logged-in users.
	 * @param mixed $keep_data   Keep data on uninstall.
	 * @param mixed $count_other Count 404 and search-result pages (SPEC §8 F11).
	 * @return array{retention_months:int,count_logged_in:bool,keep_data:bool,count_other:bool}|WP_Error
	 */
	public static function save( $months, $count_in, $keep_data, $count_other = false ) {
		$whole = is_int( $months ) || ( is_string( $months ) && 1 === preg_match( '/^\d{1,4}$/', $months ) );
		$whole = $whole ? (int) $months : 0;
		if ( $whole < 1 || $whole > 120 ) {
			return new WP_Error( 'perfanalytics_bad_retention', __( 'Keep data for must be a whole number of months from 1 to 120.', 'performant-private-analytics' ), array( 'status' => 400 ) );
		}
		$count_in    = true === $count_in || 'true' === $count_in || '1' === $count_in || 1 === $count_in;
		$keep_data   = true === $keep_data || 'true' === $keep_data || '1' === $keep_data || 1 === $keep_data;
		$count_other = true === $count_other || 'true' === $count_other || '1' === $count_other || 1 === $count_other;
		update_option( 'perfanalytics_retention_months', $whole, false );
		update_option( 'perfanalytics_count_logged_in', $count_in ? '1' : '0', true );
		update_option( 'perfanalytics_keep_data', $keep_data ? '1' : '0', false );
		// Read on every public 404 and search page, so autoloaded (SPEC §9).
		update_option( 'perfanalytics_count_other', $count_other ? '1' : '0', true );
		return array(
			'retention_months' => $whole,
			'count_logged_in'  => $count_in,
			'keep_data'        => $keep_data,
			'count_other'      => $count_other,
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
	 * Empty every table and the buffer; reset the state but keep last_flush. Settings stay.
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
		echo '<button type="submit" name="type" value="referrers" class="button">' . esc_html__( 'Export referrers (CSV)', 'performant-private-analytics' ) . '</button>';
		// Offered only once the not-found section has ever been on (SPEC §9); the type itself is always valid.
		if ( true === ( new Query() )->shows_notfound() ) {
			echo ' <button type="submit" name="type" value="notfound" class="button">' . esc_html__( 'Export pages not found (CSV)', 'performant-private-analytics' ) . '</button>';
		}
		echo '</p></form>';

		echo '<h2>' . esc_html__( 'Clear all data', 'performant-private-analytics' ) . '</h2>';
		echo '<p>' . esc_html__( "Deletes every stored view and referrer count, and any views not yet counted. Settings are kept. This can't be undone.", 'performant-private-analytics' ) . '</p>';
		echo '<div class="notice inline perfanalytics-clear-notice" role="status" hidden><p></p></div>';
		echo '<form method="post" class="perfanalytics-clear" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-confirm="' . esc_attr__( "Delete all analytics data? This can't be undone.", 'performant-private-analytics' ) . '" data-done="' . esc_attr__( 'All analytics data was deleted.', 'performant-private-analytics' ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Clear all data', 'performant-private-analytics' ) . '</button></form>';
		if ( current_user_can( 'manage_options' ) ) {
			Diagnostics::render();
		}
	}

	/**
	 * Print the Settings tab: a plain form that posts to admin-post.php.
	 */
	public static function render_settings(): void {
		$state = isset( $_GET['perfanalytics_settings'] ) ? sanitize_key( wp_unslash( $_GET['perfanalytics_settings'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'saved' === $state ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Settings saved.', 'performant-private-analytics' ) . '</p></div>';
		} elseif ( 'bad_retention' === $state ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Keep data for must be a whole number of months from 1 to 120.', 'performant-private-analytics' ) . '</p></div>';
		}
		$months = (int) get_option( 'perfanalytics_retention_months', 24 );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::SETTINGS_ACTION ) . '">';
		wp_nonce_field( self::SETTINGS_ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="perfanalytics-retention">' . esc_html__( 'Keep data for', 'performant-private-analytics' ) . '</label></th><td>';
		echo '<input type="number" id="perfanalytics-retention" name="retention_months" min="1" max="120" step="1" class="small-text" value="' . esc_attr( (string) $months ) . '" aria-describedby="perfanalytics-retention-help"> ' . esc_html__( 'months', 'performant-private-analytics' );
		echo '<p class="description" id="perfanalytics-retention-help">' . esc_html__( 'Older daily counts are deleted once a day.', 'performant-private-analytics' ) . '</p></td></tr>';
		self::checkbox_row( 'count_logged_in', __( 'Count logged-in users', 'performant-private-analytics' ), __( 'Off: views by anyone logged in are not counted.', 'performant-private-analytics' ), '1' === get_option( 'perfanalytics_count_logged_in', '0' ) );
		self::checkbox_row( 'count_other', __( 'Also count 404 and search-result pages', 'performant-private-analytics' ), __( 'Off: pages not found and search results are not counted. Search terms are never stored.', 'performant-private-analytics' ), '1' === get_option( 'perfanalytics_count_other', '0' ) );
		self::checkbox_row( 'keep_data', __( 'Keep data on uninstall', 'performant-private-analytics' ), __( 'Leave the counts and settings in the database when the plugin is deleted.', 'performant-private-analytics' ), '1' === get_option( 'perfanalytics_keep_data', '0' ) );
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'performant-private-analytics' ) );
		echo '</form>';
	}

	/**
	 * One checkbox row of the settings table.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 * @param bool   $checked Whether it is on.
	 */
	private static function checkbox_row( string $name, string $label, string $help, bool $checked ): void {
		$id = 'perfanalytics-' . $name;
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}
}
