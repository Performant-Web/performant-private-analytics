import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog } from '../utils/debug-log';

// Org pain suite, textdomain (QUALITY §3): opening our screen causes no early text-domain loading notice,
// and the screen's heading is the translatable "Analytics".
test( 'our screen loads translations on time and has its heading', async ( { page } ) => {
	clearDebugLog();
	await page.goto( '/wp-admin/index.php?page=performant-private-analytics' );
	await expect( page.getByRole( 'heading', { level: 1, name: 'Analytics' } ) ).toBeVisible();
	expect( readDebugLog() ).not.toMatch( /_load_textdomain_just_in_time|performant-private-analytics.*translation loading/ );
} );
