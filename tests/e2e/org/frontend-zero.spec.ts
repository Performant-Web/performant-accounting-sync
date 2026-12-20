import { request as playwrightRequest, type APIRequestContext } from '@playwright/test';
import { test, expect, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { perfHarness, perfSamples, testsCli } from '../utils/debug-log';

// Org pain suite, frontend-zero (QUALITY §3 and §5, SPEC §10): five front-end URLs, each
// requested 50 times with the plugin inactive and 50 times active (in alternating rounds),
// measured server-side by the test-only mu-plugin (tests/e2e/fixtures/perf-mu-plugin.php). The
// median query counts may differ by none at all; that is the gate. The time added (fastest
// quarters' means, see addedMs) is measured and attached as frontend-zero-times.txt on every run
// but not asserted: wall-clock time is not a PR gate, it is read as a nightly trend and before a
// release (factory DECISIONS row 109). Admin screens other than ours, logged in, add no query either.
const PLUGIN = 'performant-accounting-sync-for-woocommerce/performant-accounting-sync-for-woocommerce';
const RUNS = 50;
const ADMIN_RUNS = 10;
const ROUNDS = 5;
const MAX_ADDED_MS = 2; // SPEC §10's figure, reported against, not gated (row 109).
const FASTEST = Math.floor( RUNS / 4 );
const ADMIN_SCREENS = [ '/wp-admin/edit.php', '/wp-admin/users.php' ];

type Medians = Record< string, { queries: number; total_ms: number } >;
type Samples = Record< string, { queries: number; total_ms: number }[] >;

function median( values: number[] ): number {
	const sorted = [ ...values ].sort( ( a, b ) => a - b );
	const middle = Math.floor( sorted.length / 2 );
	return sorted.length % 2 ? sorted[ middle ] : ( sorted[ middle - 1 ] + sorted[ middle ] ) / 2;
}

/** The mean of the `count` smallest values. */
function fastestMean( values: number[], count: number ): number {
	const fastest = [ ...values ].sort( ( a, b ) => a - b ).slice( 0, count );
	return fastest.reduce( ( sum, value ) => sum + value, 0 ) / fastest.length;
}

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

/** Request each path `runs` times (after one unmeasured warm-up load) and add the samples to `into`. */
async function sample( client: APIRequestContext, paths: string[], runs: number, into: Samples ): Promise< void > {
	for ( const path of paths ) {
		await client.get( path, { maxRedirects: 0 } );
	}
	perfSamples();
	for ( const path of paths ) {
		for ( let i = 0; i < runs; i++ ) {
			await client.get( path, { maxRedirects: 0, headers: { 'X-Perfacct-Perf': '1' } } );
		}
	}
	for ( const [ path, rows ] of Object.entries( perfSamples() ) ) {
		( into[ path ] ??= [] ).push( ...rows );
	}
}

function medians( paths: string[], samples: Samples, runs: number ): Medians {
	const result: Medians = {};
	for ( const path of paths ) {
		const rows = samples[ path ] ?? [];
		expect( rows.length, `samples for ${ path }` ).toBeGreaterThanOrEqual( runs - ROUNDS );
		result[ path ] = {
			queries: median( rows.map( ( row ) => row.queries ) ),
			total_ms: median( rows.map( ( row ) => row.total_ms ) ),
		};
	}
	return result;
}

/**
 * Toggling any plugin makes WooCommerce's parts query again on the next requests: Action Scheduler re-checks
 * its migration, Jetpack's connection package refreshes a flag, and (WooCommerce 11.4) the declared HPOS
 * compatibility makes FeaturesController read the `wc_installing` transient on every request, a query while it is
 * absent (order-export#65). None is ours, so all are settled.
 */
function settle(): void {
	testsCli( 'wp transient delete jetpack_connection_active_plugins_refresh >/dev/null 2>&1 || true' );
	testsCli( 'wp option update action_scheduler_migration_status complete >/dev/null 2>&1 || true' );
	testsCli( 'wp transient set wc_installing no >/dev/null 2>&1 || true' );
}

/**
 * Inactive and active, `runs` requests per path each, alternating in ROUNDS rounds so that the
 * machine's drift over the run falls on both sides alike. Prints the medians as a table.
 */
async function compare( requestUtils: RequestUtils, client: APIRequestContext, paths: string[], runs: number ) {
	const off: Samples = {};
	const on: Samples = {};
	for ( let round = 0; round < ROUNDS; round++ ) {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } );
		settle();
		await sample( client, paths, runs / ROUNDS, off );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		settle();
		await sample( client, paths, runs / ROUNDS, on );
	}
	const result = { off: medians( paths, off, runs ), on: medians( paths, on, runs ), samples: { off, on } };
	console.table(
		paths.map( ( path ) => ( {
			path,
			queries: `${ result.off[ path ].queries } → ${ result.on[ path ].queries }`,
			ms: `${ result.off[ path ].total_ms.toFixed( 2 ) } → ${ result.on[ path ].total_ms.toFixed( 2 ) }`,
		} ) )
	);
	return result;
}

