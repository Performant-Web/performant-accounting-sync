import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The Mapping and preview tab's main flow (SPEC F2, §12 preview.spec): scan two completed orders that use
// one tax rate, choose the accounts and tax rates from the Xero lab's lists, Save, and see the choices kept.
// The preview issue extends this spec.
const TAB = `${ OUR_SCREEN }&tab=mapping`;
const PLUGIN_DIR = 'wp-content/plugins/performant-accounting-sync-for-woocommerce';
const LAB = `${ PLUGIN_DIR }/tests/e2e/fixtures/xero-lab.php`;
const ORDERS = `${ PLUGIN_DIR }/tests/e2e/fixtures/mapping-orders.php`;
const LAB_FILES = 'wp-content/perfacct-lab.json wp-content/perfacct-lab-requests.jsonl';
const OPTIONS = 'perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_settings perfacct_lab';

function reset(): void {
	wpCli( `option delete ${ OPTIONS }` );
	wpCli( 'transient delete --all' );
	// Actions an earlier spec or run left pending (a sync kicked by its Connect) must not run during this one.
	wpCli( `eval 'as_unschedule_all_actions( "", array(), "perfacct" );'` );
}

test.describe( 'Mapping and preview tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ LAB } wp-content/mu-plugins/perfacct-xero-lab.php && rm -f ${ LAB_FILES } && echo '{"connections":"one"}' > wp-content/perfacct-lab.json` );
		reset();
		// On a fresh site Action Scheduler may not have finished moving its old post-based actions to its tables
		// (#96). Until it does, its store is the hybrid one, and `run --group=perfacct` asks the old post store,
		// which has no perfacct group and throws "does not exist" while our pending action waits in the tables.
		// Finish the move now, as its runner would later; once done the command is gone and this is a no-op.
		wpCli( 'action-scheduler migrate' );
		wpCli( `eval-file ${ ORDERS } make` );
	} );

	test.afterAll( () => {
		wpCli( `eval-file ${ ORDERS } clean` );
		testsCli( `rm -f wp-content/mu-plugins/perfacct-xero-lab.php ${ LAB_FILES }` );
		reset();
	} );

	test( 'scans, maps and saves', async ( { page } ) => {
		await page.goto( TAB );
		await expect( page.getByText( 'Connect your Xero app on the Connection tab first.' ) ).toBeVisible();

		// Connect through the lab, as connect.spec does.
		await page.goto( `${ OUR_SCREEN }&tab=connection` );
		const uri = ( await page.locator( '[data-perfacct-redirect-uri]' ).textContent() ) ?? '';
		await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
		await page.getByLabel( 'Client id' ).fill( 'lab-client-id' );
		await page.getByLabel( 'Client secret' ).fill( 'lab-client-secret' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '[data-perfacct-saved]' ) ).toHaveText( 'Saved' );
		await page.route( 'https://login.xero.com/**', async ( route ) => {
			const state = new URL( route.request().url() ).searchParams.get( 'state' ) ?? '';
			const back = `${ uri }&code=lab-code&state=${ encodeURIComponent( state ) }`;
			await route.fulfill( { status: 200, contentType: 'text/html', body: `<script>location.replace(${ JSON.stringify( back ) })</script>` } );
		} );
		await page.reload();
		await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
		await page.getByRole( 'button', { name: 'Connect to Xero' } ).click();
		await expect( page.locator( '[data-perfacct-connected]' ) ).toBeVisible();
		// Connect kicks a sync for 60 s later, and the admin pages' async runner would run it mid-test and call
		// the lab. The checks below are about the scan and the preview only, so take it out.
		wpCli( `eval 'as_unschedule_all_actions( "perfacct_sync", array(), "perfacct" );'` );

		// Opening the tab starts the scan; the tab reloads itself when it ends.
		await page.goto( TAB );
		await expect( page.getByText( /^Scanned \d+ of \d+ orders/ ) ).toBeVisible();
		// No visitor's WP-Cron here: run the scan's actions as Action Scheduler's runner would.
		// An async runner may hold the action when we ask, so ask again until the list appears.
		await expect
			.poll(
				async () => {
					wpCli( 'action-scheduler run --group=perfacct' );
					await page.reload();
					return page.getByLabel( /^\d+: E2E HST/ ).count();
				},
				{ timeout: 45_000 }
			)
			.toBe( 1 );
		await expect( page.getByText( /^Last scanned / ) ).toBeVisible();
		await expect( page.locator( '[data-perfacct-ready]' ) ).toBeAttached();

		await page.getByLabel( 'Product lines' ).selectOption( '200' );
		await page.getByLabel( 'Shipping lines' ).selectOption( '260' );
		await page.getByLabel( 'Fee lines' ).selectOption( '400' );
		await page.getByLabel( /E2E HST/ ).selectOption( 'OUTPUT' );
		await page.getByLabel( /^Lines with no tax/ ).selectOption( 'NONE' );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByText( 'Mapping saved.' ) ).toBeVisible();

		await page.goto( TAB );
		await expect( page.getByLabel( 'Product lines' ) ).toHaveValue( '200' );
		await expect( page.getByLabel( 'Shipping lines' ) ).toHaveValue( '260' );
		await expect( page.getByLabel( 'Fee lines' ) ).toHaveValue( '400' );
		await expect( page.getByLabel( /E2E HST/ ) ).toHaveValue( 'OUTPUT' );
		await expect( page.getByLabel( /^Lines with no tax/ ) ).toHaveValue( 'NONE' );

		// The preview of the newest completed order: no outbound request, then switch on and confirm.
		const logged = () => testsCli( 'cat wp-content/perfacct-lab-requests.jsonl 2>/dev/null | wc -l' ).trim();
		const before = logged();
		// The newest completed order may belong to another spec: preview ours by its ID.
		const made = JSON.parse( wpCli( 'option get perfacct_e2e_orders --format=json' ) ) as { orders: number[] };
		await page.goto( `${ TAB }&perfacct_order=${ made.orders[ 0 ] }` );
		await expect( page.locator( '[data-perfacct-preview]' ) ).toBeVisible();
		await expect( page.getByText( 'Would be:' ) ).toBeVisible();
		await expect( page.locator( '[data-perfacct-ready]' ) ).toBeAttached();
		expect( logged() ).toBe( before );

		await page.getByRole( 'button', { name: 'Switch syncing on' } ).click();
		await expect( page.getByRole( 'button', { name: 'Switch syncing off' } ) ).toBeVisible();
		// Switching on reloads the tab: wait for its buttons to work before the next click.
		await expect( page.locator( '[data-perfacct-ready]' ) ).toBeAttached();
		await page.getByRole( 'button', { name: 'Looks right, confirm' } ).click();
		await expect( page.getByText( 'Confirmed. Sending is allowed while syncing is on.' ) ).toBeVisible();
		await page.reload();
		await expect( page.getByText( 'Confirmed. Sending is allowed while syncing is on.' ) ).toBeVisible();
	} );
} );
