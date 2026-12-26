import path from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( 'Tools tab', () => {
	// Runs even when the test fails part way, so no imported row is left for later specs.
	test.afterEach( async ( { requestUtils } ) => {
		const { rules } = await requestUtils.rest( {
			method: 'GET',
			path: '/performant-redirects/v1/rules',
			params: { search: '-e2e' },
		} );
		for ( const rule of rules ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/performant-redirects/v1/rules/${ rule.id }`,
			} );
		}
	} );

	test( 'check a 3-row file with 1 bad row, import the 2 valid rows', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects&tab=tools' );
		await page.setInputFiles( '#perfredir-file', path.join( __dirname, 'fixtures/import-3-rows.csv' ) );
		await page.getByRole( 'button', { name: 'Check file' } ).click();
		await expect( page.locator( '#perfredir-report' ) ).toContainText( '2 rows can be imported.' );
		await expect( page.locator( '#perfredir-report tbody tr td' ).first() ).toHaveText( '4' );

		await page.getByRole( 'button', { name: 'Import 2 valid rows' } ).click();
		await expect( page.locator( '#perfredir-progress' ) ).toContainText( 'Imported: 2' );

		await admin.visitAdminPage( 'tools.php', 'page=performant-redirects' );
		for ( const source of [ '/imp-a-e2e', '/imp-b-e2e' ] ) {
			await expect( page.locator( 'tbody tr', { hasText: source } ) ).toBeVisible();
		}
	} );
} );
