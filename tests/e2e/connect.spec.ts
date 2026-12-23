import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The screen's main flow (SPEC F1, §12 connect.spec): the Connection tab on a fresh install, saving the
// credentials, connecting through the Xero lab (one organisation) and disconnecting.
const TAB = `${ OUR_SCREEN }&tab=connection`;
const LAB = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/xero-lab.php';
const LAB_FILES = 'wp-content/perfacct-lab.json wp-content/perfacct-lab-requests.jsonl';
const OPTIONS = 'perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_lab';

function forgetConnection(): void {
	wpCli( `option delete ${ OPTIONS }` );
	wpCli( 'transient delete --all' );
}

/** The lab's request log, Xero's hosts only: the lab also logs WordPress's and WooCommerce's own calls. */
function xeroRequests(): string[] {
	return testsCli( 'cat wp-content/perfacct-lab-requests.jsonl 2>/dev/null || true' )
		.split( '\n' )
		.filter( ( line ) => line.trim() !== '' )
		.filter( ( line ) => /(^|\.)xero\.com$/.test( String( ( JSON.parse( line ) as { host?: string } ).host ?? '' ) ) );
}

/** Wait until admin.js has attached its handlers. */
async function ready( page: import( '@playwright/test' ).Page ): Promise< void > {
	await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
}

test.describe( 'Connection tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ LAB } wp-content/mu-plugins/perfacct-xero-lab.php && rm -f ${ LAB_FILES } && echo '{"connections":"one"}' > wp-content/perfacct-lab.json` );
		forgetConnection();
	} );

	test.afterAll( () => {
		testsCli( `rm -f wp-content/mu-plugins/perfacct-xero-lab.php ${ LAB_FILES }` );
		forgetConnection();
	} );

	test( 'connects to the lab organisation and disconnects', async ( { page } ) => {
		await page.goto( TAB );
		const header = page.locator( '.perfacct-header' );
		await expect( page.locator( '.perfacct-steps > li' ) ).toHaveCount( 5 );
		const uri = ( await page.locator( '[data-perfacct-redirect-uri]' ).textContent() ) ?? '';
		expect( uri ).toContain( 'admin.php?page=performant-accounting&perfacct_oauth=callback' );
		await expect( header ).toHaveText( 'Not connected. Connect your Xero app to start.' );
		expect( xeroRequests(), 'a fresh install has sent nothing to Xero' ).toEqual( [] );

		await ready( page );
		await page.getByLabel( 'Client id' ).fill( 'lab-client-id' );
		await page.getByLabel( 'Client secret' ).fill( 'lab-client-secret' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '[data-perfacct-saved]' ) ).toHaveText( 'Saved' );
		await page.reload();
		await expect( page.locator( '[data-perfacct-saved]' ) ).toHaveText( 'Saved' );
		expect( await page.content(), 'the secret is never in the page' ).not.toContain( 'lab-client-secret' );

		// Xero's login page: send the browser straight back with the lab's code and the URL's state.
		await page.route( 'https://login.xero.com/**', async ( route ) => {
			const state = new URL( route.request().url() ).searchParams.get( 'state' ) ?? '';
			const back = `${ uri }&code=lab-code&state=${ encodeURIComponent( state ) }`;
			await route.fulfill( { status: 200, contentType: 'text/html', body: `<script>location.replace(${ JSON.stringify( back ) })</script>` } );
		} );
		await ready( page );
		await page.getByRole( 'button', { name: 'Connect to Xero' } ).click();
		await expect( page ).toHaveURL( /tab=connection/ );
		await expect( page.locator( '[data-perfacct-connected]' ) ).toHaveText( 'Connected to Lab Store Ltd. Base currency: CAD.' );
		await expect( header ).toHaveText( 'Connected to Lab Store Ltd. Syncing is off: map, preview and switch it on.' );
		await expect( header ).toHaveClass( /perfacct-grey/ );
		expect( page.url(), 'the code is not left in the address bar' ).not.toContain( 'lab-code' );

		await ready( page );
		// The test utils' page fixture answers dialogs itself, so the confirmation is answered here, and its text kept.
		await page.evaluate( () => {
			window.confirm = ( message?: string ) => {
				( window as unknown as { perfacctAsked: string } ).perfacctAsked = String( message );
				return true;
			};
		} );
		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( header ).toHaveText( 'Not connected. Connect your Xero app to start.' );
		await expect( page.getByRole( 'button', { name: 'Connect to Xero' } ) ).toHaveCount( 0 );
	} );
} );
