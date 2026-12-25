import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The Settings tab's main flow (SPEC F7): change the trigger and the shared name, save, see both after a
// reload; a start date more than 30 days back is refused and not saved.
const TAB = `${ OUR_SCREEN }&tab=settings`;

function reset(): void {
	wpCli( 'option delete perfacct_settings perfacct_keep_data' );
}

function daysAgo( days: number ): string {
	return new Date( Date.now() - days * 86400000 ).toISOString().slice( 0, 10 );
}

test.describe( 'Settings tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		reset();
	} );

	test.afterAll( reset );

	test( 'saves the trigger and the shared name, and refuses an old start date', async ( { page } ) => {
		await page.goto( TAB );
		await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
		await page.getByLabel( 'Send orders when they reach' ).selectOption( 'processing' );
		await page.locator( '#perfacct-shared-name' ).fill( 'Shop sales' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page.goto( TAB );
		await expect( page.getByLabel( 'Send orders when they reach' ) ).toHaveValue( 'processing' );
		await expect( page.locator( '#perfacct-shared-name' ) ).toHaveValue( 'Shop sales' );

		await page.locator( '#perfacct-start' ).fill( daysAgo( 40 ) );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.getByText( 'The start date can go back at most 30 days.' ) ).toBeVisible();
		await page.goto( TAB );
		await expect( page.locator( '#perfacct-start' ) ).toHaveValue( '' );
	} );

	test( 'shows the Copy diagnostics box and says Copied.', async ( { page, context } ) => {
		await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
		await page.goto( TAB );
		await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
		await expect( page.getByRole( 'heading', { name: 'Copy diagnostics' } ) ).toBeVisible();
		await expect( page.getByLabel( 'Diagnostics' ) ).toHaveValue( /Plugin version: / );
		await page.getByRole( 'button', { name: 'Copy', exact: true } ).click();
		await expect( page.getByText( 'Copied.' ) ).toBeVisible();
	} );
} );
