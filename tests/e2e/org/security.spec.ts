import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';
import { flushHits } from '../utils/visit';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The hit route is public by design (SPEC §9, §13): it takes only a small valid POST and writes only to the
// buffer, so the checks below are a refused GET and a refused bad body, with no buffer line for either.
// WordPress adds the namespace index route itself.
const REST: string[] = [
	'/performant-private-analytics/v1',
	'/performant-private-analytics/v1/hit',
	'/performant-private-analytics/v1/report',
	'/performant-private-analytics/v1/clear',
	'/performant-private-analytics/v1/settings',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfanalytics_clear_confirm', 'admin_post_perfanalytics_export', 'admin_post_perfanalytics_repair_tables', 'admin_post_perfanalytics_save_settings' ];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

// Unflushed lines in the buffer, read through WP-CLI. A failed or empty read is an error, never a 0.
function bufferLines(): number {
	const out = wpCli( `eval 'echo ( new Performant\\PrivateAnalytics\\Buffer\\File() )->count();'` ).trim();
	const lines = Number( out );
	if ( out === '' || ! Number.isInteger( lines ) ) {
		throw new Error( `the buffer count is not a number: "${ out }"` );
	}
	return lines;
}

// Rows in each of our tables (four since v0.2, #111), read through WP-CLI, so a refused clear can be shown to change nothing.
function rowCounts(): string {
	const out = wpCli( `eval 'global $wpdb; foreach ( Performant\\PrivateAnalytics\\Store\\Tables::names() as $t ) { echo $wpdb->get_var( "SELECT COUNT(*) FROM $t" ), ","; }'` ).trim();
	if ( ! /^(\d+,){4}$/.test( out ) ) {
		throw new Error( `the row counts are not numbers: "${ out }"` );
	}
	return out;
}

// A subscriber logged in with its own context; the callback gets their page. The user is deleted after.
async function asSubscriber( browser: any, requestUtils: any, run: ( subPage: any ) => Promise<void> ): Promise<void> {
	const login = `e2e_sub_${ Date.now() }`;
	const user = ( await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/users',
		data: { username: login, email: `${ login }@example.test`, password: 'subscriber-pass-1!', roles: [ 'subscriber' ] },
	} ) ) as { id: number };
	const subscriber = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	try {
		const subPage = await subscriber.newPage();
		await submitLoginForm( subPage, login, 'subscriber-pass-1!' );
		await run( subPage );
	} finally {
		await subscriber.close();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
	}
}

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
		const before = bufferLines();
		const get = await page.request.get( url );
		expect( [ 404, 405 ], 'a GET is refused' ).toContain( get.status() );
		const bad = await page.request.post( url, { data: { p: 'no-leading-slash', r: '' } } );
		expect( bad.status(), 'a bad body is a 400' ).toBe( 400 );
		const long = await page.request.post( url, { data: { p: '/' + 'a'.repeat( 300 ), r: '' } } );
		expect( long.status(), 'a long path is a 400' ).toBe( 400 );
		expect( bufferLines(), 'the refused requests write no buffer line' ).toBe( before );
		// A valid hit is counted, so the check above can only pass because the refusals wrote nothing.
		const valid = await page.request.post( url, { data: { p: '/', r: '' } } );
		expect( valid.status(), 'a valid hit is a 204' ).toBe( 204 );
		expect( bufferLines(), 'the valid hit adds one buffer line' ).toBe( before + 1 );
	} );

	test( 'the report route refuses anonymous users, subscribers and a missing nonce', async ( { page, browser, requestUtils } ) => {
		const url = '/?rest_route=/performant-private-analytics/v1/report&section=totals';
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			expect( ( await anonymous.request.get( url ) ).status(), 'anonymous is a 401' ).toBe( 401 );
		} finally {
			await anonymous.close();
		}

		const admin = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
		const adminNonce = ( ( await admin.json() ) as Probe ).nonce;
		expect( ( await page.request.get( url ) ).status(), 'the administrator without a nonce is a 401' ).toBe( 401 );
		const ok = await page.request.get( url, { headers: { 'X-WP-Nonce': adminNonce } } );
		expect( ok.status(), 'the administrator with a nonce is a 200' ).toBe( 200 );

		const login = `e2e_sub_${ Date.now() }`;
		const user = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password: 'subscriber-pass-1!', roles: [ 'subscriber' ] },
		} ) ) as { id: number };
		const subscriber = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const subPage = await subscriber.newPage();
			await submitLoginForm( subPage, login, 'subscriber-pass-1!' );
			const probe = await subPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.get( url, { headers: { 'X-WP-Nonce': nonce } } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} finally {
			await subscriber.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'the repair tables action refuses anonymous users, subscribers and a bad nonce', async ( { page, browser, requestUtils } ) => {
		const url = '/wp-admin/admin-post.php';
		const action = 'perfanalytics_repair_tables';
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const res = await anonymous.request.post( url, { form: { action, _wpnonce: 'x' }, maxRedirects: 0 } );
			expect( res.status(), 'anonymous is refused' ).not.toBe( 200 );
			expect( [ 302, 400, 403 ], 'anonymous is refused' ).toContain( res.status() );
		} finally {
			await anonymous.close();
		}

		const missing = await page.request.post( url, { form: { action }, maxRedirects: 0 } );
		expect( missing.status(), 'the administrator without a nonce is a 403' ).toBe( 403 );
		const wrong = await page.request.post( url, { form: { action, _wpnonce: 'wrong' }, maxRedirects: 0 } );
		expect( wrong.status(), 'the administrator with a wrong nonce is a 403' ).toBe( 403 );

		const login = `e2e_sub_${ Date.now() }`;
		const user = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password: 'subscriber-pass-1!', roles: [ 'subscriber' ] },
		} ) ) as { id: number };
		const subscriber = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const subPage = await subscriber.newPage();
			await submitLoginForm( subPage, login, 'subscriber-pass-1!' );
			const probe = await subPage.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.post( url, { form: { action, _wpnonce: nonce }, maxRedirects: 0 } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} finally {
			await subscriber.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );
	test( 'the clear route refuses anonymous users, subscribers and a missing nonce, and deletes nothing', async ( { page, browser, requestUtils } ) => {
		wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_small();'` );
		const url = '/?rest_route=/performant-private-analytics/v1/clear';
		flushHits(); // Hits buffered by earlier specs would otherwise flush between the two counts.
		const before = rowCounts();
		expect( before, 'the fixture is seeded' ).not.toBe( '0,0,0,0,' );
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			expect( ( await anonymous.request.post( url ) ).status(), 'anonymous is a 401' ).toBe( 401 );
		} finally {
			await anonymous.close();
		}
		expect( ( await page.request.post( url ) ).status(), 'the administrator without a nonce is a 401' ).toBe( 401 );
		await asSubscriber( browser, requestUtils, async ( subPage ) => {
			const probe = await subPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.post( url, { headers: { 'X-WP-Nonce': nonce } } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} );
		expect( rowCounts(), 'the refused requests delete nothing' ).toBe( before );
	} );

	test( 'the clear confirm action refuses anonymous users, subscribers and a bad nonce, and deletes nothing', async ( { page, browser, requestUtils } ) => {
		wpCli( `eval 'require_once WP_PLUGIN_DIR . "/performant-private-analytics/tests/fixtures/AnalyticsFixture.php"; Performant\\PrivateAnalytics\\Tests\\Fixtures\\AnalyticsFixture::seed_small();'` );
		const url = '/wp-admin/admin-post.php';
		const action = 'perfanalytics_clear_confirm';
		flushHits(); // Hits buffered by earlier specs would otherwise flush between the two counts.
		const before = rowCounts();
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const res = await anonymous.request.post( url, { form: { action, confirmed: '1', _wpnonce: 'x' }, maxRedirects: 0 } );
			expect( [ 302, 400, 403 ], 'anonymous is refused' ).toContain( res.status() );
		} finally {
			await anonymous.close();
		}
		const missing = await page.request.post( url, { form: { action, confirmed: '1' }, maxRedirects: 0 } );
		expect( missing.status(), 'the administrator without a nonce is a 403' ).toBe( 403 );
		const wrong = await page.request.post( url, { form: { action, confirmed: '1', _wpnonce: 'wrong' }, maxRedirects: 0 } );
		expect( wrong.status(), 'the administrator with a wrong nonce is a 403' ).toBe( 403 );
		await asSubscriber( browser, requestUtils, async ( subPage ) => {
			const probe = await subPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfanalytics_clear' );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.post( url, { form: { action, confirmed: '1', _wpnonce: nonce }, maxRedirects: 0 } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} );
		expect( rowCounts(), 'the refused requests delete nothing' ).toBe( before );
	} );

	test( 'the settings route refuses anonymous users, subscribers and a missing nonce, and changes nothing', async ( { page, browser, requestUtils } ) => {
		const url = '/?rest_route=/performant-private-analytics/v1/settings';
		const data = { retention_months: 7, count_logged_in: true, keep_data: true };
		const before = wpCli( 'option get perfanalytics_retention_months' ).trim();
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			expect( ( await anonymous.request.post( url, { data } ) ).status(), 'anonymous is a 401' ).toBe( 401 );
		} finally {
			await anonymous.close();
		}
		expect( ( await page.request.post( url, { data } ) ).status(), 'the administrator without a nonce is a 401' ).toBe( 401 );
		await asSubscriber( browser, requestUtils, async ( subPage ) => {
			const probe = await subPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.post( url, { data, headers: { 'X-WP-Nonce': nonce } } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} );
		expect( wpCli( 'option get perfanalytics_retention_months' ).trim(), 'nothing changed' ).toBe( before );
	} );

	test( 'the save settings action refuses anonymous users, subscribers and a bad nonce, and changes nothing', async ( { page, browser, requestUtils } ) => {
		const url = '/wp-admin/admin-post.php';
		const action = 'perfanalytics_save_settings';
		const form = { action, retention_months: '7', keep_data: '1' };
		const before = wpCli( 'option get perfanalytics_retention_months' ).trim();
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const res = await anonymous.request.post( url, { form: { ...form, _wpnonce: 'x' }, maxRedirects: 0 } );
			expect( [ 302, 400, 403 ], 'anonymous is refused' ).toContain( res.status() );
		} finally {
			await anonymous.close();
		}
		expect( ( await page.request.post( url, { form, maxRedirects: 0 } ) ).status(), 'no nonce is a 403' ).toBe( 403 );
		expect( ( await page.request.post( url, { form: { ...form, _wpnonce: 'wrong' }, maxRedirects: 0 } ) ).status(), 'a wrong nonce is a 403' ).toBe( 403 );
		await asSubscriber( browser, requestUtils, async ( subPage ) => {
			const probe = await subPage.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			const refused = await subPage.request.post( url, { form: { ...form, _wpnonce: nonce }, maxRedirects: 0 } );
			expect( refused.status(), 'a subscriber with a valid nonce is a 403' ).toBe( 403 );
		} );
		expect( wpCli( 'option get perfanalytics_retention_months' ).trim(), 'nothing changed' ).toBe( before );
	} );
} );
