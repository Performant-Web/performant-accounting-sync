import { expect, type Browser, type Page } from '@playwright/test';
import type { Admin, Editor, RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './login';
import { testsCli, wpCli } from './debug-log';

// The org pain suite's main flow (QUALITY §3): log in and edit a page in the block editor. The PR that
// adds the plugin's screen sets OUR_SCREEN to its path (WooCommerce → Accounting Sync, §9), and the flow opens it too.
export const PLUGIN = 'performant-accounting-sync-for-woocommerce/performant-accounting-sync-for-woocommerce';
export const OUR_SCREEN: string | null = '/wp-admin/admin.php?page=performant-accounting';

type Fixtures = { browser: Browser; page: Page; admin: Admin; editor: Editor; requestUtils: RequestUtils };

export async function setPluginStatus( requestUtils: RequestUtils, status: 'active' | 'inactive' ): Promise< void > {
	await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status } } );
}

/** Log in through wp-login.php in a fresh browser context, as the tests' administrator. */
async function logIn( browser: Browser ): Promise< void > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	await submitLoginForm( page, process.env.WP_USERNAME ?? 'admin', process.env.WP_PASSWORD ?? 'password' );
	await expect( page.locator( '#wpadminbar' ) ).toBeAttached();
	await context.close();
}

async function editPage( { page, admin, editor, requestUtils }: Fixtures, title: string ): Promise< void > {
	const created = await requestUtils.createPage( { title: 'Main flow page', content: 'Main flow.', status: 'publish' } );
	await admin.editPost( created.id );
	await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).click();
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( title );
	await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
	await expect( page.locator( '.components-snackbar', { hasText: 'Page updated.' } ) ).toBeVisible();
}

/** The main flow. With the plugin inactive, or before it has a screen, there is none of ours to open. */
export async function mainFlow( fixtures: Fixtures, ourScreen = true ): Promise< void > {
	await logIn( fixtures.browser );
	await editPage( fixtures, `Main flow page ${ Date.now() }` );
	if ( ourScreen && OUR_SCREEN ) {
		const response = await fixtures.page.goto( OUR_SCREEN );
		expect( response?.status(), 'our screen loads' ).toBe( 200 );
	}
}

// The Xero lab (tests/e2e/fixtures/xero-lab.php, SPEC §12), for the specs that connect through it.
const LAB = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/xero-lab.php';
const LAB_FILES = 'wp-content/perfacct-lab.json wp-content/perfacct-lab-requests.jsonl';

export type LabRequest = { method: string; host: string; path: string };

/** Copy the lab into mu-plugins with an empty request log and one organisation. */
export function startLab(): void {
	testsCli( `mkdir -p wp-content/mu-plugins && cp ${ LAB } wp-content/mu-plugins/perfacct-xero-lab.php && rm -f ${ LAB_FILES } && echo '{"connections":"one"}' > wp-content/perfacct-lab.json` );
	wpCli( 'option delete perfacct_lab' );
}

export function stopLab(): void {
	testsCli( `rm -f wp-content/mu-plugins/perfacct-xero-lab.php ${ LAB_FILES }` );
	wpCli( 'option delete perfacct_lab' );
}

/** Every request the lab has seen, any host: it also logs (and refuses) WordPress's and WooCommerce's own. */
export function labRequests(): LabRequest[] {
	return testsCli( 'cat wp-content/perfacct-lab-requests.jsonl 2>/dev/null || true' )
		.split( '\n' )
		.filter( ( line ) => line.trim() !== '' )
		.map( ( line ) => JSON.parse( line ) as LabRequest );
}

/** Save the lab's credentials on the Connection tab and connect through the lab, as connect.spec does. */
export async function connectThroughLab( page: Page ): Promise< void > {
	await page.goto( `${ OUR_SCREEN }&tab=connection` );
	const uri = ( await page.locator( '[data-perfacct-redirect-uri]' ).textContent() ) ?? '';
	await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
	await page.getByLabel( 'Client id' ).fill( 'lab-client-id' );
	await page.getByLabel( 'Client secret' ).fill( 'lab-client-secret' );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.locator( '[data-perfacct-saved]' ) ).toHaveText( 'Saved' );
	// Xero's login page: send the browser straight back with the lab's code and the URL's state.
	await page.route( 'https://login.xero.com/**', async ( route ) => {
		const state = new URL( route.request().url() ).searchParams.get( 'state' ) ?? '';
		const back = `${ uri }&code=lab-code&state=${ encodeURIComponent( state ) }`;
		await route.fulfill( { status: 200, contentType: 'text/html', body: `<script>location.replace(${ JSON.stringify( back ) })</script>` } );
	} );
	await page.reload();
	await expect( page.locator( '.perfacct[data-perfacct-ready]' ) ).toBeAttached();
	await page.getByRole( 'button', { name: 'Connect to Xero' } ).click();
	await expect( page.locator( '[data-perfacct-connected]' ) ).toHaveText( 'Connected to Lab Store Ltd. Base currency: CAD.' );
}
