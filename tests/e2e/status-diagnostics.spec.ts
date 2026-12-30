import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §8 F4 and §6 rule 8 (QUALITY §9 accuracy, #147): the Status line and Copy diagnostics must say what is
// stored. Each known state is set through WP-CLI, the screen is read, and every compared value is read again
// through WP-CLI. Admin\Status and Admin\Diagnostics are never used as the source of truth.
const SCREEN = '/wp-admin/index.php?page=performant-private-analytics';
const TABLE_SHORT_NAMES = [ 'paths', 'page_days', 'referrer_days', 'notfound_days' ];
const FIVE_MINUTES = 300;

interface StoredState {
	last_flush: number;
	last_error: string;
	dropped: number;
	trimmed_before: string;
}

function wpJson<T>( command: string ): T {
	return JSON.parse( wpCli( command ) ) as T;
}

function storedState(): StoredState {
	return wpJson<StoredState>( 'option get perfanalytics_state --format=json' );
}

function setStoredState( lastFlush: number, dropped: number ): void {
	wpCli( `eval '$s = array_merge( Performant\\PrivateAnalytics\\Lifecycle::STATE_DEFAULTS, array( "last_flush" => ${ lastFlush }, "dropped" => ${ dropped } ) ); update_option( "perfanalytics_state", $s, false );'` );
}

function bufferCount(): string {
	return wpCli( `eval 'echo (new Performant\\PrivateAnalytics\\Buffer\\File())->count();'` ).trim();
}

function clearBuffer(): void {
	wpCli( `eval 'echo (new Performant\\PrivateAnalytics\\Buffer\\File())->clear() ? "cleared" : "failed";'` );
}

function dropTable( short: string ): void {
	wpCli( `eval 'global $wpdb; $wpdb->query( "DROP TABLE IF EXISTS " . Performant\\PrivateAnalytics\\Store\\Tables::names()["${ short }"] );'` );
}

// The full name for this site's prefix. Matching on the suffix alone would also match another prefix's table.
function tableName( short: string ): string {
	return wpCli( `eval 'echo Performant\\PrivateAnalytics\\Store\\Tables::names()["${ short }"];'` ).trim();
}

function existingTables(): string[] {
	return wpCli( 'db tables --all-tables-with-prefix' )
		.split( '\n' )
		.map( ( name ) => name.trim() );
}

// The flush runs every minute. Moved an hour out for this spec, so a due WP-Cron run during a page load can't
// reset last_flush under the state the spec set.
function holdFlushForSpec(): void {
	wpCli( 'cron event delete perfanalytics_flush' );
	wpCli( "cron event schedule perfanalytics_flush '+1 hour' perfanalytics_minute" );
}

function restoreFlush(): void {
	wpCli( 'cron event delete perfanalytics_flush' );
	wpCli( 'cron event schedule perfanalytics_flush now perfanalytics_minute' );
}

function nextRun( hook: string ): string {
	const rows = wpJson<Array<{ next_run_gmt: string }>>( `cron event list --hook=${ hook } --fields=next_run_gmt --format=json` );
	return rows.length > 0 ? `${ rows[ 0 ].next_run_gmt } UTC` : 'not scheduled';
}

function utcStamp( epoch: number ): string {
	return new Date( epoch * 1000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' ) + ' UTC';
}

function statusLine( page: Page ) {
	return page.locator( '.notice.inline strong' ).first();
}

// "Label: value" per line, as the textarea holds them.
async function diagnosticsLines( page: Page ): Promise< Map< string, string > > {
	const text = await page.locator( '#perfanalytics-diagnostics' ).inputValue();
	return new Map(
		text.split( '\n' ).map( ( line ): [ string, string ] => {
			const at = line.indexOf( ': ' );
			return [ line.slice( 0, at ), line.slice( at + 2 ) ];
		} )
	);
}

test.describe( 'Status line and Copy diagnostics match the stored values', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( () => {
		// Non-default values, so a hard-coded default can't pass.
		wpCli( 'option update perfanalytics_retention_months 6' );
		wpCli( 'option update perfanalytics_count_logged_in 1' );
		wpCli( 'option update perfanalytics_keep_data 0' );
		holdFlushForSpec();
		clearBuffer();
	} );

	test.afterAll( () => {
		wpCli( 'option update perfanalytics_retention_months 24' );
		wpCli( 'option update perfanalytics_count_logged_in 0' );
		wpCli( 'option update perfanalytics_keep_data 0' );
		wpCli( 'eval \'update_option( "perfanalytics_state", Performant\\PrivateAnalytics\\Lifecycle::STATE_DEFAULTS, false );\'' );
		clearBuffer();
		restoreFlush();
		wpCli( 'eval \'echo Performant\\PrivateAnalytics\\Store\\Tables::install() ? "tables ok" : "tables failed";\'' );
	} );

	test( 'green: "Last updated" and every compared diagnostics line match what is stored', async ( { page } ) => {
		setStoredState( Math.floor( Date.now() / 1000 ) - FIVE_MINUTES, 3 );
		expect( bufferCount() ).toBe( '0' );

		await page.goto( SCREEN );
		// The age is intdiv( seconds, 60 ): 5 minutes, or 6 if the clock crosses a minute while the page loads.
		await expect( statusLine( page ) ).toHaveText( /^Counting\. Last updated (5|6) minutes ago\.$/ );

		await page.goto( `${ SCREEN }&tab=tools` );
		const shown = await diagnosticsLines( page );
		const state = storedState();

		// Guards: the known state is really set, so the comparisons below are not against defaults.
		expect( wpCli( 'option get perfanalytics_retention_months' ).trim() ).toBe( '6' );
		expect( state.dropped ).toBe( 3 );

		expect( shown.get( 'Retention months' ) ).toBe( wpCli( 'option get perfanalytics_retention_months' ).trim() );
		expect( shown.get( 'Count logged-in users' ) ).toBe( wpCli( 'option get perfanalytics_count_logged_in' ).trim() === '1' ? 'yes' : 'no' );
		expect( shown.get( 'Keep data on uninstall' ) ).toBe( wpCli( 'option get perfanalytics_keep_data' ).trim() === '1' ? 'yes' : 'no' );
		const dbVersion = wpCli( 'option get perfanalytics_db_version' ).trim();
		expect( shown.get( 'Database version' ) ).toBe( dbVersion === '' ? 'not set' : dbVersion );
		expect( shown.get( 'Last flush' ) ).toBe( utcStamp( state.last_flush ) );
		expect( shown.get( 'Dropped views' ) ).toBe( String( state.dropped ) );
		expect( shown.get( 'Buffered lines' ) ).toBe( bufferCount() );
		expect( shown.get( 'Next flush' ) ).toBe( nextRun( 'perfanalytics_flush' ) );
		expect( shown.get( 'Next cleanup' ) ).toBe( nextRun( 'perfanalytics_cleanup' ) );
	} );

	test( 'red: the line names the missing tables, Repair tables brings them back and the line turns green', async ( { page } ) => {
		setStoredState( Math.floor( Date.now() / 1000 ) - FIVE_MINUTES, 0 );
		dropTable( 'page_days' );
		expect( existingTables() ).not.toContain( tableName( 'page_days' ) );

		await page.goto( SCREEN );
		await expect( statusLine( page ) ).toHaveText( 'Counting is paused: the analytics tables are missing or could not be created.' );

		await page.getByRole( 'button', { name: 'Repair tables' } ).click();
		await expect( page.locator( '.notice.inline p', { hasText: 'Tables repaired.' } ) ).toBeVisible();
		await expect( statusLine( page ) ).toHaveText( /^Counting\. Last updated (5|6) minutes ago\.$/ );

		const tables = existingTables();
		for ( const short of TABLE_SHORT_NAMES ) {
			expect( tables ).toContain( tableName( short ) );
		}
	} );
} );
