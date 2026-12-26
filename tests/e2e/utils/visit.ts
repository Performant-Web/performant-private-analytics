import type { Browser, Page, Response } from '@playwright/test';
import { wpCli } from './debug-log';

// Helpers shared by the conflict and count specs. Each takes the path it needs, so no spec keeps
// a module-level path that another test could read before beforeAll has set it.

export interface LoggedOutVisit {
	page: Page;
	response: Response | null;
	/** Body of the document as the visitor received it (a cached page's body is what the cache served). */
	body: string;
	/** POSTs to our hit route, as full URLs. */
	hits: string[];
	/** Requests to any other host, except core's avatar images. */
	elsewhere: string[];
	/** Set-Cookie headers the visitor received. */
	cookies: string[];
	close: () => Promise< void >;
}

/**
 * Open a page as a logged-out visitor with empty storage, wait for our beacon's hit response,
 * and record what the page sent and received. The caller asserts on the result.
 */
export async function visitAsLoggedOut( browser: Browser, url: string, site: string ): Promise< LoggedOutVisit > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	// The beacon skips automated browsers (navigator.webdriver); this visitor is a real one.
	await page.addInitScript( () => Object.defineProperty( navigator, 'webdriver', { get: () => false } ) );

	const hits: string[] = [];
	const elsewhere: string[] = [];
	const cookies: string[] = [];
	page.on( 'request', ( request ) => {
		const requested = new URL( request.url() );
		// The theme's author card prints the author's image with core's get_avatar(), which links secure.gravatar.com/avatar/…; that is core's, not ours.
		const coreAvatar = requested.host === 'secure.gravatar.com' && requested.pathname.startsWith( '/avatar/' );
		if ( /^https?:$/.test( requested.protocol ) && requested.host !== site && ! coreAvatar ) {
			elsewhere.push( request.url() );
		}
		if ( request.method() === 'POST' && requested.pathname.endsWith( '/performant-private-analytics/v1/hit' ) ) {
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
	const response = await page.goto( url );
	const body = ( await response?.text() ) ?? '';
	await hit;
	await page.waitForLoadState( 'load' ); // Not networkidle (QUALITY §8.1): the hit response is already awaited.

	return { page, response, body, hits, elsewhere, cookies, close: () => context.close() };
}

/** Empty the hit buffer into the page-day table, so the next count starts from a known state. */
export function flushHits(): void {
	wpCli( 'cron event run perfanalytics_flush' );
}

/** Today's (site time zone) view count for a path, read after a flush. */
export function todaysViews( path: string ): number {
	const out = wpCli(
		`eval 'global $wpdb; $p = $wpdb->prefix . "perfanalytics_"; echo (int) $wpdb->get_var( "SELECT d.views FROM {$p}page_days d JOIN {$p}paths x ON x.id = d.path_id WHERE x.path = \\"${ path }\\" AND d.day = \\"" . wp_date( "Y-m-d" ) . "\\"" );'`
	);
	return parseInt( out.trim().split( '\n' ).pop() ?? '0', 10 ) || 0;
}

interface PostRequester {
	requestUtils: {
		createPost: ( post: { title: string; slug: string; content: string; status: 'publish'; comment_status: 'closed' } ) => Promise< { id: number; link: string } >;
		rest: ( options: { method: 'DELETE'; path: string; params: { force: true } } ) => Promise< unknown >;
	};
}

/** A published post for a spec; returns its id and the site's own path to it. */
export async function createSpecPost( { requestUtils }: PostRequester, title: string, slug: string ): Promise< { id: number; path: string } > {
	const post = await requestUtils.createPost( { title, slug, content: 'Count me.', status: 'publish', comment_status: 'closed' } );
	return { id: post.id, path: new URL( post.link ).pathname }; // The site's permalink structure decides it.
}

export async function deleteSpecPost( { requestUtils }: PostRequester, id: number ): Promise< void > {
	await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ id }`, params: { force: true } } );
}
