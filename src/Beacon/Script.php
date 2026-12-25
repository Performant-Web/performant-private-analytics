<?php
/**
 * The beacon script source with the site's own hit URL filled in.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Beacon;

/**
 * Reads assets/beacon.js once per request; it is printed inline, never requested as a file.
 */
final class Script {

	/**
	 * Cached source.
	 *
	 * @var string|null
	 */
	private static ?string $source = null;

	/**
	 * The script body, with the REST URL of the hit route in place.
	 */
	public static function code(): string {
		if ( null === self::$source ) {
			$file         = dirname( __DIR__, 2 ) . '/assets/beacon.js';
			$code         = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			self::$source = trim( preg_replace( '#^//[^\n]*\n#', '', $code ) ?? '' );
		}
		$url = wp_json_encode( rest_url( 'performant-private-analytics/v1/hit' ), JSON_UNESCAPED_SLASHES );
		return str_replace( '__URL__', (string) $url, self::$source );
	}

	/**
	 * Attributes that ask script optimisers to leave the inline tag alone.
	 *
	 * Sources: WP Rocket (data-no-defer, data-no-minify), LiteSpeed Cache (data-no-optimize),
	 * Autoptimize (data-noptimize), Cloudflare Rocket Loader (data-cfasync="false").
	 *
	 * @return array<string,string>
	 */
	public static function attributes(): array {
		return array(
			'id'               => 'perfanalytics-beacon',
			'data-cfasync'     => 'false',
			'data-no-defer'    => '1',
			'data-no-minify'   => '1',
			'data-no-optimize' => '1',
			'data-noptimize'   => '1',
		);
	}
}
