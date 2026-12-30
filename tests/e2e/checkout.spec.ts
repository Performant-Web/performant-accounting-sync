import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { outboundLogger, outboundRequests, wpCli } from './utils/debug-log';
import { connectThroughLab, setPluginStatus, startLab, stopLab } from './utils/main-flow';

// SPEC §11 Block checkout and F4's first criterion: an order placed by a shopper through the Checkout block, and one
// through the classic [woocommerce_checkout] shortcode, each give exactly one `waiting` record with its reference, and
// the checkout request makes no outbound request. Connected to the Xero lab and switched on, not confirmed: nothing is sent.
const SETUP = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/checkout-setup.php';
const OPTIONS = 'perfacct_credentials perfacct_tokens perfacct_state perfacct_cache perfacct_sync_on perfacct_settings perfacct_lab';

type Made = { product: number; block: number; classic: number };
type Row = { id: number; type: string; document: string; status: string };

function reset(): void {
	wpCli( `option delete ${ OPTIONS }` );
	wpCli( 'transient delete --all' );
	wpCli( `eval 'as_unschedule_all_actions( "", array(), "perfacct" );'` );
}

function records(): Row[] {
	const json = wpCli( 'performant-accounting list --format=json' ).trim();
	return json ? ( JSON.parse( json ) as Row[] ) : [];
}

/** The billing fields WooCommerce requires, as a logged-out shopper fills them. */
const SHOPPER = { first: 'Casey', last: 'Shopper', address: '1 Front Street', city: 'Toronto', postcode: 'M5J 2N1', phone: '4165550100', email: 'checkout-e2e@example.com' };

async function blockCheckout( page: Page ): Promise< void > {
	await page.getByLabel( 'Email address' ).fill( SHOPPER.email );
	await page.getByLabel( 'First name' ).fill( SHOPPER.first );
	await page.getByLabel( 'Last name' ).fill( SHOPPER.last );
	await page.getByLabel( 'Address', { exact: true } ).fill( SHOPPER.address );
	await page.getByLabel( 'City' ).fill( SHOPPER.city );
	await page.getByLabel( 'Postal code' ).fill( SHOPPER.postcode );
	const phone = page.getByLabel( /^Phone/ );
	if ( await phone.count() ) {
		await phone.fill( SHOPPER.phone );
	}
	await page.getByRole( 'button', { name: /place order/i } ).click();
}

async function classicCheckout( page: Page ): Promise< void > {
	await page.locator( '#billing_first_name' ).fill( SHOPPER.first );
	await page.locator( '#billing_last_name' ).fill( SHOPPER.last );
	await page.locator( '#billing_address_1' ).fill( SHOPPER.address );
	await page.locator( '#billing_city' ).fill( SHOPPER.city );
	await page.locator( '#billing_postcode' ).fill( SHOPPER.postcode );
	if ( await page.locator( '#billing_phone' ).count() ) {
		await page.locator( '#billing_phone' ).fill( SHOPPER.phone );
	}
	await page.locator( '#billing_email' ).fill( SHOPPER.email );
	// The order review reloads by AJAX after the address changes: wait for it before placing the order.
	await expect( page.locator( '.woocommerce-checkout-review-order-table.processing, .blockUI' ) ).toHaveCount( 0 );
	await page.locator( '#place_order' ).click();
}

/** Put the product in a fresh shopper's cart, check out on the page, and return the new order's id. */
async function placeOrder( browser: Browser, made: Made, pageId: number, fill: ( page: Page ) => Promise< void > ): Promise< number > {
	wpCli( `eval-file ${ SETUP } use ${ pageId }` );
	const shopper = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await shopper.newPage();
	await page.goto( `/?add-to-cart=${ made.product }` );
	await page.goto( `/?page_id=${ pageId }` );
	await fill( page );
	await page.waitForURL( /order-received[=/]\d+/, { timeout: 30_000 } );
	await expect( page.getByText( /Thank you\. Your order has been received\./ ) ).toBeVisible();
	const id = Number( /order-received[=/](\d+)/.exec( page.url() )?.[ 1 ] );
	await shopper.close();
	return id;
}

/** F4's first criterion for one order: exactly one `waiting` record, with its reference, and nothing sent off the site. */
function expectOneRecord( orderId: number ): void {
	const rows = records().filter( ( row ) => row.type === 'order' && String( row.document ) === String( orderId ) );
	expect( rows, `records for order ${ orderId }` ).toHaveLength( 1 );
	expect( rows[ 0 ].status ).toBe( 'waiting' );
	expect( wpCli( `eval-file ${ SETUP } reference ${ orderId }` ) ).toMatch( new RegExp( `-o${ orderId }\\]$` ) );
	const outbound = outboundRequests().filter( ( request ) => ! request.loopback );
	expect( outbound, 'outbound requests made during the checkout' ).toEqual( [] );
}

test.describe( 'Checkout: one record per order from either checkout', () => {
	let made: Made;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		reset();
		startLab();
		made = JSON.parse( wpCli( `eval-file ${ SETUP } make` ) ) as Made;
		outboundLogger( 'on' );
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
		wpCli( `eval-file ${ SETUP } clean` );
		stopLab();
		reset();
	} );

	test( 'the Checkout block and the classic shortcode each give one waiting record', async ( { browser, page } ) => {
		await connectThroughLab( page );
		// Connect kicks a sync, which would call the lab; this test is about recording only.
		wpCli( `eval 'as_unschedule_all_actions( "perfacct_sync", array(), "perfacct" );'` );
		wpCli( `eval-file ${ SETUP } on` );
		expect( records() ).toEqual( [] );

		outboundRequests();
		const blockOrder = await placeOrder( browser, made, made.block, blockCheckout );
		expectOneRecord( blockOrder );

		outboundRequests();
		const classicOrder = await placeOrder( browser, made, made.classic, classicCheckout );
		expectOneRecord( classicOrder );

		const rows = records();
		expect( rows ).toHaveLength( 2 );
		expect( rows.map( ( row ) => String( row.document ) ).sort() ).toEqual( [ String( blockOrder ), String( classicOrder ) ].sort() );
	} );
} );
