import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 main flow: a real view is counted. A logged-out visitor opens a post, the beacon makes one
// POST to our hit route, the flush runs, and the page-day row for today (site time zone) is one higher.
let PATH = '/count-spec-post/';

function views(): number {
	const out = wpCli(
		`eval 'global $wpdb; $p = $wpdb->prefix . "perfanalytics_"; echo (int) $wpdb->get_var( "SELECT d.views FROM {$p}page_days d JOIN {$p}paths x ON x.id = d.path_id WHERE x.path = \\"${ PATH }\\" AND d.day = \\"" . wp_date( "Y-m-d" ) . "\\"" );'`
	);
	return parseInt( out.trim().split( '\n' ).pop() ?? '0', 10 ) || 0;
}

test.describe( 'Counting a view', () => {
	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( { title: 'Count spec post', slug: 'count-spec-post', content: 'Count me.', status: 'publish', comment_status: 'closed' } );
		postId = post.id;
		PATH = new URL( post.link ).pathname; // The site's permalink structure decides it.
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'one logged-out view adds one to today, with no cookie, storage or outside request', async ( { browser, baseURL } ) => {
		wpCli( 'cron event run perfanalytics_flush' ); // Start from an empty buffer.
		const before = views();

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await visitor.newPage();
		// The beacon skips automated browsers (navigator.webdriver); this visitor is a real one.
		await page.addInitScript( () => Object.defineProperty( navigator, 'webdriver', { get: () => false } ) );
		const site = new URL( baseURL ?? 'http://localhost' ).host;
		const hits: string[] = [];
		const elsewhere: string[] = [];
		const cookies: string[] = [];
		page.on( 'request', ( request ) => {
			const url = new URL( request.url() );
			// The theme's author card prints the author's image with core's get_avatar(), which links secure.gravatar.com/avatar/…; that is core's, not ours.
			const coreAvatar = url.host === 'secure.gravatar.com' && url.pathname.startsWith( '/avatar/' );
			if ( /^https?:$/.test( url.protocol ) && url.host !== site && ! coreAvatar ) {
				elsewhere.push( request.url() );
			}
			if ( request.method() === 'POST' && url.pathname.endsWith( '/performant-private-analytics/v1/hit' ) ) {
				hits.push( request.url() );
			}
		} );
		page.on( 'response', async ( response ) => {
			const header = await response.headerValue( 'set-cookie' );
			if ( header ) {
				cookies.push( header );
			}
		} );

		const hit = page.waitForResponse( ( response ) => response.url().includes( '/performant-private-analytics/v1/hit' ) );
		await page.goto( `${ PATH }?email=a@b.test#top` );
		await hit;
		await page.waitForLoadState( 'load' ); // Not networkidle (QUALITY §8.1): the hit response is already awaited.

		expect( hits ).toHaveLength( 1 );
		expect( new URL( hits[ 0 ] ).host ).toBe( site );
		expect( elsewhere ).toEqual( [] );
		expect( cookies ).toEqual( [] );
		expect( await page.evaluate( () => document.cookie ) ).toBe( '' );
		expect( await page.evaluate( () => localStorage.length ) ).toBe( 0 );
		// Core's emoji loader (wp-includes/js/wp-emoji-loader.js) writes this one key; nothing else is allowed.
		expect( ( await page.evaluate( () => Object.keys( sessionStorage ) ) ).filter( ( key ) => 'wpEmojiSettingsSupports' !== key ) ).toEqual( [] );
		await visitor.close();

		wpCli( 'cron event run perfanalytics_flush' );
		expect( views() ).toBe( before + 1 );
	} );
} );
