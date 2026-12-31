import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( 'Rules tab', () => {
	test( 'add a redirect, see it, follow it, delete it', async ( { admin, page, request } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		await page.getByLabel( 'Source' ).fill( '/old-page' );
		await page.getByLabel( 'Target' ).fill( '/new-page' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );

		const row = page.locator( 'tbody tr', { hasText: '/old-page' } );
		await expect( row ).toContainText( '/new-page' );

		const response = await request.get( '/old-page', { maxRedirects: 0 } );
		expect( response.status() ).toBe( 301 );
		expect( response.headers().location ).toContain( '/new-page' );

		await row.hover();
		await row.getByRole( 'button', { name: 'Delete' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'deleted' );
		await expect( page.locator( 'tbody tr', { hasText: '/old-page' } ) ).toHaveCount( 0 );
	} );

	test( 'add a regular-expression redirect and see the Pattern tag', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		const source = `/old-${ Date.now() }/(.*)`;
		await page.getByLabel( 'Source' ).fill( source );
		await page.getByLabel( 'Target' ).fill( '/new/$1' );
		await page.getByLabel( 'Regular expression' ).check();
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await expect( page.locator( 'tbody tr', { hasText: source } ) ).toContainText( 'Pattern' );
	} );

	test( 'Reset counts zeroes every Used cell', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects&tab=settings' );
		await page.getByLabel( 'Count how often each rule is used' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		await page.getByLabel( 'Source' ).fill( `/count-me-${ Date.now() }` );
		await page.getByLabel( 'Target' ).fill( '/counted' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );

		page.on( 'dialog', ( dialog ) => dialog.accept() );
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'reset_counts' );
		// The script shows "Counts reset." and reloads at once, so wait for the reload.
		await Promise.all( [ page.waitForEvent( 'load' ), page.locator( '#doaction' ).click() ] );
		const cells = page.locator( 'td.column-hits' );
		const n = await cells.count();
		for ( let i = 0; i < n; i++ ) {
			await expect( cells.nth( i ) ).toHaveText( /^\s*0\s*$/ );
		}
	} );
} );
