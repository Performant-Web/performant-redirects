import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. A second run ticks "keep data".
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-redirects/tests/e2e/fixtures/leftovers.php' ) );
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
		expect( wpCli( 'plugin uninstall performant-redirects --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with keep data ticked, uninstall keeps the tables and settings and stops the events', async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( `option update perfredir_settings '{"keep_data":true}' --format=json` );
		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-redirects --skip-delete' ) ).toContain( 'Success' );

		const kept = leftovers();
		expect( kept.filter( ( item ) => item.startsWith( 'table:' ) ), 'both tables kept' ).toHaveLength( 2 );
		expect( kept, 'settings kept' ).toContain( 'option:perfredir_settings' );
		expect( kept.filter( ( item ) => item.startsWith( 'cron:' ) ), 'no event left' ).toEqual( [] );

		wpCli( `option update perfredir_settings '{"keep_data":false}' --format=json` );
		expect( wpCli( 'plugin uninstall performant-redirects --skip-delete' ) ).toContain( 'Success' );
		expect( leftovers(), 'nothing left once keep data is unticked' ).toEqual( [] );
	} );
} );
