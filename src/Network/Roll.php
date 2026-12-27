<?php
/**
 * The network roll-up: views per site for a range, read only.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Network;

use Performant\PrivateAnalytics\Report\Query;
use WP_Error;

/**
 * SPEC §9 component 20, §8 F12. One SUM over the indexed day range per site on the page; nothing is stored.
 */
final class Roll {

	/**
	 * Sites per page.
	 */
	public const PER_PAGE = 100;

	/**
	 * Totals for one page of sites.
	 *
	 * @param string $from First day, Y-m-d.
	 * @param string $to   Last day, Y-m-d.
	 * @param int    $page Page number from 1.
	 * @return array{sites:list<array<string,mixed>>,total:int,left_out:int,page:int,pages:int}
	 */
	public static function totals( string $from, string $to, int $page = 1 ): array {
		$page  = max( 1, $page );
		$sites = get_sites(
			array(
				'number'  => self::PER_PAGE,
				'offset'  => ( $page - 1 ) * self::PER_PAGE,
				'orderby' => 'id',
				'order'   => 'ASC',
				'deleted' => 0,
			)
		);
		$count = (int) get_sites(
			array(
				'count'   => true,
				'deleted' => 0,
			)
		);

		$rows     = array();
		$total    = 0;
		$left_out = 0;
		foreach ( $sites as $site ) {
			$row = self::row( $site, $from, $to );
			if ( null === $row ) {
				continue; // Deleted since get_sites(): not counted.
			}
			if ( 'ok' === $row['status'] ) {
				$total += (int) $row['views'];
			} else {
				++$left_out;
			}
			$rows[] = $row;
		}
		return array(
			'sites'    => $rows,
			'total'    => $total,
			'left_out' => $left_out,
			'page'     => $page,
			'pages'    => (int) ceil( $count / self::PER_PAGE ),
		);
	}

	/**
	 * One site's row, or null when the site is gone.
	 *
	 * @param \WP_Site $site The site.
	 * @param string   $from First day.
	 * @param string   $to   Last day.
	 * @return array<string,mixed>|null
	 */
	private static function row( $site, string $from, string $to ): ?array {
		$id = (int) $site->blog_id;
		if ( null === get_site( $id ) ) {
			return null;
		}
		switch_to_blog( $id );
		try {
			$views  = null;
			$status = 'inactive';
			if ( self::is_active() ) {
				$result = ( new Query() )->total( $from, $to );
				$status = is_wp_error( $result ) ? 'tables_missing' : 'ok';
				$views  = $result instanceof WP_Error ? null : $result;
			}
			return array(
				'id'        => $id,
				'name'      => (string) get_option( 'blogname' ),
				'url'       => home_url( '/' ),
				'admin_url' => get_admin_url( $id, 'index.php?page=performant-private-analytics' ),
				'views'     => $views,
				'status'    => $status,
			);
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether the plugin is active on the current site, by network or by the site.
	 */
	private static function is_active(): bool {
		$basename = plugin_basename( PERFANALYTICS_FILE );
		if ( in_array( $basename, (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}
		return is_array( get_site_option( 'active_sitewide_plugins' ) ) && isset( get_site_option( 'active_sitewide_plugins' )[ $basename ] );
	}
}
