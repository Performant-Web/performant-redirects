import path from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

/*
 * Accuracy: a number or date on a screen is checked against its source (P5, P6; SPEC §12).
 * Every expected value comes from the seed or a WP-CLI / SQL read in the same run, never a fixed total.
 *
 * Out of scope, and why:
 * - "Clearing the log: N addresses left": a moving number.
 * - The privacy text's "30 days by default": PrivacyTest checks it against the setting's default.
 * - The skipped address-change line: AddressWatcherTest.
 * - The Companions line: CompanionsTest.
 */

const TAG = 'acc-e2e';
const PAGE = 'page=performant-redirects';
const FILL = `/${ TAG }-fill-`;

// Run a PHP snippet on the site under test and return what it printed. Sent as base64, so quoting never matters.
const php = ( code: string ) =>
	testsCli( `wp eval "$(printf %s ${ Buffer.from( code ).toString( 'base64' ) } | base64 -d)"` ).trim();
const sql = ( query: string ) =>
	php( `global $wpdb; echo $wpdb->get_var( "${ query.replace( /\$T/g, '{$wpdb->prefix}perfredir_rules' ).replace( /\$L/g, '{$wpdb->prefix}perfredir_log' ) }" );` );
const ruleCount = () => Number( wpCli( 'performant-redirects list --format=count' ).trim() );
const logCount = () => Number( sql( 'SELECT COUNT(*) FROM $L' ) );
const fmt = ( n: number ) => n.toLocaleString( 'en-US' );
const ruleCap = () => Number( php( 'echo Performant\\Redirects\\RuleStore::cap();' ) );

const rules: Record< string, string > = {
	[ `/${ TAG }-a` ]: `/${ TAG }-b`, // a -> b -> c is one chain; a and b both count as "in a chain".
	[ `/${ TAG }-b` ]: `/${ TAG }-c`,
	[ `/${ TAG }-d` ]: '/acc-target',
};
const logged = [ 1, 2, 3 ].map( ( n ) => `/${ TAG }-missing-${ n }` );

let countingWasOn = false;

const cleanup = () => {
	sql( `DELETE FROM $T WHERE source LIKE '/${ TAG }-%' OR source LIKE '/acc-imp-%'` );
	sql( `DELETE FROM $T WHERE source LIKE '${ FILL }%'` );
	sql( `DELETE FROM $L WHERE address LIKE '/${ TAG }-%'` );
};

