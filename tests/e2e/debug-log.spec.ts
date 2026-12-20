import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, deliberateNotice, ourLogLines, readDebugLog } from './utils/debug-log';

// The clean debug.log check (QUALITY §8 item 4) only means something if the tests site
// logs our notices at all. wp-env turns WP_DEBUG off there by default, which hides them
// (the pilot plugins). This test makes one on purpose and expects to see it.
test.describe( 'debug.log check', () => {
	test.afterEach( () => deliberateNotice( false ) );

	test( 'catches a PHP notice from our plugin on the tests site', async ( { page } ) => {
		clearDebugLog();
		deliberateNotice( true );

		await page.goto( '/?perfacct-deliberate-notice=1' );

		const caught = ourLogLines( readDebugLog() ).filter( ( line ) => /PHP Notice: .*perfacct-deliberate-notice/.test( line ) );
		expect( caught, 'the tests site must log notices from our files to debug.log' ).not.toEqual( [] );
	} );
} );
