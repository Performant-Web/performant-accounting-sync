import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { wpCli } from './utils/debug-log';
import { OUR_SCREEN, connectThroughLab, labRequests, setPluginStatus, startLab, stopLab } from './utils/main-flow';

// SPEC §12 fresh-install.spec (P1; Must never 3 and 9): from a fresh install, through activation, connecting
// and mapping, nothing asks for an account, key, email or card of ours, no create call reaches Xero, and the
// only hosts the site contacts for us are Xero's two.
const ORDERS = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/mapping-orders.php';
const TABS = [ 'reconciliation', 'mapping', 'connection', 'settings' ];
const XERO_HOSTS = [ 'identity.xero.com', 'api.xero.com' ];
const ASKS = /licen[cs]e key|api key|create an account|sign up|register|log in to (our|performant)|your email|email address|credit card|card number|upgrade to pro/i;

const isXero = ( host: string ): boolean => host === 'xero.com' || host.endsWith( '.xero.com' );

/** Our screen's text, without notices other plugins put into it. */
async function ourText( page: Page ): Promise< string > {
	return page.locator( '.wrap.perfacct' ).evaluate( ( wrap ) => {
		const copy = wrap.cloneNode( true ) as HTMLElement;
		copy.querySelectorAll( '.notice:not(.inline), .updated, .update-nag' ).forEach( ( el ) => el.remove() );
		return copy.innerText;
	} );
}

async function visitTabs( page: Page ): Promise< void > {
	for ( const tab of TABS ) {
		const response = await page.goto( `${ OUR_SCREEN }&tab=${ tab }` );
		expect( response?.status(), `the ${ tab } tab loads` ).toBe( 200 );
		expect( await ourText( page ), `the ${ tab } tab asks for nothing of ours` ).not.toMatch( ASKS );
	}
}

test.describe( 'Fresh install', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		// A fresh install: deactivate, remove everything of ours (uninstall, keeping the folder), then activate.
		await setPluginStatus( requestUtils, 'inactive' );
		wpCli( 'plugin uninstall performant-accounting-sync-for-woocommerce --skip-delete' );
		wpCli( 'transient delete --all' );
		await setPluginStatus( requestUtils, 'active' );
		// The lab uses the plugin's classes, so it goes in only once the plugin is active.
		startLab();
		wpCli( 'action-scheduler migrate' );
		wpCli( `eval-file ${ ORDERS } make` );
	} );

	test.afterAll( () => {
		stopLab();
		wpCli( `eval-file ${ ORDERS } clean` );
		wpCli( 'option delete perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_settings' );
		wpCli( `eval 'as_unschedule_all_actions( "", array(), "perfacct" );'` );
	} );

	test( 'activating, connecting and mapping ask for nothing and create nothing', async ( { page } ) => {
		await visitTabs( page );
		expect( labRequests().filter( ( r ) => isXero( r.host ) ), 'activation sends nothing to Xero' ).toEqual( [] );

		await connectThroughLab( page );

		await page.goto( `${ OUR_SCREEN }&tab=mapping` );
		await expect( page.getByText( /^Scanned \d+ of \d+ orders/ ) ).toBeVisible();
		// No visitor's WP-Cron here: run the scan's actions as Action Scheduler's runner would (see preview.spec).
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
		await expect( page.locator( '[data-perfacct-ready]' ) ).toBeAttached();
		await page.getByLabel( 'Product lines' ).selectOption( '200' );
		await page.getByLabel( 'Shipping lines' ).selectOption( '260' );
		await page.getByLabel( 'Fee lines' ).selectOption( '400' );
		await page.getByLabel( /E2E HST/ ).selectOption( 'OUTPUT' );
		await page.getByLabel( /^Lines with no tax/ ).selectOption( 'NONE' );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByText( 'Mapping saved.' ) ).toBeVisible();
		// Whatever Connect and the mapping scheduled (the kicked sync included) runs now, with syncing still off.
		wpCli( 'action-scheduler run --group=perfacct' );

		await visitTabs( page );

		const requests = labRequests();
		const ours = requests.filter( ( r ) => isXero( r.host ) );
		expect( ours.length, 'connecting and mapping did talk to the lab' ).toBeGreaterThan( 0 );
		expect( [ ...new Set( ours.map( ( r ) => r.host ) ) ].filter( ( h ) => ! XERO_HOSTS.includes( h ) ), 'only Xero\'s two hosts' ).toEqual( [] );
		const creates = ours.filter( ( r ) => r.method !== 'GET' && /\/(Invoices|CreditNotes|Contacts)\b/i.test( r.path ) );
		expect( creates, 'no create call before the owner switches syncing on and confirms' ).toEqual( [] );
	} );
} );
