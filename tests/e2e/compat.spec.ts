import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §11/§12 conflict run: a cached or optimised page still counts once per load. Each plugin is
// activated alone for its case. A plugin the dev image lacks has its case skipped; nothing is downloaded.
let PATH = '/compat-spec-post/';

type Kind = 'cache' | 'optimiser';
interface Case {
	name: string;
	kind: Kind;
	slug: string;
	/** WP-CLI `eval` PHP run after activation to turn the feature on. */
	setup: string;
	/** What the plugin's own cache leaves in the HTML of a cached page. */
	marker?: RegExp;
}

const CASES: Case[] = [
	{ name: 'WP Super Cache, page cache', kind: 'cache', slug: 'wp-super-cache', setup: 'update_option( "ossdl_off_cdn_url", "" ); global $cache_enabled, $super_cache_enabled; $cache_enabled = true; $super_cache_enabled = true;', marker: /WP-Super-Cache|supercache/i },
	{ name: 'LiteSpeed Cache, page cache', kind: 'cache', slug: 'litespeed-cache', setup: 'do_action( "litespeed_conf_force", "cache", true );', marker: /LiteSpeed/i },
	{ name: 'W3 Total Cache, page cache', kind: 'cache', slug: 'w3-total-cache', setup: '$c = \\W3TC\\Dispatcher::component( "Config" ); $c->set( "pgcache.enabled", true ); $c->set( "pgcache.engine", "file" ); $c->save();', marker: /W3 Total Cache|Page Caching/i },
	{ name: 'Autoptimize, aggregate JS', kind: 'optimiser', slug: 'autoptimize', setup: 'update_option( "autoptimize_js", "on" ); update_option( "autoptimize_js_aggregate", "on" );' },
	{ name: 'LiteSpeed Cache, JS delay', kind: 'optimiser', slug: 'litespeed-cache', setup: 'do_action( "litespeed_conf_force", "optm-js_defer", 2 );' },
];

function installed( slug: string ): boolean {
	return wpCli( `plugin is-installed ${ slug } && echo yes || echo no` ).trim().endsWith( 'yes' );
}

function views(): number {
	const out = wpCli(
		`eval 'global $wpdb; $p = $wpdb->prefix . "perfanalytics_"; echo (int) $wpdb->get_var( "SELECT d.views FROM {$p}page_days d JOIN {$p}paths x ON x.id = d.path_id WHERE x.path = \\"${ PATH }\\" AND d.day = \\"" . wp_date( "Y-m-d" ) . "\\"" );'`
	);
	return parseInt( out.trim().split( '\n' ).pop() ?? '0', 10 ) || 0;
}

test.describe( 'Conflict run: a cached or optimised page still counts once', () => {
	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( { title: 'Compat spec post', slug: 'compat-spec-post', content: 'Count me.', status: 'publish', comment_status: 'closed' } );
		postId = post.id;
		PATH = new URL( post.link ).pathname;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	for ( const c of CASES ) {
		test( c.name, async ( { browser, baseURL } ) => {
			test.skip( ! installed( c.slug ), 'not in the dev image' );
			wpCli( `plugin activate ${ c.slug }` );
			try {
				wpCli( `eval '${ c.setup }'` );
				wpCli( 'cron event run perfanalytics_flush' );
				const before = views();
				const site = new URL( baseURL ?? 'http://localhost' ).host;
				const bodies: string[] = [];

				for ( let load = 0; load < 2; load++ ) {
					const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
					const page = await visitor.newPage();
					await page.addInitScript( () => Object.defineProperty( navigator, 'webdriver', { get: () => false } ) );
					const hits: string[] = [];
					page.on( 'request', ( request ) => {
						const url = new URL( request.url() );
						if ( request.method() === 'POST' && url.pathname.endsWith( '/performant-private-analytics/v1/hit' ) ) {
							hits.push( url.host );
						}
					} );
					const hit = page.waitForResponse( ( r ) => r.url().includes( '/performant-private-analytics/v1/hit' ) );
					const response = await page.goto( PATH );
					bodies.push( ( await response?.text() ) ?? '' );
					await hit;
					await page.waitForLoadState( 'load' );
					expect( hits ).toEqual( [ site ] );
					await visitor.close();
				}

				if ( c.kind === 'cache' && c.marker ) {
					expect( bodies[ 1 ] ).toMatch( c.marker ); // The second load was served by the plugin's cache.
				}

				wpCli( 'cron event run perfanalytics_flush' );
				expect( views() ).toBe( before + 2 );
			} finally {
				wpCli( `plugin deactivate ${ c.slug }` );
			}
		} );
	}

	test( 'consent plugins, defaults', async () => {
		// SPEC §11 names none; the dev image has no consent plugin, so there is nothing to run.
		test.skip( true, 'not in the dev image' );
	} );
} );
