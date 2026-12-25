<?php
/**
 * Decides whether a user agent belongs to a bot or a scripted client.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Collect;

/**
 * Pure rule for SPEC §8 F7. The user agent is only read here and never stored or logged (SPEC §6 rule 1).
 *
 * The shipped list is written for this plugin, not copied from another project, so it carries no
 * licence to track. It ships with the plugin and changes only with a release; it is never downloaded.
 */
final class BotFilter {

	/**
	 * Substrings matched case-insensitively. Kept short: each entry must be absent from every
	 * current desktop and mobile browser user agent (see BotFilterTest).
	 */
	private const SHIPPED = array(
		// Generic crawler and bot tokens.
		'bot',
		'crawl',
		'spider',
		'slurp',
		'fetch',
		'scan',
		'monitor',
		'preview',
		// Headless browsers and test tools.
		'HeadlessChrome',
		'PhantomJS',
		'Lighthouse',
		// Command-line and scripting HTTP clients.
		'curl',
		'wget',
		'python-requests',
		'python-urllib',
		'Go-http-client',
		'Java/',
		'okhttp',
		'axios',
		'node-fetch',
		'libwww-perl',
		// WordPress's own requests (health checks, loopback calls).
		'WordPress/',
	);

	/**
	 * True when the user agent should not be counted. An empty user agent is a bot: every browser sends one.
	 *
	 * @param string $user_agent The User-Agent header, read in memory only.
	 */
	public static function is_bot( string $user_agent ): bool {
		if ( '' === trim( $user_agent ) ) {
			return true;
		}
		$pattern = self::regex( self::patterns() );
		return 1 === preg_match( $pattern, $user_agent );
	}

	/**
	 * The shipped list plus anything added through `perfanalytics_bot_patterns`. Entries that are not
	 * non-empty strings are dropped, so a broken filter cannot make every hit a bot.
	 *
	 * @return string[]
	 */
	private static function patterns(): array {
		$filtered = apply_filters( 'perfanalytics_bot_patterns', self::SHIPPED );
		if ( ! is_array( $filtered ) ) {
			$filtered = self::SHIPPED;
		}
		$valid = array_values(
			array_filter(
				$filtered,
				static fn( $pattern ): bool => is_string( $pattern ) && '' !== trim( $pattern )
			)
		);
		// An empty alternation would match every user agent: keep the shipped list instead.
		return array() === $valid ? self::SHIPPED : $valid;
	}

	/**
	 * One case-insensitive regex for all patterns, every part quoted, so a pattern is always a literal.
	 *
	 * @param string[] $patterns Literal substrings.
	 */
	private static function regex( array $patterns ): string {
		$quoted = array_map( static fn( string $pattern ): string => preg_quote( $pattern, '/' ), $patterns );
		return '/' . implode( '|', $quoted ) . '/i';
	}
}
