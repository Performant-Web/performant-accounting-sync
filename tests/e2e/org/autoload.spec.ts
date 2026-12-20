import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { autoloadedOptions, forgetOurOptions } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, autoload (QUALITY §3, SPEC §10): the autoloaded options, which every request
// loads, grow by at most 2 KB from before a first activation to after it and the main flow (log in,
// edit a page, open our screen). The main flow runs once with the plugin inactive first, so the
// options core writes the first time (sessions, editor settings) are in the "before" too.
const MAX_GROWTH = 2048;

test.describe( 'Org pain suite: autoloaded options', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activation and the main flow add at most 2 KB of autoloaded options', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		forgetOurOptions();
		await mainFlow( { browser, page, admin, editor, requestUtils }, false );
		const before = autoloadedOptions();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );
		const after = autoloadedOptions();

		const changes = Object.keys( { ...before, ...after } )
			.map( ( name ) => ( { name, bytes: ( after[ name ] ?? 0 ) - ( before[ name ] ?? 0 ) } ) )
			.filter( ( change ) => change.bytes !== 0 );
		console.table( changes );
		const total = ( sizes: Record< string, number > ) => Object.values( sizes ).reduce( ( sum, bytes ) => sum + bytes, 0 );
		expect( total( after ) - total( before ), 'growth of the autoloaded options in bytes (QUALITY §3)' ).toBeLessThanOrEqual( MAX_GROWTH );
	} );
} );
