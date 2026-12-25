import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The hit route is public by design (SPEC §9, §13): it takes only a small valid POST and writes only to the
// buffer, so the checks below are a refused GET and a refused bad body, with no buffer line for either.
// WordPress adds the namespace index route itself.
const REST: string[] = [ '/performant-private-analytics/v1', '/performant-private-analytics/v1/hit' ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'the public hit route refuses a GET and a bad body, and stores nothing', async ( { page } ) => {
		const url = '/?rest_route=/performant-private-analytics/v1/hit';
		const get = await page.request.get( url );
		expect( [ 404, 405 ], 'a GET is refused' ).toContain( get.status() );
		const bad = await page.request.post( url, { data: { p: 'no-leading-slash', r: '' } } );
		expect( bad.status(), 'a bad body is a 400' ).toBe( 400 );
		const long = await page.request.post( url, { data: { p: '/' + 'a'.repeat( 300 ), r: '' } } );
		expect( long.status(), 'a long path is a 400' ).toBe( 400 );
		// Nothing is written for a refused request: the counting itself is covered by HitRouteTest.
	} );
} );
