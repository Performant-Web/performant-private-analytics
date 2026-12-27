<?php
/**
 * Network Admin → Dashboard → Analytics: views per site, read only.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Network;

use Performant\PrivateAnalytics\Admin\AnalyticsScreen;
use Performant\PrivateAnalytics\Report\Query;

/**
 * SPEC §9 component 21, §8 F12. Server-rendered over Network\Roll; stores nothing.
 */
final class Screen {

	public const SLUG = 'performant-private-analytics-network';

	/**
	 * Page hook suffix, or false before the menu is added.
	 *
	 * @var string|false
	 */
	private static $hook = false;

	/**
	 * Hook the menu and the stylesheet. Multisite only.
	 */
	public static function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The capability that may see the screen.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfanalytics_network_capability', 'manage_network_options' );
	}

	/**
	 * Add Network Admin → Dashboard → Analytics.
	 */
	public static function add_menu(): void {
		$title      = __( 'Analytics', 'performant-private-analytics' );
		self::$hook = add_submenu_page( 'index.php', $title, $title, self::capability(), self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Load the stylesheet on this screen only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( false === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'perfanalytics-admin', plugins_url( 'assets/admin.css', PERFANALYTICS_FILE ), array(), PERFANALYTICS_VERSION );
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-private-analytics' ), 403 );
		}
		echo '<div class="wrap perfanalytics"><h1>' . esc_html__( 'Analytics', 'performant-private-analytics' ) . '</h1>';
		$preset = self::get( 'range' );
		$from   = self::get( 'from' );
		$to     = self::get( 'to' );
		$range  = 'custom' === $preset ? Query::range( 'custom', $from, $to ) : Query::range( $preset );
		if ( is_wp_error( $range ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $range->get_error_message() ) . '</p></div>';
			$range  = Query::range( '30d' );
			$preset = '30d';
		}
		if ( ! is_wp_error( $range ) ) {
			$preset = '' === $preset ? '30d' : $preset;
			echo '<form method="get" class="perfanalytics-range"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
			AnalyticsScreen::range_fields( $preset, $from, $to );
			submit_button( __( 'Show', 'performant-private-analytics' ), 'secondary', '', false );
			echo '</form>';
			$page = max( 1, (int) self::get( 'paged' ) );
			$args = array(
				'range' => $preset,
				'from'  => $from,
				'to'    => $to,
			);
			self::table( Roll::totals( $range['from'], $range['to'], $page ), $args );
		}
		echo '</div>';
	}

	/**
	 * The per-site table, total row and paging.
	 *
	 * @param array<string,mixed>  $data Roll::totals() result.
	 * @param array<string,string> $args Range arguments to keep in paging links.
	 */
	private static function table( array $data, array $args ): void {
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Site', 'performant-private-analytics' ) . '</th><th>' . esc_html__( 'Views', 'performant-private-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $data['sites'] as $site ) {
			echo '<tr><td><a href="' . esc_url( $site['admin_url'] ) . '">' . esc_html( $site['name'] ) . '</a><br><span class="description">' . esc_html( $site['url'] ) . '</span></td><td>';
			if ( 'ok' === $site['status'] ) {
				echo esc_html( number_format_i18n( (int) $site['views'] ) );
			} elseif ( 'inactive' === $site['status'] ) {
				echo esc_html__( 'Not counting: the plugin is not active on this site', 'performant-private-analytics' );
			} else {
				echo esc_html__( "Not counting: its analytics tables are missing. Open the site's Analytics screen and press Repair tables.", 'performant-private-analytics' );
			}
			echo '</td></tr>';
		}
		echo '</tbody><tfoot><tr><th>' . esc_html__( 'Total', 'performant-private-analytics' ) . '</th><th>' . esc_html( number_format_i18n( (int) $data['total'] ) ) . '</th></tr></tfoot></table>';
		if ( $data['left_out'] > 0 ) {
			/* translators: %s: number of sites. */
			echo '<p>' . esc_html( sprintf( _n( '%s site is not counted in the total.', '%s sites are not counted in the total.', (int) $data['left_out'], 'performant-private-analytics' ), number_format_i18n( (int) $data['left_out'] ) ) ) . '</p>';
		}
		if ( $data['pages'] > 1 ) {
			$args['page']  = self::SLUG;
			$args['paged'] = '%#%';
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( $args, network_admin_url( 'index.php' ) ),
						'format'  => '',
						'current' => (int) $data['page'],
						'total'   => (int) $data['pages'],
					)
				)
			) . '</div></div>';
		}
	}

	/**
	 * A GET value, or ''.
	 *
	 * @param string $key Name.
	 */
	private static function get( string $key ): string {
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view settings.
	}
}
