import { expect, type Browser, type Page } from '@playwright/test';
import type { Admin, Editor, RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './login';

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
