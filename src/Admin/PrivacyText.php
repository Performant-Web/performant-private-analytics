<?php
/**
 * The suggested privacy-policy text (SPEC §7, §13; CORE C13).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

/**
 * Adds our paragraph to WordPress's Privacy Policy Guide. No exporter or eraser: no personal data is stored (SPEC §13).
 */
final class PrivacyText {

	/**
	 * Hook the text in.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * Register the text with the Privacy Policy Guide.
	 */
	public static function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Performant Private Analytics', wp_kses_post( wpautop( self::text() ) ) );
	}

	/**
	 * The text, as approved on issue #66. It must never say "GDPR compliant" (SPEC §6 rule 7).
	 */
	public static function text(): string {
		return __( 'This site counts page views with Performant Private Analytics. For each day it stores the address of each page viewed, without any query string, and the domain of the site that linked to it, with a count of views. It sets no cookies, does not store your IP address, browser details or any other information about you, and sends nothing to any other site.', 'performant-private-analytics' );
	}
}
