<?php
/**
 * Validates the fields of a beacon hit.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Collect;

/**
 * Pure rules for the path and referrer fields (SPEC §8 F1, F10).
 */
final class Validator {

	public const MAX_LENGTH = 255;

	/**
	 * The path to store, or null when the hit must be refused.
	 *
	 * @param mixed $value Raw `path` field.
	 */
	public static function path( $value ): ?string {
		if ( ! is_string( $value ) || ! str_starts_with( $value, '/' ) ) {
			return null;
		}
		// The buffer is one line per hit: a control character is never a real page.
		if ( preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return null;
		}
		$value = (string) strtok( $value, '?#' );
		$value = (string) preg_replace_callback(
			'/[^\x00-\x7F]| /',
			static fn( array $m ): string => rawurlencode( $m[0] ),
			$value
		);
		// Upper-case existing escapes; nothing is decoded, so %2F stays %2F.
		$value = (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}/',
			static fn( array $m ): string => strtoupper( $m[0] ),
			$value
		);
		return strlen( $value ) > self::MAX_LENGTH ? null : $value;
	}

	/**
	 * The raw referrer to normalise: '' when absent, null when the hit must be refused.
	 *
	 * @param mixed $value Raw `referrer` field.
	 */
	public static function referrer( $value ): ?string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_LENGTH ) {
			return null;
		}
		return $value;
	}
}
