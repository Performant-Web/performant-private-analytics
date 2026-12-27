import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { flushHits, visitAsLoggedOut } from './utils/visit';

// SPEC §8 F11 main flow: with "Also count 404 and search-result pages" on, a logged-out 404 view makes one
// POST to our own host, sets no cookie, and after a flush the path is in the Overview's "Not found" list with 1.
test.describe( 'Counting a 404 view', () => {
	test.beforeAll( () => {
		wpCli( 'option update perfanalytics_count_other 1' );
	} );

	test.afterAll( () => {
		wpCli( 'option update perfanalytics_count_other 0' );
	} );

	test( 'a 404 view is added to the Not found list', async ( { browser, baseURL, page } ) => {
		flushHits();
		const path = `/no-such-page-${ Math.random().toString( 36 ).slice( 2, 10 ) }/`;
		const site = new URL( baseURL ?? 'http://localhost' ).host;

		const visit = await visitAsLoggedOut( browser, path, site );
		expect( visit.hits ).toHaveLength( 1 );
		expect( new URL( visit.hits[ 0 ] ).host ).toBe( site );
		expect( visit.elsewhere ).toEqual( [] );
		expect( visit.cookies ).toEqual( [] );
		expect( await visit.page.evaluate( () => document.cookie ) ).toBe( '' );
		expect( await visit.page.evaluate( () => localStorage.length ) ).toBe( 0 );
		await visit.close();

		flushHits();
		await page.goto( '/wp-admin/index.php?page=performant-private-analytics' );
		const row = page.locator( '.perfanalytics-list', { hasText: 'Not found' } ).getByRole( 'row', { name: path } );
		await expect( row ).toBeVisible();
		await expect( row.getByRole( 'cell' ).nth( 1 ) ).toHaveText( '1' );
	} );
} );
