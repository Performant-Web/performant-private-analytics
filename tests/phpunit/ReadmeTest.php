<?php
/**
 * Readme.txt: what is counted and stored, what is not, and the status messages word for word (SPEC §5, §7, §13).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use WP_UnitTestCase;

/**
 * Reads readme.txt from the plugin folder; the WordPress.org readme is the page people search.
 */
class ReadmeTest extends WP_UnitTestCase {

	private function readme(): string {
		$text = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own file.
		$this->assertIsString( $text );
		return $text;
	}

	public function test_contains_the_search_phrases(): void {
		$readme = $this->readme();
		foreach ( array( 'privacy friendly analytics', 'wordpress analytics no cookies', 'cookieless analytics', 'referrers', 'top pages' ) as $phrase ) {
			$this->assertStringContainsStringIgnoringCase( $phrase, $readme );
		}
	}

	/**
	 * Reads a plugin source file, so the readme quotes are checked against the code that prints them.
	 *
	 * @param string $relative Path from the plugin folder.
	 * @return string The file's text.
	 */
	private function source( string $relative ): string {
		$text = file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own file.
		$this->assertIsString( $text );
		return $text;
	}

	public function test_quotes_each_status_message_word_for_word(): void {
		$readme = $this->readme();
		// Each row: the message as the readme shows it, the file that prints it, and the string as that file writes it.
		$messages = array(
			array( 'If nothing appears after a logged-out visit, a security plugin may be blocking the REST API, or the theme may not call wp_footer.', 'src/Admin/AnalyticsScreen.php', 'If nothing appears after a logged-out visit, a security plugin may be blocking the REST API, or the theme may not call wp_footer.' ),
			array( 'Counts have not been updated for 20 minutes: WP-Cron is not running.', 'src/Admin/Status.php', 'Counts have not been updated for %d minutes: WP-Cron is not running.' ),
			array( 'Counting is paused: the buffer is full because updates have not run', 'src/Admin/Status.php', 'Counting is paused: the buffer is full because updates have not run' ),
			array( 'Counting is paused: the analytics tables are missing or could not be created.', 'src/Admin/Status.php', 'Counting is paused: the analytics tables are missing or could not be created.' ),
			array( "Counting is paused: the uploads folder can't be written to.", 'src/Admin/Status.php', "Counting is paused: the uploads folder can't be written to." ),
			array( 'Counting is paused: saving the counts to the database failed. Views are kept and will be saved on the next update.', 'src/Admin/Status.php', 'Counting is paused: saving the counts to the database failed. Views are kept and will be saved on the next update.' ),
		);
		foreach ( $messages as $row ) {
			[ $message, $file, $source_text ] = $row;
			$this->assertStringContainsString( $message, $readme );
			$this->assertStringContainsString( $source_text, $this->source( $file ), "Readme quotes a message that {$file} no longer prints." );
		}
	}

	public function test_says_what_uninstall_keeps(): void {
		$this->assertStringContainsString(
			'If "Keep data on uninstall" is ticked on the Tools tab, the tables and settings stay; the buffered views and scheduled jobs are still removed.',
			$this->readme()
		);
	}

	public function test_describes_deactivation_as_the_spec_does(): void {
		$readme = $this->readme();
		$this->assertStringContainsString( 'Deactivating stops counting and removes its two scheduled jobs; your counts, settings and any views not yet added up are kept.', $readme );
		$this->assertStringNotContainsString( 'Deactivating keeps everything', $readme );
	}

	public function test_makes_no_cookie_banner_claim(): void {
		$this->assertStringNotContainsStringIgnoringCase( 'cookie banner', $this->readme() );
	}

	public function test_has_the_faq_questions(): void {
		$readme = $this->readme();
		$this->assertStringContainsString( '== FAQ ==', $readme );
		foreach ( array(
			'Why do I see no numbers?',
			'Why have the counts stopped updating?',
			"What does 'the analytics tables are missing' mean?",
			"What if the uploads folder can't be written to?",
			'What if saving the counts fails?',
			'Does it set cookies or need a consent banner?',
			'Does it work with page caching?',
			'What happens when I deactivate or delete it?',
		) as $question ) {
			$this->assertStringContainsString( "= {$question} =", $readme );
		}
	}

	public function test_has_an_external_services_section(): void {
		$this->assertStringContainsString( '== External services ==', $this->readme() );
	}

	public function test_never_says_gdpr_compliant(): void {
		$this->assertStringNotContainsStringIgnoringCase( 'GDPR compliant', $this->readme() );
	}

	public function test_counts_are_called_views_not_visitors(): void {
		$readme = $this->readme();
		// "visitors" may appear only in the list of what is not counted.
		$without_not_counted = preg_replace( '/Unique visitors[^\n]*/i', '', $readme );
		$this->assertIsString( $without_not_counted );
		$this->assertStringNotContainsStringIgnoringCase( 'visitors', $without_not_counted );
	}
}
