import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Org pain suite, no-nags (QUALITY §3): right after activation, the
// core screens (and WooCommerce's settings, when it is active) carry nothing of ours: no element
// with our prefix (our notices carry data-perfacct-notice), no notice that mentions the plugin, and
// no admin-bar node of ours. Our notices belong on our own screen only.
const PLUGIN = 'performant-accounting-sync-for-woocommerce/performant-accounting-sync-for-woocommerce';
const SCREENS = [ 'index.php', 'edit.php', 'edit.php?post_type=page', 'plugins.php', 'options-general.php', 'upload.php', 'users.php' ];
const WOOCOMMERCE_SCREEN = 'admin.php?page=wc-settings';
const MENTIONS = /accounting sync|performant/i;

/** What of ours is on the current screen, one line each. */
async function oursOnScreen( page: Page ): Promise< string[] > {
	return page.evaluate( ( mentions ) => {
		const found: string[] = [];
		const describe = ( el: Element ) => `<${ el.tagName.toLowerCase() } id="${ el.id }" class="${ el.getAttribute( 'class' ) ?? '' }">`;
		for ( const el of Array.from( document.querySelectorAll( '[data-perfacct-notice], [id*="perfacct"], [class*="perfacct"]' ) ) ) {
			found.push( `element of ours: ${ describe( el ) }` );
		}
		// WordPress's own update notice in our Plugins row isn't ours.
		for ( const el of Array.from( document.querySelectorAll( '.notice, .updated, .error, .update-nag' ) ) ) {
			if ( ! el.closest( '.plugin-update-tr, #the-list' ) && new RegExp( mentions, 'i' ).test( el.textContent ?? '' ) ) {
				found.push( `notice mentioning us: ${ ( el.textContent ?? '' ).trim().slice( 0, 120 ) }` );
			}
		}
		// By node ID: the site's own name in the bar may well mention us.
		for ( const el of Array.from( document.querySelectorAll( '#wpadminbar li' ) ) ) {
			if ( /perfacct|performant/i.test( el.id ) ) {
				found.push( `admin-bar node of ours: #${ el.id }` );
			}
		}
		return found;
	}, MENTIONS.source );
}

test.describe( 'Org pain suite: no nags', () => {
	test( 'after activation, no notice or admin-bar node of ours outside our screen', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );

		const screens = [ ...SCREENS ];
		await page.goto( '/wp-admin/index.php' );
		if ( await page.locator( '#toplevel_page_woocommerce' ).count() ) {
			screens.push( WOOCOMMERCE_SCREEN );
		}

		const found: Record< string, string[] > = {};
		for ( const screen of screens ) {
			await page.goto( `/wp-admin/${ screen }`, { waitUntil: 'load' } );
			const ours = await oursOnScreen( page );
			if ( ours.length ) {
				found[ screen ] = ours;
			}
		}
		expect( found, 'nothing of ours on screens other than our own' ).toEqual( {} );
	} );
} );
