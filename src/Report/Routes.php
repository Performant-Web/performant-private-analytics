<?php
/**
 * The read-only REST route the report screen calls.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Report;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * SPEC §9 component 13. GET /report?section=&range=&from=&to=&page=&per_page=. Needs the view capability
 * and WordPress's REST cookie nonce (without it a cookie request is anonymous, so 401).
 */
final class Routes {

	public const NAMESPACE = 'performant-private-analytics/v1';
	public const ROUTE     = '/report';

	/**
	 * Hook the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add_routes' ) );
	}

	/**
	 * Register GET /report.
	 */
	public static function add_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'check' ),
				'args'                => array(
					'section'  => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'totals', 'days', 'pages', 'referrers', 'notfound' ),
					),
					'range'    => array(
						'type'    => 'string',
						'enum'    => array( '7d', '30d', '90d', '12m', 'custom' ),
						'default' => '30d',
					),
					'from'     => array(
						'type'   => 'string',
						'format' => 'date',
					),
					'to'       => array(
						'type'   => 'string',
						'format' => 'date',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Query::MAX_PER_PAGE,
						'default' => 20,
					),
				),
			)
		);
	}

	/**
	 * Allow only a user with the view capability.
	 *
	 * @return true|WP_Error
	 */
	public static function check() {
		/**
		 * Filters the capability needed to read the report.
		 *
		 * @param string $capability Default manage_options.
		 */
		$capability = (string) apply_filters( 'perfanalytics_view_capability', 'manage_options' );
		if ( current_user_can( $capability ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to read the report.', 'performant-private-analytics' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Answer one section.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$custom = 'custom' === $request['range'];
		$range  = Query::range( (string) $request['range'], $custom ? $request['from'] : null, $custom ? $request['to'] : null );
		if ( is_wp_error( $range ) ) {
			$range->add_data( array( 'status' => 400 ) );
			return $range;
		}
		$query = new Query();
		$data  = self::section( $query, (string) $request['section'], $range, (int) $request['page'], (int) $request['per_page'] );
		if ( is_wp_error( $data ) ) {
			$data->add_data( array( 'status' => 500 ) );
			return $data;
		}
		$response = new WP_REST_Response( $range + $data );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The section's payload, without the range.
	 *
	 * @param Query                        $query    The query.
	 * @param string                       $section  totals, days, pages, referrers or notfound.
	 * @param array{from:string,to:string} $range    The checked range.
	 * @param int                          $page     Page number.
	 * @param int                          $per_page Rows per page.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function section( Query $query, string $section, array $range, int $page, int $per_page ) {
		switch ( $section ) {
			case 'totals':
				$views = $query->total( $range['from'], $range['to'] );
				return is_wp_error( $views ) ? $views : array( 'views' => $views );
			case 'days':
				$days = $query->days( $range['from'], $range['to'] );
				if ( is_wp_error( $days ) ) {
					return $days;
				}
				$list = array();
				foreach ( $days as $day => $views ) {
					$list[] = array(
						'day'   => (string) $day,
						'views' => $views,
					);
				}
				return array( 'days' => $list );
			case 'pages':
				return $query->pages( $range['from'], $range['to'], $page, $per_page );
			case 'notfound':
				$list     = $query->notfound( $range['from'], $range['to'], $page, $per_page );
				$searches = is_wp_error( $list ) ? $list : $query->searches( $range['from'], $range['to'] );
				return is_wp_error( $list ) ? $list : ( is_wp_error( $searches ) ? $searches : $list + array( 'searches' => $searches ) );
			default:
				return $query->referrers( $range['from'], $range['to'], $page, $per_page );
		}
	}
}
