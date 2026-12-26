import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( 'Pre-filled add address', () => {
	test( 'opens with both fields filled, and Save adds the rule', async ( { admin, page } ) => {
		const from = `/from-other-${ Date.now() }`;
		await admin.visitAdminPage( 'tools.php', `page=performant-redirects&add_source=${ from }&add_target=/to-other` );
		await expect( page.getByLabel( 'Source' ) ).toHaveValue( from );
		await expect( page.getByLabel( 'Target' ) ).toHaveValue( '/to-other' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await expect( page.locator( 'tbody tr', { hasText: from } ) ).toContainText( '/to-other' );
	} );
} );
