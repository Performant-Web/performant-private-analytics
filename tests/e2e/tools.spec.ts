import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { readFileSync } from 'fs';
import { wpCli } from './utils/debug-log';

// SPEC §12 main flow of the Tools tab (F5, F6): Clear all data asks first and Cancel changes nothing;
// OK empties the data; the export buttons download a CSV.
const SCREEN = '/wp-admin/index.php?page=performant-private-analytics';

function seed(): void {
	wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_small();'` );
}

test.describe( 'Analytics Tools', () => {
	test.beforeEach( () => seed() );

	test( 'Clear all data: Cancel keeps the numbers, OK deletes them', async ( { page } ) => {
		await page.goto( `${ SCREEN }&range=30d` );
		const before = ( await page.locator( '.perfanalytics-total' ).textContent() ) ?? '';
		expect( parseInt( before.replace( /\D/g, '' ), 10 ) ).toBeGreaterThan( 0 );

		await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Tools' } ).click();
		page.once( 'dialog', ( dialog ) => {
			expect( dialog.message() ).toBe( "Delete all analytics data? This can't be undone." );
			void dialog.dismiss();
		} );
		await page.getByRole( 'button', { name: 'Clear all data' } ).click();
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.locator( '.perfanalytics-total' ) ).toHaveText( before );

		await page.goto( `${ SCREEN }&tab=tools` );
		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await page.getByRole( 'button', { name: 'Clear all data' } ).click();
		await expect( page.locator( '.perfanalytics-clear-notice' ) ).toHaveText( 'All analytics data was deleted.' );

		// With nothing stored the Overview shows its empty state, not a total.
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.locator( '.perfanalytics-total' ) ).toHaveCount( 0 );
		await expect( page.getByText( 'Counting has started.' ) ).toBeVisible();
	} );

	test( 'Export pages (CSV) downloads the pages file', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=tools` );
		const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'button', { name: 'Export pages (CSV)' } ).click() ] );
		expect( download.suggestedFilename() ).toMatch( /^performant-private-analytics-pages-.+\.csv$/ );
		const path = await download.path();
		const text = readFileSync( path, 'utf8' );
		expect( text.split( '\n' )[ 0 ] ).toBe( 'date,path,views' );
	} );
} );
