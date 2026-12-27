import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. The second run ticks "keep data"
// (perfanalytics_keep_data = 1) first: then only the tables and the settings stay (SPEC §8 F9).
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-private-analytics/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-private-analytics --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with keep data ticked, uninstall leaves only the tables and settings', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );
		wpCli( 'option update perfanalytics_keep_data 1' );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-private-analytics --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		const prefix = testsCli( 'wp db prefix' ).trim();
		expect( leftovers(), 'only the kept tables and settings' ).toEqual(
			[
				'option:perfanalytics_count_logged_in',
				'option:perfanalytics_count_other',
				'option:perfanalytics_db_version',
				'option:perfanalytics_keep_data',
				'option:perfanalytics_retention_months',
				`table:${ prefix }perfanalytics_notfound_days`,
				`table:${ prefix }perfanalytics_page_days`,
				`table:${ prefix }perfanalytics_paths`,
				`table:${ prefix }perfanalytics_referrer_days`,
			].sort()
		);

		// Leave nothing for the runs after this one.
		wpCli( 'option update perfanalytics_keep_data 0' );
		wpCli( 'plugin uninstall performant-private-analytics --skip-delete' );
		expect( leftovers() ).toEqual( [] );
	} );
} );
