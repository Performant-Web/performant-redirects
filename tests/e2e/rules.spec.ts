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
} );
