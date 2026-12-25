import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 main flow: the Overview shows the status line, and a range change moves the total, which equals the sum of the per-day table.
const SCREEN = '/wp-admin/index.php?page=performant-private-analytics';

function seed(): void {
	wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_small();'` );
}

test.describe( 'Analytics Overview', () => {
	test.beforeAll( () => seed() );

	test( 'range change moves the total, which equals the table', async ( { page } ) => {
		await page.goto( `${ SCREEN }&range=30d` );
		await expect( page.locator( '.perfanalytics .notice-success, .perfanalytics .notice-warning' ).first() ).toBeVisible();

		const total = async () => parseInt( ( ( await page.locator( '.perfanalytics-total' ).textContent() ) ?? '' ).replace( /\D/g, '' ), 10 );
		const tableSum = async () => {
			const cells = await page.locator( '#perfanalytics-days tbody td:nth-child(2)' ).allTextContents();
			return cells.reduce( ( sum, cell ) => sum + parseInt( cell.replace( /\D/g, '' ), 10 ), 0 );
		};
		const before = await total();
		expect( before ).toBe( await tableSum() );

		await page.getByLabel( 'Range' ).selectOption( '7d' );
		await page.getByRole( 'button', { name: 'Show' } ).click();
		await expect( page.locator( '#perfanalytics-days tbody tr' ) ).toHaveCount( 7 );
		const after = await total();
		expect( after ).not.toBe( before );
		expect( after ).toBe( await tableSum() );
	} );

	test( 'the chart table is reachable by keyboard', async ( { page } ) => {
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Show' } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( page.locator( '#perfanalytics-days' ) ).toBeFocused();
	} );

	test( 'Show more adds rows without a page load, still ordered by views', async ( { page } ) => {
		wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_large( 0.001 );'` );
		await page.goto( `${ SCREEN }&range=90d` );
		await page.evaluate( () => ( ( window as any ).sameLoad = true ) );
		const rows = page.locator( '.perfanalytics-list[data-section="pages"] tbody tr' );
		await expect( rows ).toHaveCount( 20 );
		await page.locator( '.perfanalytics-list[data-section="pages"]' ).getByRole( 'button', { name: 'Show more' } ).click();
		await expect( rows ).toHaveCount( 40 );
		expect( await page.evaluate( () => ( window as any ).sameLoad ) ).toBe( true );
		const views = ( await rows.locator( 'td:nth-child(2)' ).allTextContents() ).map( ( v ) => parseInt( v.replace( /\D/g, '' ), 10 ) );
		expect( views ).toEqual( [ ...views ].sort( ( a, b ) => b - a ) );
	} );
} );
