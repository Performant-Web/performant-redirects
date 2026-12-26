import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( '404 log tab', () => {
	test( 'a missing address is logged, redirected from the log, and then answers 301', async ( { admin, page, request } ) => {
		const missing = `/perfredir-log-e2e-${ Date.now() }`;
		const first = await request.get( missing, { maxRedirects: 0 } );
		expect( first.status() ).toBe( 404 );

		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects&tab=log' );
		const row = page.locator( 'tbody tr', { hasText: missing } );
		await expect( row ).toBeVisible();

		await row.hover();
		await row.getByRole( 'link', { name: 'Redirect this' } ).click();
		await expect( page.getByLabel( 'Source' ) ).toHaveValue( missing );
		await page.getByLabel( 'Target' ).fill( '/log-e2e-target' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );

		const after = await request.get( missing, { maxRedirects: 0 } );
		expect( after.status() ).toBe( 301 );
		expect( after.headers().location ).toContain( '/log-e2e-target' );

		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects&tab=log' );
		await expect( page.locator( 'tbody tr', { hasText: missing } ) ).toHaveCount( 0 );

		// Leave no rule behind for the next run.
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		const rule = page.locator( 'tbody tr', { hasText: missing } );
		await rule.hover();
		await rule.getByRole( 'button', { name: 'Delete' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'deleted' );
	} );
} );
