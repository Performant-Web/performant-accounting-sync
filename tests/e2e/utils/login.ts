import type { Page } from '@playwright/test';

/**
 * Fill and send wp-login.php's form. wp-login.php focuses a field 200 ms after load (and, after
 * a failed attempt, empties the password field), so wait for that before typing, or the password
 * can vanish before the click.
 */
export async function submitLoginForm( page: Page, login: string, password: string ): Promise< void > {
	await page.goto( '/wp-login.php' );
	await page.waitForFunction( () => [ 'user_login', 'user_pass' ].includes( document.activeElement?.id ?? '' ) );
	await page.locator( '#user_login' ).fill( login );
	await page.locator( '#user_pass' ).fill( password );
	// The page after a login may be the dashboard, slow to finish loading: its HTML is enough.
	await Promise.all( [
		page.waitForNavigation( { waitUntil: 'domcontentloaded' } ),
		page.locator( '#wp-submit' ).click( { noWaitAfter: true } ),
	] );
}
