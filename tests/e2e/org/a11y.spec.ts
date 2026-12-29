import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, a11y (QUALITY §3, SPEC §9): axe-core on each of our four Tools → Redirects tabs.
// Fails on serious or critical violations only. axe-core comes from the lockfile (a transitive
// dev dependency of @wordpress/scripts), so no package.json change is needed.
const SCREEN = '/wp-admin/tools.php?page=performant-redirects';
const TABS = [ 'rules', 'log', 'tools', 'settings' ];
const BLOCKING = [ 'serious', 'critical' ];
// WordPress core's admin bar and admin menu, drawn on every admin screen; not our markup to fix.
// A violation is dropped only for those elements, so the same rule still fails on our own markup.
const CORE_MARKUP = /#wp-admin-bar|#wpadminbar|#adminmenu|#collapse-button/;

// Each failing element, by selector and start of its markup, so a failure says where to look.
type Violation = { id: string; impact: string | null | undefined; help: string; where: string[] };

async function blockingViolations( page: Page ): Promise< Violation[] > {
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	const results = await page.evaluate( async () => {
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		const axe = ( window as any ).axe;
		return axe.run( document );
	} );
	return results.violations
		.filter( ( violation: { impact?: string | null } ) => BLOCKING.includes( violation.impact ?? '' ) )
		.map( ( violation: { id: string; impact?: string | null; help: string; nodes: { target: string[]; html: string }[] } ) => ( {
			id: violation.id,
			impact: violation.impact,
			help: violation.help,
			where: violation.nodes
				.filter( ( node ) => ! CORE_MARKUP.test( node.target.join( ' ' ) ) )
				.map( ( node ) => `${ node.target.join( ' ' ) } ${ node.html.slice( 0, 160 ) }` ),
		} ) )
		.filter( ( violation: { where: string[] } ) => violation.where.length > 0 );
}

test.describe( 'Org pain suite: accessibility of our screens', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'wp performant-redirects add /a11y-old /a11y-new' );
		testsCli( `wp eval 'Performant\\Redirects\\NotFoundLog::record( "/a11y-missing", null );'` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( 'wp performant-redirects delete --all --yes; wp performant-redirects log clear --yes || true' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	for ( const tab of TABS ) {
		test( `the ${ tab } tab has no serious or critical axe violations`, async ( { page } ) => {
			const response = await page.goto( `${ SCREEN }&tab=${ tab }` );
			expect( response?.status(), 'our screen loads' ).toBe( 200 );
			expect( await blockingViolations( page ), 'serious or critical axe violations' ).toEqual( [] );
		} );
	}
} );
