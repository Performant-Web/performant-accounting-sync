import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Org pain suite, menus (QUALITY §3, SPEC §9): the admin menu with the plugin active differs
// from the menu without it by exactly the entries SPEC §9 declares, none until the plugin has its
// screen: the PR that adds it puts its entry in OURS. Entries are compared by link, so update counts and other badges in their labels don't matter.
const PLUGIN = 'performant-accounting-sync-for-woocommerce/performant-accounting-sync-for-woocommerce';

type Entry = { key: string; label: string };

const OURS: Entry[] = [ { key: 'admin.php?page=wc-admin → admin.php?page=performant-accounting', label: 'Accounting Sync' } ];

async function menuSnapshot( page: Page ): Promise< Entry[] > {
	await page.goto( '/wp-admin/index.php' );
	return page.locator( '#adminmenu' ).evaluate( ( menu ) => {
		const entries: { key: string; label: string }[] = [];
		const text = ( el: Element ) => ( el.childNodes[ 0 ]?.textContent ?? el.textContent ?? '' ).trim();
		for ( const top of Array.from( menu.querySelectorAll( ':scope > li.menu-top' ) ) ) {
			const link = top.querySelector( ':scope > a' );
			const parent = link?.getAttribute( 'href' ) ?? '';
			entries.push( { key: parent, label: link?.querySelector( '.wp-menu-name' )?.textContent?.trim() ?? '' } );
			for ( const sub of Array.from( top.querySelectorAll( '.wp-submenu a' ) ) ) {
				entries.push( { key: `${ parent } → ${ sub.getAttribute( 'href' ) }`, label: text( sub ) } );
			}
		}
		return entries;
	} );
}

test.describe( 'Org pain suite: our menu entries only', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'activation adds only our own entries to the admin menu', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } );
		const before = await menuSnapshot( page );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const after = await menuSnapshot( page );

		const beforeKeys = new Set( before.map( ( entry ) => entry.key ) );
		const afterKeys = new Set( after.map( ( entry ) => entry.key ) );
		expect( before.filter( ( entry ) => ! afterKeys.has( entry.key ) ), 'entries that activation removed' ).toEqual( [] );
		expect( after.filter( ( entry ) => ! beforeKeys.has( entry.key ) ), 'entries that activation added (SPEC §9)' ).toEqual( OURS );
	} );
} );
