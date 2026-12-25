<?php
/**
 * Copy diagnostics (CORE C8): a plain-text block for support, on the Tools tab and in Site Health.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Report\Query;
use Performant\PrivateAnalytics\Store\Tables;

/**
 * Nothing personal and nothing is sent (SPEC §7). English on purpose, so support can read it.
 * This plugin keeps no log of its own; its last error is in the state lines.
 */
final class Diagnostics {

	public const SECTION = 'performant-private-analytics';

	/**
	 * Hook the Site Health section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param mixed $info Site Health sections.
	 * @return array<string,mixed>
	 */
	public static function add_section( $info ): array {
		$info   = is_array( $info ) ? $info : array();
		$fields = array();
		foreach ( self::lines() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label'   => $label,
				'value'   => $value,
				'private' => false,
			);
		}
		$info[ self::SECTION ] = array(
			'label'  => 'Performant Private Analytics',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The block: one "Label: value" per line.
	 */
	public static function text(): string {
		$out = array();
		foreach ( self::lines() as $label => $value ) {
			$out[] = $label . ': ' . $value;
		}
		return implode( "\n", $out );
	}

	/**
	 * Label => value, in the order support reads them.
	 *
	 * @return array<string,string>
	 */
	public static function lines(): array {
		global $wpdb;
		$state   = get_option( 'perfanalytics_state', array() );
		$state   = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array() );
		$status  = Status::current();
		$buffer  = new File();
		$missing = Tables::verify();
		$size    = ( new Query() )->size();
		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- isset above.
		$home    = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return array(
			'WordPress'              => get_bloginfo( 'version' ),
			'Multisite'              => self::yes( is_multisite() ),
			'PHP'                    => PHP_VERSION,
			'Database'               => (string) $wpdb->db_server_info(),
			'Web server'             => '' === $server ? 'unknown' : $server,
			'DISABLE_WP_CRON'        => self::constant( 'DISABLE_WP_CRON' ),
			'ALTERNATE_WP_CRON'      => self::constant( 'ALTERNATE_WP_CRON' ),
			'Home'                   => $home,
			'Plugin version'         => PERFANALYTICS_VERSION,
			'Database version'       => (string) get_option( 'perfanalytics_db_version', 'not set' ),
			'Retention months'       => (string) (int) get_option( 'perfanalytics_retention_months', 24 ),
			'Count logged-in users'  => self::yes( '1' === get_option( 'perfanalytics_count_logged_in', '0' ) ),
			'Keep data on uninstall' => self::yes( '1' === get_option( 'perfanalytics_keep_data', '0' ) ),
			'Active plugins'         => self::plugins(),
			'Theme'                  => self::theme(),
			'Next flush'             => self::next( 'perfanalytics_flush' ),
			'Next cleanup'           => self::next( 'perfanalytics_cleanup' ),
			'Status'                 => $status['level'] . ' ' . $status['code'],
			'Last flush'             => (int) $state['last_flush'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $state['last_flush'] ) . ' UTC' : 'never',
			'Last error'             => '' === (string) $state['last_error'] ? 'none' : (string) $state['last_error'],
			'Dropped views'          => (string) (int) $state['dropped'],
			'Buffered lines'         => (string) $buffer->count(),
			'Buffer folder writable' => self::yes( $buffer->is_writable() ),
			'Missing tables'         => array() === $missing ? 'none' : implode( ', ', $missing ),
			'Trimmed before'         => '' === (string) $state['trimmed_before'] ? 'never' : (string) $state['trimmed_before'],
			'Table rows (estimate)'  => is_array( $size ) ? (string) $size['rows'] : 'unknown',
			'Table bytes'            => is_array( $size ) ? (string) $size['bytes'] : 'unknown',
		);
	}

	/**
	 * The "Copy diagnostics" section of the Tools tab.
	 */
	public static function render(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-private-analytics' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into a support request. It contains no personal data and nothing is sent.', 'performant-private-analytics' ) . '</p>';
		echo '<p><label for="perfanalytics-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-private-analytics' ) . '</label>';
		echo '<textarea id="perfanalytics-diagnostics" class="large-text code" rows="12" readonly>' . esc_textarea( self::text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button perfanalytics-copy" data-target="perfanalytics-diagnostics" data-done="' . esc_attr__( 'Copied.', 'performant-private-analytics' ) . '" hidden>' . esc_html__( 'Copy diagnostics', 'performant-private-analytics' ) . '</button></p>';
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $value The value.
	 */
	private static function yes( bool $value ): string {
		return $value ? 'yes' : 'no';
	}

	/**
	 * A constant's value, or "not set".
	 *
	 * @param string $name Constant name.
	 */
	private static function constant( string $name ): string {
		return defined( $name ) ? var_export( (bool) constant( $name ), true ) : 'not set'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
	}

	/**
	 * Next run of a cron event, in UTC.
	 *
	 * @param string $hook Event hook.
	 */
	private static function next( string $hook ): string {
		$time = wp_next_scheduled( $hook );
		return $time ? gmdate( 'Y-m-d H:i:s', $time ) . ' UTC' : 'not scheduled';
	}

	/**
	 * Active plugins as "Name version", names and versions only.
	 */
	private static function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$names = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$names[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		sort( $names );
		return array() === $names ? 'none' : implode( ', ', $names );
	}

	/**
	 * The theme as "Name version".
	 */
	private static function theme(): string {
		$theme = wp_get_theme();
		return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
	}
}
