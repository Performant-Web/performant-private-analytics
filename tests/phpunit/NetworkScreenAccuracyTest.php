<?php
/**
 * Network Admin → Analytics numbers against each site's own table (QUALITY §9).
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Tests;

use Performant\PrivateAnalytics\Network\Screen;
use Performant\PrivateAnalytics\Store\Tables;
use WP_UnitTestCase;

/**
 * The expected numbers are summed straight from each site's page-days table, never through Report\Query or Network\Roll.
 */
class NetworkScreenAccuracyTest extends WP_UnitTestCase {

	public function test_rows_and_total_match_each_sites_own_table() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$ids  = array(
			'Accuracy Alpha' => $this->site( 'Accuracy Alpha', array( array( 0, 5 ), array( 1, 11 ), array( 3, 2 ), array( 90, 400 ) ) ),
			'Accuracy Beta'  => $this->site( 'Accuracy Beta', array( array( 0, 1 ), array( 20, 30 ), array( 29, 7 ), array( 45, 999 ) ) ),
			'Accuracy Gamma' => $this->site( 'Accuracy Gamma', array( array( 2, 123 ), array( 10, 4 ) ) ),
		);
		$bare = $this->bare_site( 'Accuracy Bare' );

		wp_set_current_user( self::factory()->user->create() );
		grant_super_admin( get_current_user_id() );
		$html = $this->render();

		$total = 0;
		foreach ( $ids as $name => $id ) {
			$expected = $this->sum( $id );
			$total   += $expected;
			$this->assertSame( (string) $expected, $this->views_cell( $html, $name ), "Row for $name." );
		}
		$this->assertStringContainsString( '<th>' . number_format_i18n( $total ) . '</th>', $html, 'Network total.' );

		$this->assertStringContainsString( 'Not counting: its analytics tables are missing', $this->row_html( $html, 'Accuracy Bare' ) );
		$this->assertGreaterThan( 0, $bare );
	}

	/**
	 * Sum of views for the default 30-day range, straight from the site's table.
	 *
	 * @param int $id Site id.
	 */
	private function sum( int $id ): int {
		global $wpdb;
		switch_to_blog( $id );
		$table = Tables::names()['page_days'];
		$sum   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) FROM {$table} WHERE day BETWEEN %s AND %s", gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ), gmdate( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		restore_current_blog();
		return $sum;
	}

	private function row_html( string $html, string $name ): string {
		$this->assertSame( 1, preg_match( '#<tr><td><a [^>]*>' . preg_quote( $name, '#' ) . '</a>.*?</tr>#s', $html, $m ), "Row for $name is on the screen." );
		return $m[0];
	}

	private function views_cell( string $html, string $name ): string {
		$this->assertSame( 1, preg_match( '#</td><td>([^<]*)</td></tr>$#', $this->row_html( $html, $name ), $m ) );
		return str_replace( ',', '', $m[1] );
	}

	private function render(): string {
		ob_start();
		try {
			Screen::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	private function bare_site( string $name ): int {
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		update_option( 'blogname', $name );
		update_option( 'active_plugins', array( plugin_basename( PERFANALYTICS_FILE ) ) );
		global $wpdb;
		foreach ( Tables::names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		restore_current_blog();
		return $id;
	}

	/**
	 * A site with the tables and the given page-day rows.
	 *
	 * @param string                        $name Site title.
	 * @param array<int,array{0:int,1:int}> $days Pairs of [ days ago, views ].
	 */
	private function site( string $name, array $days ): int {
		global $wpdb;
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		update_option( 'blogname', $name );
		update_option( 'active_plugins', array( plugin_basename( PERFANALYTICS_FILE ) ) );
		Tables::install();
		$wpdb->insert( Tables::names()['paths'], array( 'path' => '/a' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$path = (int) $wpdb->insert_id;
		$rows = array();
		foreach ( $days as $d ) {
			$rows[] = array( gmdate( 'Y-m-d', time() - $d[0] * DAY_IN_SECONDS ), $path, $d[1] );
		}
		Tables::upsert_page_days( $rows );
		restore_current_blog();
		return $id;
	}
}
