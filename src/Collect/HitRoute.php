<?php
/**
 * The public REST route that takes one beacon hit.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Collect;

use Performant\PrivateAnalytics\Buffer\File;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * SPEC §9 component 3. Public by design (SPEC §13): the permission callback lets a request through only
 * when the body passes the schema (§8 F10). It runs no database query and writes only to the buffer.
 */
final class HitRoute {

	public const NAMESPACE = 'performant-private-analytics/v1';
	public const ROUTE     = '/hit';
	public const MAX_BODY  = 1024;

	/**
	 * Hook the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add_route' ) );
	}

	/**
	 * Register POST /hit.
	 */
	public static function add_route(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'check' ),
			)
		);
	}

	/**
	 * Allow the request only when the body is small and both fields are valid.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function check( WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY || null === self::fields( $request ) ) {
			return new WP_Error( 'rest_invalid_param', 'Invalid hit.', array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Count the hit (unless it is a bot) and answer 204 either way, so the answer tells a client nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$response = new WP_REST_Response( null, 204 );
		$response->header( 'Cache-Control', 'no-store' );
		$fields = self::fields( $request );
		if ( null === $fields ) {
			return $response;
		}
		// The user agent is read in memory only and never stored (SPEC §6 rule 1).
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched, never stored.
		if ( BotFilter::is_bot( $agent ) ) {
			return $response;
		}
		if ( Kind::PAGE !== $fields['kind'] ) {
			// Not-found and search hits count only when on; no referrer is stored for them (SPEC §8 F11).
			if ( '1' === get_option( 'perfanalytics_count_other' ) ) {
				self::buffer()->append( time(), $fields['path'], '', $fields['kind'] );
			}
			return $response;
		}
		$domain = ReferrerNormaliser::domain( $fields['referrer'] );
		self::buffer()->append( time(), $fields['path'], $domain ?? '' );
		return $response;
	}

	/**
	 * The buffer, with its cap filterable (the default is SPEC §9's 200,000 lines).
	 */
	private static function buffer(): File {
		/**
		 * Filters the most unflushed lines the buffer holds before hits are dropped.
		 *
		 * @param int $cap Line cap.
		 */
		return new File( max( 1, (int) apply_filters( 'perfanalytics_buffer_cap', File::DEFAULT_CAP ) ) );
	}

	/**
	 * The validated path and raw referrer, or null when the hit must be refused.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{path:string,referrer:string,kind:string}|null
	 */
	private static function fields( WP_REST_Request $request ): ?array {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$kind = Kind::from( $body['k'] ?? null );
		$path = Validator::path( $body['p'] ?? null );
		$ref  = Validator::referrer( $body['r'] ?? null );
		if ( null === $kind || null === $ref || ( null === $path && ! self::may_omit_path( $kind, $body ) ) ) {
			return null;
		}
		return array(
			'path'     => Kind::SEARCH === $kind ? '' : (string) $path, // A search path is checked, then discarded.
			'referrer' => $ref,
			'kind'     => $kind,
		);
	}

	/**
	 * Only a search hit may leave `p` out; one that sends it must still send a valid one.
	 *
	 * @param string              $kind Kind.
	 * @param array<string,mixed> $body Decoded body.
	 */
	private static function may_omit_path( string $kind, array $body ): bool {
		return Kind::SEARCH === $kind && ! array_key_exists( 'p', $body );
	}
}
