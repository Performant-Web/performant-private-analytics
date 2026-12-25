import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, runDueCron } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, SPEC §13): this plugin sends no mail. A test-only mu-plugin
// (tests/e2e/fixtures/mail-logger.php) stops and notes every wp_mail() call; none may come from our files,
// through activation, the main flow, saving the settings and the due cron events.
const OURS = 'plugins/performant-private-analytics/';

function mailFromUs(): string[] {
	const lines = testsCli( 'cat wp-content/perfanalytics-mail.jsonl 2>/dev/null || true' );
	return lines
		.split( '\n' )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => JSON.parse( line ) as { subject: string; callers: string[] } )
		.filter( ( mail ) => mail.callers.some( ( file ) => file.includes( OURS ) ) )
		.map( ( mail ) => mail.subject );
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		testsCli( 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-private-analytics/tests/e2e/fixtures/mail-logger.php wp-content/mu-plugins/perfanalytics-mail.php && rm -f wp-content/perfanalytics-mail.jsonl' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( 'rm -f wp-content/mu-plugins/perfanalytics-mail.php wp-content/perfanalytics-mail.jsonl' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'activation, the main flow, saving settings and cron send no mail from our files', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );
		await page.goto( '/wp-admin/index.php?page=performant-private-analytics&tab=settings' );
		await page.getByLabel( 'Keep data for' ).fill( '12' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		runDueCron();
		expect( mailFromUs(), 'mail sent from our files' ).toEqual( [] );
	} );
} );
