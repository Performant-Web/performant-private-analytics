import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// SPEC §12 main flow of the Settings tab (F7): "Count logged-in users" puts the beacon on the page for
// the administrator; unticked, it is gone. A bad retention is refused and the old value stays (F8).
const SETTINGS = '/wp-admin/index.php?page=performant-private-analytics&tab=settings';

test.describe( 'Analytics Settings', () => {
	let link = '';
	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( { title: 'Settings post', content: 'Read.', status: 'publish' } );
		postId = post.id;
		link = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'Count logged-in users turns the beacon on and off for the administrator', async ( { page } ) => {
		await page.goto( SETTINGS );
		await page.getByLabel( 'Count logged-in users' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await page.goto( link );
		await expect( page.locator( 'script#perfanalytics-beacon' ) ).toHaveCount( 1 );

		await page.goto( SETTINGS );
		await page.getByLabel( 'Count logged-in users' ).uncheck();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await page.goto( link );
		await expect( page.locator( 'script#perfanalytics-beacon' ) ).toHaveCount( 0 );
	} );

	test( 'a retention outside 1 to 120 is refused and the old value stays', async ( { page } ) => {
		await page.goto( SETTINGS );
		await page.getByLabel( 'Keep data for' ).fill( '30' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByLabel( 'Keep data for' ) ).toHaveValue( '30' );
		await page.getByLabel( 'Keep data for' ).evaluate( ( el: HTMLInputElement ) => {
			el.removeAttribute( 'max' );
			el.type = 'text';
		} );
		await page.getByLabel( 'Keep data for' ).fill( '121' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByText( 'Keep data for must be a whole number of months from 1 to 120.' ) ).toBeVisible();
		await expect( page.getByLabel( 'Keep data for' ) ).toHaveValue( '30' );
	} );
} );
