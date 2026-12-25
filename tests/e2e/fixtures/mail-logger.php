<?php
/**
 * Test-only wp_mail() logger (QUALITY §3 `no-email.spec`). tests/ never ships (.distignore).
 *
 * tests/e2e/org/no-email.spec.ts copies this file into the tests site's wp-content/mu-plugins and
 * removes it, and its log, afterwards. It stops the mail (pre_wp_mail) and notes the call, with the
 * PHP files on the stack, one JSON object per line in wp-content/perfanalytics-mail.jsonl.
 *
 * @package Performant\PrivateAnalytics
 */

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		$files = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this logger's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$files[] = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
		}
		$line = array(
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'callers' => array_values( array_unique( array_filter( $files ) ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfanalytics-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	2
);
