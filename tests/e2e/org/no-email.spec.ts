import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3): the test-only mail recorder (fixtures/mail-recorder.php)
// notes every wp_mail() call and sends nothing. The main flow, a 404 (so the log has a row), Clear log, the CSV
// import and the daily prune make no call: SPEC names no email.
const LOG = 'wp-content/perfredir-mail.jsonl';
const CSV = 'wp-content/plugins/performant-redirects/tests/e2e/fixtures/import-3-rows.csv';

/** The wp_mail() calls the recorder has seen so far, as their callers; then emptied. */
function mailCalls(): string[][] {
	const lines = testsCli( `cat ${ LOG } 2>/dev/null || true; rm -f ${ LOG }` );
	return lines
		.split( '\n' )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => ( JSON.parse( line ) as { callers: string[] } ).callers );
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-redirects/tests/e2e/fixtures/mail-recorder.php wp-content/mu-plugins/perfredir-mail.php && rm -f ${ LOG }` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f wp-content/mu-plugins/perfredir-mail.php ${ LOG }` );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'the main flow, the 404 log, Clear log, import and the daily prune send no mail', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		// A front-end 404 leaves a row in the 404 log, so Clear log has something to clear.
		await page.goto( '/perfredir-no-email-probe-404/' );

		await page.goto( '/wp-admin/tools.php?page=performant-redirects&tab=log' );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Clear log' } ).click();
		for ( let step = 0; step < 5; step++ ) {
			runDueCron();
		}

		// The fixture has a row that fails the check, so the import exits non-zero; what it printed is enough here.
		wpCli( `performant-redirects import ${ CSV }` );
		testsCli( 'wp performant-redirects prune' );
		runDueCron();

		const calls = mailCalls();
		console.table( calls.map( ( callers ) => ( { callers: callers.join( ' < ' ) } ) ) );
		expect( calls, 'wp_mail() calls SPEC does not name' ).toEqual( [] );
	} );
} );
