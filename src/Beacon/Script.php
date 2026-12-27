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
	 * The script body, with the REST URL of the hit route and the page kind in place.
	 *
	 * @param string $kind 'page', 'nf' or 's'. A search sends no path (SPEC §8 F11).
	 */
	public static function code( string $kind = 'page' ): string {
		if ( null === self::$source ) {
			$file         = dirname( __DIR__, 2 ) . '/assets/beacon.js';
			$code         = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			self::$source = trim( preg_replace( '#^//[^\n]*\n#', '', $code ) ?? '' );
		}
		$url = wp_json_encode( rest_url( 'performant-private-analytics/v1/hit' ), JSON_UNESCAPED_SLASHES );
		$k   = in_array( $kind, array( 'nf', 's' ), true ) ? $kind : '';
		return str_replace( array( '__URL__', '__KIND__' ), array( (string) $url, (string) wp_json_encode( $k ) ), self::$source );
	}

	/**
	 * Attributes that ask script optimisers to leave the inline tag alone.
	 *
	 * Cloudflare Rocket Loader: data-cfasync="false", documented at
	 * https://developers.cloudflare.com/speed/optimization/content/rocket-loader/ignore-javascripts/ .
	 * WP Rocket: data-no-defer and data-no-minify are kept but NOT yet confirmed from WP Rocket's
	 * documentation (the docs could not be read when this was written; see SPEC §15 question 3).
	 * Removed: data-no-optimize (LiteSpeed Cache) and data-noptimize (Autoptimize). The FAQ pages
	 * read for them name neither attribute (Autoptimize documents the noptimize comment tags).
	 *
	 * @return array<string,string>
	 */
	public static function attributes(): array {
		return array(
			'id'             => 'perfanalytics-beacon',
			'data-cfasync'   => 'false',
			'data-no-defer'  => '1',
			'data-no-minify' => '1',
		);
	}
}