test.describe( 'Screens show what their source says', () => {
	test.beforeAll( async ( { browser, request } ) => {
		cleanup();
		const page = await browser.newPage();
		await page.goto( `/wp-admin/tools.php?${ PAGE }&tab=settings` );
		const box = page.getByLabel( 'Count how often each rule is used' );
		countingWasOn = await box.isChecked();
		if ( ! countingWasOn ) {
			await box.check();
			await page.getByRole( 'button', { name: 'Save settings' } ).click();
			await expect( page.locator( '.notice-success' ) ).toBeVisible();
		}
		await page.close();

		for ( const [ source, target ] of Object.entries( rules ) ) {
			wpCli( `performant-redirects add ${ source } ${ target }` );
		}
		// Two uses of rule d; a and b stay unused.
		for ( let i = 0; i < 2; i++ ) {
			expect( ( await request.get( `/${ TAG }-d`, { maxRedirects: 0 } ) ).status() ).toBe( 301 );
		}
		for ( const missing of logged ) {
			expect( ( await request.get( missing, { maxRedirects: 0 } ) ).status() ).toBe( 404 );
		}
		await expect.poll( () => sql( `SELECT hits FROM $T WHERE source = '/${ TAG }-d'` ) ).toBe( '2' );
	} );

	test.afterAll( async ( { browser } ) => {
		cleanup();
		if ( ! countingWasOn ) {
			const page = await browser.newPage();
			await page.goto( `/wp-admin/tools.php?${ PAGE }&tab=settings` );
			await page.getByLabel( 'Count how often each rule is used' ).uncheck();
			await page.getByRole( 'button', { name: 'Save settings' } ).click();
			await page.close();
		}
	} );

	test( 'rule count, Used, Last used and the Never used view', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', PAGE );
		const total = ruleCount();
		await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( total === 1 ? '1 item' : `${ fmt( total ) } items` );

		const row = page.locator( 'tbody tr', { hasText: `/${ TAG }-d` } );
		const hits = sql( `SELECT hits FROM $T WHERE source = '/${ TAG }-d'` );
		await expect( row.locator( 'td.column-hits' ) ).toHaveText( new RegExp( `^\\s*${ hits }\\s*$` ) );
		// The stored last_hit is UTC; the screen shows it in the site's time zone, in the site's formats.
		const expected = php(
			`global $wpdb; $v = $wpdb->get_var( "SELECT last_hit FROM {$wpdb->prefix}perfredir_rules WHERE source = \\"/${ TAG }-d\\"" ); echo mysql2date( get_option( "date_format" ) . " " . get_option( "time_format" ), get_date_from_gmt( $v ) );`
		);
		await expect( row.locator( 'td.column-last_hit' ) ).toHaveText( expected );
		await expect( page.locator( 'tbody tr', { hasText: `/${ TAG }-a` } ).locator( 'td.column-last_hit' ) ).toHaveText( 'Never' );

		await page.getByRole( 'link', { name: 'Never used' } ).click();
		const never = Number( sql( 'SELECT COUNT(*) FROM $T WHERE last_hit IS NULL' ) );
		await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( never === 1 ? '1 item' : `${ fmt( never ) } items` );
		await expect( page.locator( 'tbody tr', { hasText: `/${ TAG }-d` } ) ).toHaveCount( 0 );
		await expect( page.locator( 'tbody tr', { hasText: `/${ TAG }-a` } ) ).toHaveCount( 1 );
	} );

	test( 'diagnostics: rules, log rows, chains and ignore list', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', `${ PAGE }&tab=settings` );
		// The log's row count is stored, and refreshed by the prune, a delete or Clear log, not on each 404
		// (no extra query on a visitor request, SPEC §7). Run the prune, as WP-Cron would, before reading it.
		wpCli( 'performant-redirects prune' );
		await admin.visitAdminPage( 'tools.php', `${ PAGE }&tab=settings` );
		const text = await page.locator( '#perfredir-diagnostics' ).inputValue();
		const line = ( label: string ) => text.split( '\n' ).find( ( l ) => l.startsWith( `${ label }: ` ) )?.slice( label.length + 2 );

		expect( line( 'Rules' ) ).toBe( `${ ruleCount() } of ${ ruleCap() }` );
		expect( line( '404 log' ) ).toBe( `${ fmt( logCount() ) } of ${ fmt( Number( php( 'echo Performant\\Redirects\\NotFoundLog::MAX_ROWS;' ) ) ) }` );

		// A rule is in a chain when its target is another rule's source.
		const all = wpCli( 'performant-redirects list --format=csv' ).trim().split( '\n' ).slice( 1 ).map( ( l ) => l.split( ',' ).slice( 1, 3 ) ); // id,source,target,kind,match
		const sources = new Set( all.map( ( [ s ] ) => s ) );
		expect( line( 'Rules in a chain' ) ).toBe( String( all.filter( ( [ , t ] ) => sources.has( t ) ).length ) );

		const ignored = php( '$s = Performant\\Redirects\\NotFoundLog::settings(); echo count( (array) $s[ "ignored_extensions" ] ) + count( (array) $s[ "ignored_paths" ] );' );
		expect( line( 'Ignore list items' ) ).toBe( ignored );
	} );

	test( 'log: deleted-addresses message matches the table', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', `${ PAGE }&tab=log` );
		const before = logCount();
		for ( const address of logged ) {
			await page.locator( 'tbody tr', { hasText: address } ).locator( 'input[type=checkbox]' ).check();
		}
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'delete' );
		await page.locator( '#doaction' ).click();
		const removed = before - logCount();
		expect( removed ).toBe( logged.length );
		await expect( page.locator( '.notice-success' ) ).toContainText( `${ fmt( removed ) } addresses deleted from the log.` );
	} );

	test( 'import: check and done counts match the file and the rules table', async ( { admin, page } ) => {
		const file = path.join( __dirname, 'fixtures/accuracy.csv' );
		const rows = ( await import( 'node:fs' ) ).readFileSync( file, 'utf8' ).trim().split( '\n' ).slice( 1 );
		const valid = rows.filter( ( r ) => r.split( ',' )[ 0 ] !== '' ).length;
		const before = ruleCount();

		await admin.visitAdminPage( 'tools.php', `${ PAGE }&tab=tools` );
		await page.setInputFiles( '#perfredir-file', file );
		await page.getByRole( 'button', { name: 'Check file' } ).click();
		await expect( page.locator( '#perfredir-report' ) ).toContainText( `${ valid } rows can be imported.` );
		await page.getByRole( 'button', { name: `Import ${ valid } valid rows` } ).click();
		await expect( page.locator( '#perfredir-progress' ) ).toContainText( /Done\. Imported: \d+\. Skipped: \d+\./ );
		// The file's invalid row was held back by the check, so "Skipped" counts only rows refused while saving.
		const added = ruleCount() - before;
		expect( added ).toBe( valid );
		await expect( page.locator( '#perfredir-progress' ) ).toHaveText( `Done. Imported: ${ added }. Skipped: ${ valid - added }.` );
	} );

	test( 'the redirect limit named on screen is the limit in force', async ( { admin, page } ) => {
		const cap = ruleCap();
		const room = cap - ruleCount();
		php( `global $wpdb; $t = $wpdb->prefix . "perfredir_rules"; for ( $i = 0; $i < ${ room }; $i += 1000 ) { $v = array(); for ( $j = $i; $j < min( ${ room }, $i + 1000 ); $j++ ) { $s = "${ FILL }" . $j; $v[] = $wpdb->prepare( "(%s,%s,%s,%s,301,%s)", sha1( $s ), $s, "exact", "/x", gmdate( "Y-m-d H:i:s" ) ); } $wpdb->query( "INSERT INTO $t (lookup_key,source,\`match\`,target,kind,created) VALUES " . implode( ",", $v ) ); }` );
		expect( ruleCount() ).toBe( cap );

		await admin.visitAdminPage( 'tools.php', PAGE );
		await page.getByLabel( 'Source' ).fill( `/${ TAG }-over` );
		await page.getByLabel( 'Target' ).fill( '/acc-target' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-error' ) ).toContainText( `You have ${ fmt( cap ) } redirects` );
		await admin.visitAdminPage( 'tools.php', `${ PAGE }&tab=settings` );
		expect( await page.locator( '#perfredir-diagnostics' ).inputValue() ).toContain( `Rules: ${ cap } of ${ cap }` );
	} );
} );
