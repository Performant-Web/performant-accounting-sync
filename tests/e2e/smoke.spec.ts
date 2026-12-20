import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

const SLUG = 'performant-accounting-sync-for-woocommerce';
// The plugin's file, as WordPress keys it. The Plugins screen's data-slug and the test utils' plugin map are
// both built from the plugin's name, and the name is not always the slug ("… for WooCommerce").
const PLUGIN = `${ SLUG }/${ SLUG }`;

test.describe( 'Smoke', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils
			.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } )
			.catch( () => {} );
		clearDebugLog();
	} );

	test( 'activates from the Plugins screen with a clean debug.log', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'plugins.php' );
		const row = page.locator( `tr[data-plugin="${ PLUGIN }.php"]` );
		await expect( row ).toBeVisible();

		await row.getByRole( 'link', { name: /^Activate/ } ).click();
		await expect( page.locator( `tr[data-plugin="${ PLUGIN }.php"].active` ) ).toBeVisible();

		// Load a few screens so anything we hook into runs at least once.
		for ( const screen of [ 'index.php', 'plugins.php', 'tools.php', 'options-general.php' ] ) {
			await admin.visitAdminPage( screen );
		}
		await page.goto( '/' );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
