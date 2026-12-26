import { createRequire } from 'node:module';
import path from 'node:path';
import { test, expect, type Page, type TestInfo } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from '../utils/debug-log';

// Org pain suite, a11y (QUALITY §3, STANDARDS §8.5, SPEC §9): axe-core on every tab of Dashboard → Analytics,
// and on its status and empty states. Serious or critical violations fail; every violation is attached to the report.
// axe-core is the dev image's copy, injected as Activity Log's pilot does: no new dependency. A missing file fails, never skips.
const SCREEN = '/wp-admin/index.php?page=performant-private-analytics';
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAILING_IMPACTS = [ 'serious', 'critical' ];

type Violation = { id: string; impact: string | null | undefined; help: string; targets: string[] };

function axeFile(): string {
	const load = createRequire( path.join( process.cwd(), 'package.json' ) );
	try {
		return load.resolve( 'axe-core/axe.min.js' );
	} catch ( error ) {
		throw new Error( `axe-core/axe.min.js is missing from the dev image: ${ String( error ) }` );
	}
}

/** Run axe on the screen's content, attach every violation, and fail on serious or critical ones. */
async function audit( page: Page, testInfo: TestInfo, state: string ): Promise< void > {
	await page.addScriptTag( { path: axeFile() } );
	const violations: Violation[] = await page.evaluate( async ( tags ) => {
		const result = await ( window as any ).axe.run( '#wpbody-content', { runOnly: { type: 'tag', values: tags } } );
		return result.violations.map( ( v: any ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			targets: v.nodes.slice( 0, 5 ).map( ( node: any ) => node.target.join( ' ' ) ),
		} ) );
	}, TAGS );
	await testInfo.attach( `axe-${ state }.json`, { body: JSON.stringify( violations, null, 2 ), contentType: 'application/json' } );
	const failing = violations.filter( ( v ) => FAILING_IMPACTS.includes( v.impact ?? '' ) );
	expect( failing, `${ state }: serious or critical violations` ).toEqual( [] );
}

function seed(): void {
	wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_small();'` );
}

/** The Tools tab's Clear all data, accepting its confirmation, as a user does. */
async function clearAllData( page: Page ): Promise< void > {
	await page.goto( `${ SCREEN }&tab=tools` );
	page.once( 'dialog', ( dialog ) => void dialog.accept() );
	await page.getByRole( 'button', { name: 'Clear all data' } ).click();
	await expect( page.locator( '.perfanalytics-clear-notice' ) ).toHaveText( 'All analytics data was deleted.' );
}

/** Put the tables back after a test dropped one. dbDelta is idempotent, so this is safe when they exist. */
function repairTables(): void {
	wpCli( `eval 'Performant\\PrivateAnalytics\\Store\\Tables::install();'` );
}

test.describe( 'Org a11y: every Analytics tab, and its status and empty states', () => {
	test.afterEach( () => repairTables() );

	test( 'Overview with data: chart, per-day table and both top lists', async ( { page }, testInfo ) => {
		seed();
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.locator( '.perfanalytics-total' ) ).toBeVisible();
		await expect( page.locator( '.perfanalytics-list' ).nth( 1 ) ).toBeVisible();
		await audit( page, testInfo, 'overview' );
	} );

	test( 'Overview with no data: the empty state', async ( { page }, testInfo ) => {
		seed();
		await clearAllData( page );
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.getByText( 'Counting has started.' ) ).toBeVisible();
		await audit( page, testInfo, 'overview-empty' );
	} );

	test( 'Overview with a table dropped: the red status line and Repair tables', async ( { page }, testInfo ) => {
		seed();
		wpCli( `eval 'global $wpdb; $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}perfanalytics_page_days" );'` );
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.getByText( 'Counting is paused: the analytics tables are missing' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Repair tables' } ) ).toBeVisible();
		await audit( page, testInfo, 'overview-tables-missing' );
	} );

	test( 'Tools tab', async ( { page }, testInfo ) => {
		await page.goto( `${ SCREEN }&tab=tools` );
		await expect( page.getByRole( 'button', { name: 'Clear all data' } ) ).toBeVisible();
		await audit( page, testInfo, 'tools' );
	} );

	test( 'Settings tab', async ( { page }, testInfo ) => {
		await page.goto( `${ SCREEN }&tab=settings` );
		await expect( page.locator( '.nav-tab-active' ) ).toContainText( 'Settings' );
		await audit( page, testInfo, 'settings' );
	} );
} );
