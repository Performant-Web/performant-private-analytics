<?php
/**
 * Admin\PrivacyText: the suggested privacy-policy text (SPEC §7, §13).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Admin\PrivacyText;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

/**
 * Runs admin_init and reads what WordPress's Privacy Policy Guide would show.
 */
class PrivacyTextTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' ); // wp_add_privacy_policy_content() only runs on admin pages.
		// Core's own admin_init callbacks (update checks and so on) reach WordPress.org; run only ours.
		// WP_UnitTestCase puts the hooks back after each test.
		remove_all_actions( 'admin_init' );
		PrivacyText::register();
	}

	public function tear_down() {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Our entry, after admin_init.
	 *
	 * @return array<string,mixed>|null
	 */
	private function entry(): ?array {
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		foreach ( WP_Privacy_Policy_Content::get_suggested_policy_text() as $item ) {
			if ( 'Performant Private Analytics' === $item['plugin_name'] ) {
				return $item;
			}
		}
		return null;
	}

	public function test_admin_init_adds_the_approved_text(): void {
		$entry = $this->entry();
		$this->assertNotNull( $entry );
		$this->assertStringContainsString( 'This site counts page views with Performant Private Analytics. For each day it stores the address of each page viewed, without any query string, and the domain of the site that linked to it, with a count of views. It sets no cookies, does not store your IP address, browser details or any other information about you, and sends nothing to any other site.', $entry['policy_text'] );
	}

	public function test_text_never_mentions_gdpr(): void {
		$this->assertStringNotContainsStringIgnoringCase( 'GDPR', PrivacyText::text() );
		$entry = $this->entry();
		$this->assertNotNull( $entry );
		$this->assertStringNotContainsStringIgnoringCase( 'GDPR', $entry['policy_text'] );
	}
}
