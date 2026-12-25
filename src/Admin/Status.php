<?php
/**
 * The counting status line: its state, cause, fix and guide (SPEC §8 F4).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Admin;

use Performant\PrivateAnalytics\Buffer\File;
use Performant\PrivateAnalytics\Lifecycle;
use Performant\PrivateAnalytics\Store\Tables;

/**
 * SPEC §9 component 15. Never counting silently wrong (§6 rule 8): every failure the plugin can
 * see has a code, a plain message and a fix. The screen that prints the line is a later issue.
 */
final class Status {

	public const REPAIR_ACTION = 'perfanalytics_repair_tables';

	/**
	 * Seconds without a flush, with views waiting, before the line turns amber.
	 */
	private const STALE_AFTER = 900;

	private const GUIDE_BASE = 'https://performantweb.com/guides/';

	private const GUIDES = array(
		'cron'              => 'wp-cron-not-running',
		'buffer_full'       => 'wp-cron-not-running',
		'tables_missing'    => 'private-analytics-tables-missing',
		'buffer_unreadable' => 'private-analytics-uploads-not-writable',
		'flush_failed'      => 'private-analytics-flush-failed',
	);

	/**
	 * Hook the Repair tables action.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::REPAIR_ACTION, array( self::class, 'handle_repair' ) );
	}

	/**
	 * The current status. The first matching state wins.
	 *
	 * @param File|null $buffer The buffer to read; the default one when null.
	 * @return array{level:string,code:string,message:string,fix:string,guide:?string}
	 */
	public static function current( ?File $buffer = null ): array {
		$buffer = $buffer ?? new File();
		$state  = get_option( 'perfanalytics_state', Lifecycle::STATE_DEFAULTS );
		$state  = array_merge( Lifecycle::STATE_DEFAULTS, is_array( $state ) ? $state : array() );
		$error  = (string) $state['last_error'];
		$cron   = __( 'Make sure WP-Cron runs, or set up a server cron that calls wp-cron.php.', 'performant-private-analytics' );

		if ( array() !== Tables::verify() || 'tables_missing' === $error ) {
			return self::result( 'red', 'tables_missing', __( 'Counting is paused: the analytics tables are missing or could not be created.', 'performant-private-analytics' ), __( 'Press Repair tables. If it fails again, your database user may lack the CREATE privilege; ask your host.', 'performant-private-analytics' ) );
		}
		if ( ! $buffer->is_writable() || 'buffer_unreadable' === $error ) {
			$folder = str_replace( trailingslashit( WP_CONTENT_DIR ), '', $buffer->dir() );
			/* translators: %s: folder path relative to wp-content. */
			$fix = sprintf( __( 'Make the folder %s writable by the web server, or ask your host.', 'performant-private-analytics' ), untrailingslashit( $folder ) );
			return self::result( 'red', 'buffer_unreadable', __( "Counting is paused: the uploads folder can't be written to.", 'performant-private-analytics' ), $fix );
		}
		$count = $buffer->count();
		if ( $buffer->is_full() ) {
			/* translators: %d: number of views dropped. */
			$dropped = sprintf( _n( '%d view was dropped.', '%d views were dropped.', (int) $state['dropped'], 'performant-private-analytics' ), (int) $state['dropped'] );
			return self::result( 'red', 'buffer_full', __( 'Counting is paused: the buffer is full because updates have not run', 'performant-private-analytics' ) . '. ' . $dropped, $cron );
		}
		if ( 'flush_failed' === $error ) {
			return self::result( 'red', 'flush_failed', __( 'Counting is paused: saving the counts to the database failed. Views are kept and will be saved on the next update.', 'performant-private-analytics' ), __( 'If this stays, ask your host whether the database is healthy.', 'performant-private-analytics' ) );
		}
		$last = (int) $state['last_flush'];
		$age  = time() - $last;
		if ( $count > 0 && ( 0 === $last || $age > self::STALE_AFTER ) ) {
			$message = 0 === $last
				? __( 'Counts have not been updated yet: WP-Cron is not running.', 'performant-private-analytics' )
				/* translators: %d: minutes. */
				: sprintf( __( 'Counts have not been updated for %d minutes: WP-Cron is not running.', 'performant-private-analytics' ), intdiv( $age, 60 ) );
			return self::result( 'amber', 'cron', $message, $cron );
		}
		if ( 0 === $last ) {
			return self::result( 'green', 'ok', __( 'Counting. No views yet.', 'performant-private-analytics' ), '' );
		}
		$ago = $age < 60
			? __( 'less than a minute ago', 'performant-private-analytics' )
			/* translators: %d: minutes. */
			: sprintf( _n( '%d minute ago', '%d minutes ago', intdiv( $age, 60 ), 'performant-private-analytics' ), intdiv( $age, 60 ) );
		/* translators: %s: how long ago, e.g. "2 minutes ago". */
		return self::result( 'green', 'ok', sprintf( __( 'Counting. Last updated %s.', 'performant-private-analytics' ), $ago ), '' );
	}

	/**
	 * Recreate the tables. Clears a tables_missing error on success.
	 *
	 * @return bool Whether all tables now exist.
	 */
	public static function repair(): bool {
		return Tables::install();
	}

	/**
	 * The admin-post handler: administrators with a valid nonce only.
	 */
	public static function handle_repair(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::REPAIR_ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-private-analytics' ), '', array( 'response' => 403 ) );
		}
		$ok   = self::repair();
		$back = wp_get_referer();
		$url  = $back ? $back : admin_url( 'admin.php?page=performant-private-analytics' );
		wp_safe_redirect( add_query_arg( 'perfanalytics_repaired', $ok ? '1' : '0', $url ) );
		exit;
	}

	/**
	 * Build one result.
	 *
	 * @param string $level   green, amber or red.
	 * @param string $code    Machine code.
	 * @param string $message What is happening.
	 * @param string $fix     What to do.
	 * @return array{level:string,code:string,message:string,fix:string,guide:?string}
	 */
	private static function result( string $level, string $code, string $message, string $fix ): array {
		return array(
			'level'   => $level,
			'code'    => $code,
			'message' => $message,
			'fix'     => $fix,
			'guide'   => isset( self::GUIDES[ $code ] ) ? self::GUIDE_BASE . self::GUIDES[ $code ] : null,
		);
	}
}
