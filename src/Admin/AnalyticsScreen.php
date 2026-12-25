<?php
/**
 * Dashboard → Analytics, Overview tab (SPEC §8 F3, §9 component 14).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

use DateTimeImmutable;
use Performant\PrivateAnalytics\Report\Query;
use WP_Error;

/**
 * Server-rendered on a GET request: no JavaScript, no REST round trip, no chart library.
 */
final class AnalyticsScreen {

	public const SLUG = 'performant-private-analytics';

	private const TOP = 20;

	/**
	 * The hook suffix add_dashboard_page returned, or false.
	 *
	 * @var string|false
	 */
	private static $hook = false;

	/**
	 * Hook the menu and the assets.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The capability that may see the screen.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfanalytics_view_capability', 'manage_options' );
	}

	/**
	 * Add Dashboard → Analytics.
	 */
	public static function add_menu(): void {
		self::$hook = add_dashboard_page( __( 'Analytics', 'performant-private-analytics' ), __( 'Analytics', 'performant-private-analytics' ), self::capability(), self::SLUG, array( self::class, 'render' ) );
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
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap perfanalytics"><h1>' . esc_html__( 'Analytics', 'performant-private-analytics' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab nav-tab-active" href="' . esc_url( self::url( array( 'tab' => 'overview' ) ) ) . '">' . esc_html__( 'Overview', 'performant-private-analytics' ) . '</a></nav>';
		self::status_line();
		self::overview();
		echo '</div>';
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string,string> $args Query args.
	 */
	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'index.php?page=' . self::SLUG ) );
	}

	/**
	 * A GET value, or ''.
	 *
	 * @param string $key Name.
	 */
	private static function get( string $key ): string {
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view settings.
	}

	/**
	 * The status line, and the result of a repair.
	 */
	private static function status_line(): void {
		$status  = Status::current();
		$classes = array(
			'green' => 'notice-success',
			'amber' => 'notice-warning',
			'red'   => 'notice-error',
		);
		if ( '' !== self::get( 'perfanalytics_repaired' ) ) {
			$done = '1' === self::get( 'perfanalytics_repaired' );
			echo '<div class="notice inline ' . ( $done ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $done ? __( 'Tables repaired.', 'performant-private-analytics' ) : __( 'Repair failed: the tables could not be created. Ask your host whether the database user may create tables.', 'performant-private-analytics' ) ) . '</p></div>';
		}
		echo '<div class="notice inline ' . esc_attr( $classes[ $status['level'] ] ?? 'notice-warning' ) . '"><p><strong>' . esc_html( $status['message'] ) . '</strong>';
		if ( '' !== $status['fix'] ) {
			echo ' ' . esc_html( $status['fix'] );
		}
		if ( $status['guide'] ) {
			echo ' <a href="' . esc_url( $status['guide'] ) . '">' . esc_html__( 'Learn more', 'performant-private-analytics' ) . '</a>';
		}
		echo '</p>';
		if ( 'tables_missing' === $status['code'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( Status::REPAIR_ACTION ) . '">';
			wp_nonce_field( Status::REPAIR_ACTION );
			submit_button( __( 'Repair tables', 'performant-private-analytics' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Range picker, total, chart and lists.
	 */
	private static function overview(): void {
		$preset = self::get( 'range' );
		$from   = self::get( 'from' );
		$to     = self::get( 'to' );
		$range  = 'custom' === $preset ? Query::range( 'custom', $from, $to ) : Query::range( $preset );
		if ( is_wp_error( $range ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $range->get_error_message() ) . '</p></div>';
			$range  = Query::range( '30d' );
			$preset = '30d';
		}
		if ( is_wp_error( $range ) ) {
			return;
		}
		self::picker( '' === $preset ? '30d' : $preset, $from, $to );
		$query = new Query();
		$total = $query->total( $range['from'], $range['to'] );
		$days  = $query->days( $range['from'], $range['to'] );
		if ( is_wp_error( $total ) || is_wp_error( $days ) ) {
			echo '<p class="perfanalytics-error">' . esc_html__( "The numbers can't be read right now.", 'performant-private-analytics' ) . '</p>';
			return;
		}
		if ( 0 === $total && self::is_empty( $query ) ) {
			self::empty_state();
			return;
		}
		/* translators: %s: number of views. */
		echo '<p class="perfanalytics-total"><strong>' . esc_html( sprintf( _n( '%s view', '%s views', $total, 'performant-private-analytics' ), number_format_i18n( $total ) ) ) . '</strong></p>';
		self::chart( $days, $range );
		echo '<div class="perfanalytics-lists">';
		self::list_table( __( 'Top pages', 'performant-private-analytics' ), __( 'Page', 'performant-private-analytics' ), $query->pages( $range['from'], $range['to'], 1, self::TOP ), 'path' );
		self::list_table( __( 'Top referrers', 'performant-private-analytics' ), __( 'Referrer', 'performant-private-analytics' ), $query->referrers( $range['from'], $range['to'], 1, self::TOP ), 'domain' );
		echo '</div>';
	}

	/**
	 * Whether nothing has ever been counted.
	 *
	 * @param Query $query The query.
	 */
	private static function is_empty( Query $query ): bool {
		$all = $query->total( '1970-01-01', ( new DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' ) );
		return 0 === $all;
	}

	/**
	 * The empty state.
	 */
	private static function empty_state(): void {
		echo '<p>' . esc_html__( 'Counting has started. Logged-in users are not counted. The first numbers appear within a few minutes of the first view.', 'performant-private-analytics' ) . '</p>';
		echo '<p>' . esc_html__( 'If nothing appears after a logged-out visit, a security plugin may be blocking the REST API, or the theme may not call wp_footer.', 'performant-private-analytics' ) . ' <a href="https://performantweb.com/guides/private-analytics-no-views">' . esc_html__( 'Learn more', 'performant-private-analytics' ) . '</a></p>';
	}

	/**
	 * The range form.
	 *
	 * @param string $preset Selected preset.
	 * @param string $from   Custom start.
	 * @param string $to     Custom end.
	 */
	private static function picker( string $preset, string $from, string $to ): void {
		$options = array(
			'7d'     => __( 'Last 7 days', 'performant-private-analytics' ),
			'30d'    => __( 'Last 30 days', 'performant-private-analytics' ),
			'90d'    => __( 'Last 90 days', 'performant-private-analytics' ),
			'12m'    => __( 'Last 12 months', 'performant-private-analytics' ),
			'custom' => __( 'Custom', 'performant-private-analytics' ),
		);
		echo '<form method="get" class="perfanalytics-range"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="perfanalytics-range">' . esc_html__( 'Range', 'performant-private-analytics' ) . '</label> <select id="perfanalytics-range" name="range">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $preset, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <label for="perfanalytics-from">' . esc_html__( 'From', 'performant-private-analytics' ) . '</label> <input type="date" id="perfanalytics-from" name="from" value="' . esc_attr( $from ) . '">';
		echo ' <label for="perfanalytics-to">' . esc_html__( 'To', 'performant-private-analytics' ) . '</label> <input type="date" id="perfanalytics-to" name="to" value="' . esc_attr( $to ) . '"> ';
		submit_button( __( 'Show', 'performant-private-analytics' ), 'secondary', '', false );
		echo '</form>';
	}

	/**
	 * The bar chart and its table.
	 *
	 * @param array<string,int>            $days  Views per day.
	 * @param array{from:string,to:string} $range The range.
	 */
	private static function chart( array $days, array $range ): void {
		/* translators: 1: first day, 2: last day. */
		$label = sprintf( __( 'Views per day, %1$s to %2$s', 'performant-private-analytics' ), $range['from'], $range['to'] );
		$count = max( 1, count( $days ) );
		$max   = max( 1, array() === $days ? 1 : max( $days ) );
		$width = 600;
		$high  = 160;
		$slot  = $width / $count;
		echo '<div class="perfanalytics-chart">';
		echo '<svg viewBox="0 0 ' . (int) $width . ' ' . (int) $high . '" role="img" aria-label="' . esc_attr( $label ) . '" aria-describedby="perfanalytics-days" preserveAspectRatio="none" fill="currentColor">';
		$i = 0;
		foreach ( $days as $views ) {
			$bar = round( $views / $max * ( $high - 4 ), 2 );
			echo '<rect x="' . esc_attr( (string) round( $i * $slot, 2 ) ) . '" y="' . esc_attr( (string) ( $high - $bar ) ) . '" width="' . esc_attr( (string) round( max( 0.5, $slot - 1 ), 2 ) ) . '" height="' . esc_attr( (string) $bar ) . '"></rect>';
			++$i;
		}
		echo '</svg>';
		echo '<table id="perfanalytics-days" class="widefat striped" tabindex="0"><caption>' . esc_html( $label ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Day', 'performant-private-analytics' ) . '</th><th scope="col">' . esc_html__( 'Views', 'performant-private-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $days as $day => $views ) {
			echo '<tr><td>' . esc_html( (string) $day ) . '</td><td>' . esc_html( number_format_i18n( $views ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * One top list.
	 *
	 * @param string                       $title  Caption.
	 * @param string                       $column Name column heading.
	 * @param array<string,mixed>|WP_Error $data   Query result.
	 * @param string                       $key    Name field.
	 */
	private static function list_table( string $title, string $column, $data, string $key ): void {
		echo '<table class="widefat striped"><caption>' . esc_html( $title ) . '</caption><thead><tr><th scope="col">' . esc_html( $column ) . '</th><th scope="col">' . esc_html__( 'Views', 'performant-private-analytics' ) . '</th></tr></thead><tbody>';
		if ( is_wp_error( $data ) ) {
			echo '<tr><td colspan="2">' . esc_html__( "The numbers can't be read right now.", 'performant-private-analytics' ) . '</td></tr>';
		} elseif ( array() === $data['rows'] ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No views in this range.', 'performant-private-analytics' ) . '</td></tr>';
		} else {
			foreach ( $data['rows'] as $row ) {
				$name = (string) $row[ $key ];
				if ( '(other)' === $name ) {
					$name = __( 'Other pages (over the 50,000-page limit)', 'performant-private-analytics' );
				} elseif ( '(direct)' === $name ) {
					$name = __( 'Direct or unknown', 'performant-private-analytics' );
				}
				echo '<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( number_format_i18n( (int) $row['views'] ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';
	}
}
