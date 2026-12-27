<?php
/**
 * The kinds of hit.
 *
 * @package Performant\PrivateAnalytics
 */

namespace Performant\PrivateAnalytics\Collect;

/**
 * The fixed list of hit kinds (SPEC §8 F11). A client sends no kind for a page, `nf` or `s` otherwise.
 */
final class Kind {

	/**
	 * A page view: what a hit without a kind is. Never accepted from a client.
	 */
	public const PAGE = 'page';

	/**
	 * A 404 page.
	 */
	public const NOT_FOUND = 'nf';

	/**
	 * A search-results page. Its term is never sent or stored.
	 */
	public const SEARCH = 's';

	/**
	 * The reserved path every search view is counted under.
	 */
	public const SEARCH_LABEL = '(search)';

	/**
	 * The kind to store, or null when the hit must be refused.
	 *
	 * @param mixed $value Raw `k` field; null when the field is absent.
	 */
	public static function from( $value ): ?string {
		if ( null === $value ) {
			return self::PAGE;
		}
		// Strict comparison: case-sensitive, and no number or boolean slips through.
		if ( self::NOT_FOUND === $value || self::SEARCH === $value ) {
			return $value;
		}
		return null;
	}
}
