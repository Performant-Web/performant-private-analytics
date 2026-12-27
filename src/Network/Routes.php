<?php
/**
 * The read-only REST route for the network roll-up.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Network;

use Performant\PrivateAnalytics\Report\Query;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * SPEC §9, F12. GET /network?range=&from=&to=&page=. Registered on multisite only.
 */
final class Routes {

	public const NAMESPACE = 'performant-private-analytics/v1';
	public const ROUTE     = '/network';

	/**
	 * Hook the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add_routes' ) );
	}

	/**
	 * Register GET /network.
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
					'range' => array(
						'type'    => 'string',
						'enum'    => array( '7d', '30d', '90d', '12m', 'custom' ),
						'default' => '30d',
					),
					'from'  => array(
						'type'   => 'string',
						'format' => 'date',
					),
					'to'    => array(
						'type'   => 'string',
						'format' => 'date',
					),
					'page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);
	}

	/**
	 * Allow only a user with the network capability.
	 *
	 * @return true|WP_Error
	 */
	public static function check() {
		/**
		 * Filters the capability needed to read the network roll-up.
		 *
		 * @param string $capability Default manage_network_options.
		 */
		$capability = (string) apply_filters( 'perfanalytics_network_capability', 'manage_network_options' );
		if ( current_user_can( $capability ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to read the network report.', 'performant-private-analytics' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Answer the roll-up.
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
		$response = new WP_REST_Response( $range + Roll::totals( $range['from'], $range['to'], (int) $request['page'] ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
