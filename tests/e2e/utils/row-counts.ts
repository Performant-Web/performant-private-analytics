import { wpCli } from './debug-log';

/**
 * Rows in each of our tables, read through WP-CLI, so a spec can show that a refused request changes nothing.
 * The tables come from Tables::names(), never a count kept here: the 2026-12-27 nightly (#130) broke when a
 * fourth table arrived and the old pattern still expected three. A failed or partial read is an error, never a 0.
 */
export function rowCounts(): Record<string, number> {
	const out = wpCli(
		`eval 'global $wpdb; $c = array(); foreach ( Performant\\PrivateAnalytics\\Store\\Tables::names() as $t ) { $c[ $t ] = $wpdb->get_var( "SELECT COUNT(*) FROM $t" ); } echo wp_json_encode( $c );'`
	).trim();
	return parseRowCounts( out );
}

/** One whole number per table, and at least one table; anything else throws with the raw output. */
export function parseRowCounts( out: string ): Record<string, number> {
	let parsed: unknown;
	try {
		parsed = JSON.parse( out );
	} catch {
		parsed = null;
	}
	const entries = parsed && typeof parsed === 'object' && ! Array.isArray( parsed ) ? Object.entries( parsed ) : [];
	if ( entries.length === 0 || ! entries.every( ( [ , n ] ) => typeof n === 'string' && /^\d+$/.test( n ) ) ) {
		throw new Error( `the row counts are not one number per table: "${ out }"` );
	}
	return Object.fromEntries( entries.map( ( [ t, n ] ) => [ t, Number( n ) ] ) );
}
