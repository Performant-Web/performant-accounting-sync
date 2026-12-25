import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli, wpCli } from './utils/debug-log';
import { OUR_SCREEN, connectThroughLab, setPluginStatus, startLab, stopLab } from './utils/main-flow';

// SPEC §12 secrets.spec (Must never 8): with the lab's client secret and tokens saved, neither the secret nor
// any token is in our screen's HTML, the order box, the REST answers, the Copy diagnostics text or the event
// log; both options are gone after Disconnect, and after uninstall.
const PLUGIN_DIR = 'wp-content/plugins/performant-accounting-sync-for-woocommerce';
const ORDERS = `${ PLUGIN_DIR }/tests/e2e/fixtures/mapping-orders.php`;
const TABS = [ 'reconciliation', 'mapping', 'connection', 'settings' ];
// The lab's client secret, and every token it issues: lab-access-<n>, lab-refresh-<n> and the id token.
const SECRETS = /lab-client-secret|lab-access-\d+|lab-refresh-\d+|lab-id-token/;
const OPTIONS = 'perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_settings';

function stored( option: string ): boolean {
	return wpCli( `option get ${ option } --format=json` ).trim() !== '';
}

function leftovers(): string[] {
	return JSON.parse( testsCli( `wp eval-file ${ PLUGIN_DIR }/tests/e2e/fixtures/leftovers.php` ) );
}

async function noSecretIn( page: Page, path: string, what: string ): Promise< void > {
	const response = await page.goto( path );
	expect( response?.status(), `${ what } loads` ).toBe( 200 );
	expect( await page.content(), `${ what }: no secret or token` ).not.toMatch( SECRETS );
}

test.describe( 'Secrets', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		startLab();
		wpCli( `option delete ${ OPTIONS } perfacct_log` );
		wpCli( 'transient delete --all' );
		wpCli( `eval-file ${ ORDERS } make` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		// The lab first: with the plugin inactive it would stop every request.
		stopLab();
		await setPluginStatus( requestUtils, 'active' );
		wpCli( `eval-file ${ ORDERS } clean` );
		wpCli( `option delete ${ OPTIONS }` );
		wpCli( `eval 'as_unschedule_all_actions( "", array(), "perfacct" );'` );
	} );

	test( 'the secret and tokens are never shown, and are gone after disconnect and uninstall', async ( { page, requestUtils } ) => {
		await connectThroughLab( page );
		expect( stored( 'perfacct_credentials' ) && stored( 'perfacct_tokens' ), 'the secret and tokens are saved' ).toBe( true );

		for ( const tab of TABS ) {
			await noSecretIn( page, `${ OUR_SCREEN }&tab=${ tab }`, `the ${ tab } tab` );
		}

		const diagnostics = await page.getByLabel( 'Diagnostics' ).inputValue();
		expect( diagnostics ).toMatch( /Plugin version: / );
		expect( diagnostics, 'Copy diagnostics: no secret or token' ).not.toMatch( SECRETS );

		const made = JSON.parse( wpCli( 'option get perfacct_e2e_orders --format=json' ) ) as { orders: number[] };
		const edit = wpCli( `eval 'echo wp_make_link_relative( Automattic\\WooCommerce\\Utilities\\OrderUtil::get_order_admin_edit_url( ${ Number( made.orders[ 0 ] ) } ) );'` ).trim();
		await noSecretIn( page, edit, 'the order screen' );
		await expect( page.locator( '#perfacct-order' ), 'the order box is there' ).toBeVisible();

		for ( const path of [ '/performant-accounting/v1/status', '/performant-accounting/v1/records' ] ) {
			const answer = JSON.stringify( await requestUtils.rest( { method: 'GET', path } ) );
			expect( answer, `GET ${ path }: no secret or token` ).not.toMatch( SECRETS );
		}

		const log = wpCli( 'option get perfacct_log --format=json' );
		expect( log, 'the event log has the connection\'s rows' ).toContain( 'http' );
		expect( log, 'the event log: no secret or token' ).not.toMatch( SECRETS );

		await page.goto( `${ OUR_SCREEN }&tab=connection` );
		await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
		await page.evaluate( () => {
			window.confirm = () => true;
		} );
		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( page.locator( '.perfacct-header' ) ).toHaveText( 'Not connected. Connect your Xero app to start.' );
		expect( stored( 'perfacct_credentials' ), 'the secret is gone after Disconnect' ).toBe( false );
		expect( stored( 'perfacct_tokens' ), 'the tokens are gone after Disconnect' ).toBe( false );
		const after = wpCli( 'option get perfacct_log --format=json' );
		expect( after, 'the event log has the disconnect' ).toContain( 'disconnect' );
		expect( after, 'the event log after Disconnect: no secret or token' ).not.toMatch( SECRETS );

		// Connect again, then uninstall (keeping the folder, as lifecycle.spec does): both are gone again.
		await connectThroughLab( page );
		expect( stored( 'perfacct_credentials' ) && stored( 'perfacct_tokens' ), 'saved again' ).toBe( true );
		// The lab uses the plugin's classes: take it out before the plugin goes.
		stopLab();
		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-accounting-sync-for-woocommerce --skip-delete' ) ).toContain( 'Success' );
		const left = leftovers();
		expect( left, 'the secret is gone after uninstall' ).not.toContain( 'option:perfacct_credentials' );
		expect( left, 'the tokens are gone after uninstall' ).not.toContain( 'option:perfacct_tokens' );
	} );
} );
