import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, textdomain (QUALITY §3, STANDARDS §1): in a non-English locale, loading our text domain
// too early (a __() call before init) logs a "_load_textdomain_just_in_time" notice that names
// performant-redirects; the spec fails on it. Our screen's heading is translated too. The dev image ships
// no language packs, so the spec writes a one-entry de_DE translation (fixtures/make-translation.php) and
// removes it, and the locale and the file afterwards.
const LOCALE = 'de_DE';
const MO = 'wp-content/languages/plugins/performant-redirects-de_DE.mo wp-content/languages/de_DE.mo';
const HEADING_DE = 'Weiterleitungen';

test.describe( 'Org pain suite: text domain', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'php wp-content/plugins/performant-redirects/tests/e2e/fixtures/make-translation.php' );
		wpCli( `option update WPLANG ${ LOCALE }` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		wpCli( 'option delete WPLANG' );
		testsCli( `rm -f ${ MO }` );
		await requestUtils.deleteAllPages();
	} );

	test( 'the main flow in de_DE logs no early text-domain notice and translates our heading', async ( { browser, page, admin, editor, requestUtils } ) => {
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		const heading = await page.locator( 'h1' ).first().textContent();
		expect( heading?.trim(), `our screen's heading (${ OUR_SCREEN }) in ${ LOCALE }` ).toBe( HEADING_DE );

		const early = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( 'performant-redirects' ) );
		expect( early, 'early text-domain notices naming performant-redirects (QUALITY §3)' ).toEqual( [] );
	} );
} );
