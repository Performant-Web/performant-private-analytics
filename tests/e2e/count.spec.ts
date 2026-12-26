import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { createSpecPost, deleteSpecPost, flushHits, todaysViews, visitAsLoggedOut } from './utils/visit';

// SPEC §12 main flow: a real view is counted. A logged-out visitor opens a post, the beacon makes one
// POST to our hit route, the flush runs, and the page-day row for today (site time zone) is one higher.
test.describe( 'Counting a view', () => {
	let postId = 0;
	let postPath = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await createSpecPost( { requestUtils }, 'Count spec post', 'count-spec-post' );
		postId = post.id;
		postPath = post.path;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await deleteSpecPost( { requestUtils }, postId );
	} );

	test( 'one logged-out view adds one to today, with no cookie, storage or outside request', async ( { browser, baseURL } ) => {
		flushHits(); // Start from an empty buffer.
		const before = todaysViews( postPath );

		const site = new URL( baseURL ?? 'http://localhost' ).host;
		const visit = await visitAsLoggedOut( browser, `${ postPath }?email=a@b.test#top`, site );
		const { page } = visit;

		expect( visit.hits ).toHaveLength( 1 );
		expect( new URL( visit.hits[ 0 ] ).host ).toBe( site );
		expect( visit.elsewhere ).toEqual( [] );
		expect( visit.cookies ).toEqual( [] );
		expect( await page.evaluate( () => document.cookie ) ).toBe( '' );
		expect( await page.evaluate( () => localStorage.length ) ).toBe( 0 );
		// Core's emoji loader (wp-includes/js/wp-emoji-loader.js) writes this one key; nothing else is allowed.
		expect( ( await page.evaluate( () => Object.keys( sessionStorage ) ) ).filter( ( key ) => 'wpEmojiSettingsSupports' !== key ) ).toEqual( [] );
		await visit.close();

		flushHits();
		expect( todaysViews( postPath ) ).toBe( before + 1 );
	} );
} );