test.describe( 'Org pain suite: nothing added to the front end', () => {
	test.describe.configure( { timeout: 600_000 } );

	let frontEnd: string[] = [];
	let postId = 0;
	let pageId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( { title: 'Frontend zero post', content: 'Measured.', status: 'publish' } );
		const page = await requestUtils.createPage( { title: 'Frontend zero page', content: 'Measured.', status: 'publish' } );
		postId = post.id;
		pageId = page.id;
		const category = ( await requestUtils.rest( { path: '/wp/v2/categories/1' } ) ) as { link: string };
		frontEnd = [ '/', pathOf( post.link ), pathOf( page.link ), pathOf( category.link ), '/?p=999999999' ];
		perfHarness( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		perfHarness( 'off' );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
	} );

	test( 'front-end pages: +0 queries, 50 requests each', async ( { requestUtils, baseURL }, testInfo ) => {
		// Anonymous visitor: no cookies.
		const visitor = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const missing = await visitor.get( '/?p=999999999', { maxRedirects: 0 } );
		expect( missing.status(), 'the fifth URL is a 404' ).toBe( 404 );

		const { off, on, samples } = await compare( requestUtils, visitor, frontEnd, RUNS );
		await visitor.dispose();
		await testInfo.attach( 'frontend-zero-samples.json', { body: JSON.stringify( samples, null, 2 ), contentType: 'application/json' } );

		const figures = frontEnd.map( ( path ) => {
			const ms = ( rows: Samples[ string ] ) => rows.map( ( row ) => row.total_ms );
			// Runner noise (another job on the host, a GC pause, I/O) only ever adds time to a
			// request, so the difference of two medians on a shared runner swings by more than the
			// budget on its own. The mean of each side's fastest quarter is the closest estimate of
			// what a request costs without noise, so their difference is a better estimate of what
			// the plugin adds. It is reported against the 2 ms budget, not asserted (row 109).
			const fastOff = fastestMean( ms( samples.off[ path ] ), FASTEST );
			const fastOn = fastestMean( ms( samples.on[ path ] ), FASTEST );
			const addedMs = fastOn - fastOff;
			return {
				path,
				addedQueries: on[ path ].queries - off[ path ].queries,
				line: `${ path }: queries ${ off[ path ].queries } → ${ on[ path ].queries }; fastest ${ FASTEST } mean ${ fastOff.toFixed( 2 ) } → ${ fastOn.toFixed( 2 ) } ms; median ${ off[ path ].total_ms.toFixed( 2 ) } → ${ on[ path ].total_ms.toFixed( 2 ) } ms; added ${ addedMs.toFixed( 2 ) } ms (budget ${ MAX_ADDED_MS }, not gated)`,
			};
		} );
		const report = [ 'inactive → active, per URL:', ...figures.map( ( figure ) => `  ${ figure.line }` ) ].join( '\n' );
		await testInfo.attach( 'frontend-zero-times.txt', { body: report, contentType: 'text/plain' } );
		const failures = figures
			.filter( ( { addedQueries } ) => addedQueries !== 0 )
			.map( ( { path, addedQueries } ) => `${ path }: ${ addedQueries } added queries (median)` );
		expect( failures, `+0 queries on the front end (SPEC §10)\n${ report }\n` ).toEqual( [] );
	} );

	test( 'admin screens other than ours, logged in: +0 queries', async ( { requestUtils, baseURL } ) => {
		const admin = await playwrightRequest.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
		for ( const path of ADMIN_SCREENS ) {
			expect( ( await admin.get( path, { maxRedirects: 0 } ) ).status(), `${ path } loads, logged in` ).toBe( 200 );
		}
		const { off, on } = await compare( requestUtils, admin, ADMIN_SCREENS, ADMIN_RUNS );
		await admin.dispose();
		for ( const path of ADMIN_SCREENS ) {
			expect( on[ path ].queries - off[ path ].queries, `added queries on ${ path } (SPEC §10)` ).toBe( 0 );
		}
	} );
} );
