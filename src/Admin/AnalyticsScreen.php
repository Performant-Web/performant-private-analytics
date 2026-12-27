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
		wp_enqueue_script( 'perfanalytics-admin', plugins_url( 'assets/admin.js', PERFANALYTICS_FILE ), array( 'wp-api-fetch', 'wp-a11y', 'wp-i18n' ), PERFANALYTICS_VERSION, true );
		wp_set_script_translations( 'perfanalytics-admin', 'performant-private-analytics' );
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap perfanalytics"><h1>' . esc_html__( 'Analytics', 'performant-private-analytics' ) . '</h1>';
		$tab = current_user_can( 'manage_options' ) ? self::get( 'tab' ) : '';
		$tab = in_array( $tab, array( 'tools', 'settings' ), true ) ? $tab : 'overview';
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab' . ( 'overview' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => 'overview' ) ) ) . '">' . esc_html__( 'Overview', 'performant-private-analytics' ) . '</a>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<a class="nav-tab' . ( 'tools' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => 'tools' ) ) ) . '">' . esc_html__( 'Tools', 'performant-private-analytics' ) . '</a>';
			echo '<a class="nav-tab' . ( 'settings' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'performant-private-analytics' ) . '</a>';
		}
		echo '</nav>';
		self::status_line();
		if ( 'tools' === $tab ) {
			Tools::render();
		} elseif ( 'settings' === $tab ) {
			Tools::render_settings();
		} else {
			self::overview();
		}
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
		self::size_line( $query );
		self::trim_note();
		self::chart( $days, $range );
		$args = array(
			'range' => '' === $preset ? '30d' : $preset,
			'from'  => $from,
			'to'    => $to,
		);
		if ( true === $query->shows_notfound() ) {
			self::searches_line( $query, $range );
		}
		echo '<div class="perfanalytics-lists">';
		self::top_list( $query, 'pages', $range, $args );
		self::top_list( $query, 'referrers', $range, $args );
		if ( true === $query->shows_notfound() ) {
			self::top_list( $query, 'notfound', $range, $args );
		}
		echo '</div>';
	}

	/**
	 * "Searches: n" for the range (SPEC §8 F11).
	 *
	 * @param Query                        $query The query.
	 * @param array{from:string,to:string} $range The range.
	 */
	private static function searches_line( Query $query, array $range ): void {
		$n = $query->searches( $range['from'], $range['to'] );
		if ( is_wp_error( $n ) ) {
			echo '<p class="perfanalytics-error">' . esc_html__( "The numbers can't be read right now.", 'performant-private-analytics' ) . '</p>';
			return;
		}
		/* translators: %s: number of search-result views. */
		echo '<p class="perfanalytics-searches">' . esc_html( sprintf( __( 'Searches: %s', 'performant-private-analytics' ), number_format_i18n( $n ) ) ) . '</p>';
	}

	/**
	 * "Stored: about n rows, x MB", from the engine's estimate.
	 *
	 * @param Query $query The query.
	 */
	private static function size_line( Query $query ): void {
		$size = $query->size();
		if ( is_wp_error( $size ) ) {
			return;
		}
		/* translators: 1: estimated number of rows, 2: size such as 1.2 MB. */
		echo '<p class="perfanalytics-size">' . esc_html( sprintf( __( 'Stored: about %1$s rows, %2$s', 'performant-private-analytics' ), number_format_i18n( $size['rows'] ), size_format( $size['bytes'], 1 ) ) ) . '</p>';
	}

	/**
	 * The note shown after the cleaner removed days to stay under the cap (SPEC §8 F8).
	 */
	private static function trim_note(): void {
		$state = get_option( 'perfanalytics_state', array() );
		$day   = is_array( $state ) ? (string) ( $state['trimmed_before'] ?? '' ) : '';
		$time  = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? strtotime( $day . ' 12:00:00 UTC' ) : false;
		if ( false === $time ) {
			return;
		}
		/* translators: %s: a date. */
		echo '<p class="perfanalytics-trimmed">' . esc_html( sprintf( __( 'Views before %s were removed to keep the tables under their size limit.', 'performant-private-analytics' ), date_i18n( get_option( 'date_format' ), $time ) ) ) . '</p>';
	}

	/**
	 * One top list with its Show more control. Without JavaScript the control is a link to ?{section}_page=n.
	 *
	 * @param Query                        $query   The query.
	 * @param string                       $section pages, referrers or notfound.
	 * @param array{from:string,to:string} $range   The range.
	 * @param array<string,string>         $args    Range args to keep in links.
	 */
	private static function top_list( Query $query, string $section, array $range, array $args ): void {
		$pages = min( 50, max( 1, (int) self::get( $section . '_page' ) ) );
		$data  = array();
		$rows  = array();
		$more  = false;
		for ( $n = 1; $n <= $pages; $n++ ) {
			if ( 'pages' === $section ) {
				$data = $query->pages( $range['from'], $range['to'], $n, self::TOP );
			} elseif ( 'notfound' === $section ) {
				$data = $query->notfound( $range['from'], $range['to'], $n, self::TOP );
			} else {
				$data = $query->referrers( $range['from'], $range['to'], $n, self::TOP );
			}
			if ( is_wp_error( $data ) ) {
				break;
			}
			$rows = array_merge( $rows, $data['rows'] );
			$more = $data['more'];
			if ( ! $more ) {
				break;
			}
		}
		$shown  = is_wp_error( $data ) ? $data : array( 'rows' => $rows );
		$titles = array(
			'pages'     => __( 'Top pages', 'performant-private-analytics' ),
			'referrers' => __( 'Top referrers', 'performant-private-analytics' ),
			'notfound'  => __( 'Not found', 'performant-private-analytics' ),
		);
		$title  = $titles[ $section ];
		$col    = 'referrers' === $section ? __( 'Referrer', 'performant-private-analytics' ) : __( 'Page', 'performant-private-analytics' );
		echo '<div class="perfanalytics-list" data-section="' . esc_attr( $section ) . '" data-range="' . esc_attr( $args['range'] ) . '" data-from="' . esc_attr( $range['from'] ) . '" data-to="' . esc_attr( $range['to'] ) . '" data-page="' . (int) ceil( count( $rows ) / self::TOP ) . '" data-per-page="' . (int) self::TOP . '" data-other="' . esc_attr( self::label( '(other)', $section ) ) . '" data-direct="' . esc_attr( self::label( '(direct)' ) ) . '">';
		self::list_table( $title, $col, $shown, 'referrers' === $section ? 'domain' : 'path', $section );
		if ( $more ) {
			$next                       = array_filter( $args, fn( string $v ): bool => '' !== $v );
			$next[ $section . '_page' ] = (string) ( $pages + 1 );
			echo '<p><a class="button perfanalytics-more" href="' . esc_url( self::url( $next ) ) . '">' . esc_html__( 'Show more', 'performant-private-analytics' ) . '</a></p>';
		}
		echo '<p class="perfanalytics-more-error" role="alert" hidden>' . esc_html__( 'Could not load more rows.', 'performant-private-analytics' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The shown name for the two special values.
	 *
	 * @param string $name    Stored name.
	 * @param string $section The list the name is in.
	 */
	private static function label( string $name, string $section = 'pages' ): string {
		if ( '(other)' === $name && 'notfound' === $section ) {
			return __( 'Other pages (over the 5,000-page limit)', 'performant-private-analytics' );
		}
		if ( '(other)' === $name ) {
			return __( 'Other pages (over the 50,000-page limit)', 'performant-private-analytics' );
		}
		return '(direct)' === $name ? __( 'Direct or unknown', 'performant-private-analytics' ) : $name;
	}

	/**
	 * Whether nothing has ever been counted, page views or not-found views.
	 *
	 * @param Query $query The query.
	 */
	private static function is_empty( Query $query ): bool {
		$all = $query->total( '1970-01-01', ( new DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' ) );
		return 0 === $all && true !== $query->has_notfound_data();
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
		echo '<form method="get" class="perfanalytics-range"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		self::range_fields( $preset, $from, $to );
		submit_button( __( 'Show', 'performant-private-analytics' ), 'secondary', '', false );
		echo '</form>';
	}

	/**
	 * The range select and the two dates, shared with the Tools export form.
	 *
	 * @param string $preset Selected preset.
	 * @param string $from   Custom start.
	 * @param string $to     Custom end.
	 */
	public static function range_fields( string $preset, string $from, string $to ): void {
		$options = array(
			'7d'     => __( 'Last 7 days', 'performant-private-analytics' ),
			'30d'    => __( 'Last 30 days', 'performant-private-analytics' ),
			'90d'    => __( 'Last 90 days', 'performant-private-analytics' ),
			'12m'    => __( 'Last 12 months', 'performant-private-analytics' ),
			'custom' => __( 'Custom', 'performant-private-analytics' ),
		);
		echo '<label for="perfanalytics-range">' . esc_html__( 'Range', 'performant-private-analytics' ) . '</label> <select id="perfanalytics-range" name="range">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $preset, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <label for="perfanalytics-from">' . esc_html__( 'From', 'performant-private-analytics' ) . '</label> <input type="date" id="perfanalytics-from" name="from" value="' . esc_attr( $from ) . '">';
		echo ' <label for="perfanalytics-to">' . esc_html__( 'To', 'performant-private-analytics' ) . '</label> <input type="date" id="perfanalytics-to" name="to" value="' . esc_attr( $to ) . '"> ';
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
	 * @param string                       $section The list.
	 */
	private static function list_table( string $title, string $column, $data, string $key, string $section = 'pages' ): void {
		echo '<table class="widefat striped"><caption>' . esc_html( $title ) . '</caption><thead><tr><th scope="col">' . esc_html( $column ) . '</th><th scope="col">' . esc_html__( 'Views', 'performant-private-analytics' ) . '</th></tr></thead><tbody>';
		if ( is_wp_error( $data ) ) {
			echo '<tr><td colspan="2">' . esc_html__( "The numbers can't be read right now.", 'performant-private-analytics' ) . '</td></tr>';
		} elseif ( array() === $data['rows'] && 'notfound' === $section ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No pages not found were counted in this range. To count them, turn on "Also count 404 and search-result pages" in Settings.', 'performant-private-analytics' ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Open Settings', 'performant-private-analytics' ) . '</a></td></tr>';
		} elseif ( array() === $data['rows'] ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No views in this range.', 'performant-private-analytics' ) . '</td></tr>';
		} else {
			foreach ( $data['rows'] as $row ) {
				$name = self::label( (string) $row[ $key ], $section );
				echo '<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( number_format_i18n( (int) $row['views'] ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';
	}
}
