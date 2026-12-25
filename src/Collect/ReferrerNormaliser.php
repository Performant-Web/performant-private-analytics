<?php
/**
 * Reduces a referrer to its domain.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Collect;

/**
 * Only the domain is ever returned: never a path, query or user info (SPEC §6 rule 1, §8 F2).
 */
final class ReferrerNormaliser {

	public const DIRECT    = '(direct)';
	public const OTHER     = '(other)';
	private const MAX_HOST = 191;

	/**
	 * The domain to count, or null for the site's own host (an internal click).
	 *
	 * @param string $referrer A full URL or a bare host.
	 */
	public static function domain( string $referrer ): ?string {
		$referrer = trim( $referrer );
		if ( '' === $referrer ) {
			return self::DIRECT;
		}
		$parts = wp_parse_url( str_contains( $referrer, '//' ) ? $referrer : '//' . $referrer );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? self::clean( $parts['host'] ) : '';
		if ( '' === $host ) {
			return self::OTHER;
		}
		if ( self::own_host() === $host ) {
			return null;
		}
		if ( strlen( $host ) > self::MAX_HOST || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return self::OTHER;
		}
		return $host;
	}

	/**
	 * The site's own host, cleaned the same way as a referrer host.
	 */
	private static function own_host(): string {
		return self::clean( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Lower-case, ASCII (punycode) form, no trailing dot, one leading www. removed.
	 *
	 * @param string $host Host as parsed.
	 */
	private static function clean( string $host ): string {
		$host = mb_strtolower( rtrim( $host, '.' ) );
		if ( preg_match( '/[^\x00-\x7F]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = false === $ascii ? $host : $ascii;
		}
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
