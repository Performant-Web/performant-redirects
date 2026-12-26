import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// A source path unique to this test and repeat, with no clock in it, so --repeat-each runs don't clash.
const sourcePrefix = () => {
	const info = test.info();
	return `/from-companions-${ info.testId }-${ info.repeatEachIndex }`;
};

test.describe( 'Pre-filled add address', () => {
	test.afterEach( async ( { admin, page } ) => {
		// Delete this test's own rules, so nothing is left for the next run.
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		const rows = page.locator( 'tbody tr', { hasText: sourcePrefix() } );
		while ( ( await rows.count() ) > 0 ) {
			await rows.first().hover();
			await rows.first().getByRole( 'button', { name: 'Delete' } ).click();
			await expect( page.locator( '.notice-success' ) ).toContainText( 'deleted' );
		}
	} );

	test( 'tools.php form: both fields filled, and Save adds the rule', async ( { admin, page } ) => {
		const from = `${ sourcePrefix() }-tools`;
		await admin.visitAdminPage( 'tools.php', `page=performant-redirects&add_source=${ from }&add_target=/to-other` );
		await expect( page.getByLabel( 'Source' ) ).toHaveValue( from );
		await expect( page.getByLabel( 'Target' ) ).toHaveValue( '/to-other' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await expect( page.locator( 'tbody tr', { hasText: from } ) ).toContainText( '/to-other' );
	} );

	test( 'admin.php form: both fields filled, and Save adds the rule', async ( { admin, page } ) => {
		const from = `${ sourcePrefix() }-admin`;
		await admin.visitAdminPage( 'admin.php', `page=performant-redirects&add_source=${ from }&add_target=/to-other` );
		await expect( page.getByLabel( 'Source' ) ).toHaveValue( from );
		await expect( page.getByLabel( 'Target' ) ).toHaveValue( '/to-other' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await expect( page.locator( 'tbody tr', { hasText: from } ) ).toContainText( '/to-other' );
	} );
} );
