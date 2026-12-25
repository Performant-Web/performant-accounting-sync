import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The Reconciliation tab's main flow (SPEC F5, §12 reconciliation.spec). The records are written by a fixture
// rather than sent through the Xero lab; the sending itself is covered by the SyncJob tests.
const FIXTURE = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/reconciliation-records.php';
const OPTIONS = 'perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_settings perfacct_lab';

function reset(): void {
	wpCli( `eval-file ${ FIXTURE } clean` );
	wpCli( `option delete ${ OPTIONS }` );
	wpCli( 'transient delete --all' );
}

test.describe( 'Reconciliation tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		reset();
	} );

	test.afterAll( () => reset() );

	test( 'opens first, shows the sent order, then what needs attention', async ( { page } ) => {
		wpCli( `eval-file ${ FIXTURE } make` );
		await page.goto( OUR_SCREEN );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Reconciliation' );
		await expect( page.locator( '[data-perfacct-line="11"]' ) ).toContainText( 'Sending to Lab Store Ltd as drafts. 1 in Xero, 0 waiting.' );
		const row = page.locator( '[data-perfacct-record]' );
		await expect( row ).toHaveCount( 1 );
		await expect( row ).toContainText( 'INV-0001' );
		await expect( row ).toContainText( 'In Xero (draft)' );

		wpCli( `eval-file ${ FIXTURE } fail` );
		await page.goto( OUR_SCREEN );
		await expect( page.locator( '[data-perfacct-line="8"]' ) ).toContainText( '1 need attention' );
		await page.locator( '[data-perfacct-attention] a', { hasText: 'Failed' } ).click();
		await expect( page.locator( '[data-perfacct-record]' ) ).toHaveCount( 1 );
		await expect( page.locator( '[data-perfacct-record]' ) ).toContainText( "Account code '999' is not a valid code" );

		// Retry puts the failed row back to waiting, in place, without the page navigating (F5 row actions).
		let navigations = 0;
		page.on( 'framenavigated', () => navigations++ );
		await page.locator( '[data-perfacct-record] button', { hasText: 'Retry' } ).click();
		await expect( page.locator( '[data-perfacct-record]', { hasText: '900002' } ) ).toContainText( 'Waiting' );
		expect( navigations ).toBe( 0 );
		// The header's links come from the same answer as the row, so the "Failed" link goes with the last failure.
		await expect( page.locator( '[data-perfacct-attention]' ) ).toHaveCount( 0 );
	} );
} );
