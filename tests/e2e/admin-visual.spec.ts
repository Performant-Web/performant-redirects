import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, testsCli } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// Visual suite, admin-visual (QUALITY §3, row 131): our four Tools → Redirects tabs, screenshotted
// left-to-right and right-to-left and compared with the baselines in admin-visual.spec.ts-snapshots/.
// The rows are fixed (three rules, two log rows, made with WP-CLI here) so the pixels do not depend on
// other specs. Dates are the only thing that changes run to run, so they are masked. Baselines are made
// by the visual-baselines workflow (update-baselines label), never by hand.
const PLUGIN_DIR = 'wp-content/plugins/performant-redirects';
const RTL_FIXTURE = `${ PLUGIN_DIR }/tests/e2e/fixtures/force-rtl.php`;
const RTL_MU = 'wp-content/mu-plugins/perfredir-force-rtl.php';
const SCREEN = '/wp-admin/tools.php?page=performant-redirects';
const TABS = [ 'rules', 'log', 'tools', 'settings' ];
const DIRECTIONS = [ 'ltr', 'rtl' ] as const;
// Created and last-seen dates change run to run, and "Last used" shows the time of the last hit; a textarea's resize grip and scroll area differed by a few pixels between renders.
const MASK = '.column-created, .column-first_seen, .column-last_seen, .column-last_used, textarea';

function setRtl( on: boolean ): void {
	testsCli(
		on
			? `mkdir -p wp-content/mu-plugins && cp ${ RTL_FIXTURE } ${ RTL_MU }`
			: `rm -f ${ RTL_MU }`
	);
}

test.describe( 'Admin screens, visual', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `wp performant-redirects add /visual-old-a /visual-new-a && wp performant-redirects add /visual-old-b /visual-new-b --kind=302 && wp performant-redirects add /visual-old-c --kind=410` );
		testsCli( `wp eval 'Performant\\Redirects\\NotFoundLog::record( "/visual-missing-a", "example.org" ); Performant\\Redirects\\NotFoundLog::record( "/visual-missing-a", null ); Performant\\Redirects\\NotFoundLog::record( "/visual-missing-b", null );'` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		setRtl( false );
		testsCli( 'wp performant-redirects delete --all --yes; wp performant-redirects log clear --yes || true' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	for ( const direction of DIRECTIONS ) {
		for ( const tab of TABS ) {
			test( `the ${ tab } tab, ${ direction } matches its baseline`, async ( { page } ) => {
				setRtl( direction === 'rtl' );
				clearDebugLog();
				const response = await page.goto( `${ SCREEN }&tab=${ tab }` );
				expect( response?.status(), 'our screen loads' ).toBe( 200 );
				if ( direction === 'rtl' ) {
					await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
				}
				await expect( page ).toHaveScreenshot( `${ tab }-${ direction }.png`, {
					fullPage: true,
					animations: 'disabled',
					mask: [ page.locator( MASK ) ],
				} );
			} );
		}
	}
} );
