import type { Browser } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { createSpecPost, deleteSpecPost, flushHits, todaysViews, visitAsLoggedOut } from './utils/visit';

// SPEC §11/§12 conflict run: a cached or optimised page still counts once per load. The baseline
// case runs with no plugin and always runs, so CI checks the counting even when the plugin cases skip.
// Each plugin is activated alone for its case. A plugin the dev image lacks has its case skipped;
// nothing is downloaded.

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

/**
 * Two logged-out loads of the post. Each load sends exactly one hit to the site's own host, and the
 * day's views rise by two. A marker, when given, must appear in the second body: a cache served it.
 */
async function expectTwoLoadsCountedTwice( browser: Browser, baseURL: string | undefined, path: string, marker?: RegExp ): Promise< void > {
	flushHits(); // Start from an empty buffer.
	const before = todaysViews( path );
	const site = new URL( baseURL ?? 'http://localhost' ).host;
	const bodies: string[] = [];

	for ( let load = 0; load < 2; load++ ) {
		const visit = await visitAsLoggedOut( browser, path, site );
		bodies.push( visit.body );
		expect( visit.hits ).toHaveLength( 1 );
		expect( new URL( visit.hits[ 0 ] ).host ).toBe( site );
		await visit.close();
	}

	if ( marker ) {
		expect( bodies[ 1 ] ).toMatch( marker );
	}

	flushHits();
	expect( todaysViews( path ) ).toBe( before + 2 );
}

test.describe( 'Conflict run: a cached or optimised page still counts once', () => {
	let postId = 0;
	let postPath = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await createSpecPost( { requestUtils }, 'Compat spec post', 'compat-spec-post' );
		postId = post.id;
		postPath = post.path;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await deleteSpecPost( { requestUtils }, postId );
	} );

	test( 'no conflict plugin: two loads count twice', async ( { browser, baseURL } ) => {
		await expectTwoLoadsCountedTwice( browser, baseURL, postPath );
	} );

	for ( const c of CASES ) {
		test( c.name, async ( { browser, baseURL } ) => {
			test.skip( ! installed( c.slug ), 'not in the dev image' );
			wpCli( `plugin activate ${ c.slug }` );
			try {
				wpCli( `eval '${ c.setup }'` );
				await expectTwoLoadsCountedTwice( browser, baseURL, postPath, c.marker );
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
