import { randomBytes } from 'node:crypto';
import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds one (a REST
// route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous, a
// subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for
// an action (`nonce_for`).
const NAMESPACE = '/performant-accounting/v1';
const RECORD_ACTIONS = [ 'retry', 'look-again', 'send-anyway', 'handled', 'resolve', 'create-again' ];
const ROUTES = [ '/credentials', '/connect', '/organisation', '/disconnect', '/lists/refresh', '/mapping', '/scan', '/settings', '/sync-on', '/sync-off', '/confirm', '/check-before-sending', '/backfill', '/records/cleanup', '/records/check', ...RECORD_ACTIONS.map( ( action ) => `/records/1/${ action }` ) ];
// Read-only routes: refused the same way.
const GET_ROUTES = [ '/status', '/preview', '/records' ];
const REST: string[] = [ NAMESPACE, ...[ ...ROUTES, ...GET_ROUTES ].map( ( route ) => NAMESPACE + route.replace( /^\/records\/1\/(.*)$/, '/records/(?P<id>\\d+)/$1' ) ) ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];
// What a caller would send: none of it may be stored.
const ATTEMPT = { client_id: 'e2e-intruder-id', client_secret: 'e2e-intruder-secret', tenant_id: 'e2e-intruder' };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

async function probe( request: APIRequestContext, nonceFor = '' ): Promise< Probe > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceFor }` );
	expect( response.status(), 'the security probe answers' ).toBe( 200 );
	return ( await response.json() ) as Probe;
}

/** POST a route of ours as the request's user. No nonce header when `nonce` is null. */
function restPost( request: APIRequestContext, route: string, nonce: string | null ) {
	const headers: Record< string, string > = {};
	if ( null !== nonce ) {
		headers[ 'X-WP-Nonce' ] = nonce;
	}
	return request.post( `/?rest_route=${ NAMESPACE }${ route }`, { data: ATTEMPT, headers } );
}

/** GET a route of ours as the request's user. No nonce header when `nonce` is null. */
function restGet( request: APIRequestContext, route: string, nonce: string | null ) {
	return request.get( `/?rest_route=${ NAMESPACE }${ route }`, { headers: null === nonce ? {} : { 'X-WP-Nonce': nonce } } );
}

/** Our options as stored: the snapshot "nothing changed" compares. */
function ourOptions(): string {
	return wpCli( "option list --search='perfacct_*' --fields=option_name,option_value --format=json" );
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test.describe( 'as the administrator', () => {
		test( 'are the ones this spec checks', async ( { page } ) => {
			const found = await probe( page.request );
			expect( [ ...found.rest ].sort(), 'REST routes of ours (add them to this spec)' ).toEqual( [ ...REST ].sort() );
			expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
			expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
		} );

		test( 'every route without a nonce, or with a wrong one, is refused and nothing changes', async ( { page } ) => {
			const before = ourOptions();
			for ( const route of ROUTES ) {
				// Without the nonce the cookie is ignored: the caller is anonymous.
				expect( ( await restPost( page.request, route, null ) ).status(), `${ route } without a nonce` ).toBe( 401 );
				// A wrong nonce is WordPress's rest_cookie_invalid_nonce.
				const wrong = await restPost( page.request, route, 'a1b2c3d4e5' );
				expect( wrong.status(), `${ route } with a wrong nonce` ).toBe( 403 );
				expect( ( await wrong.json() ).code ).toBe( 'rest_cookie_invalid_nonce' );
			}
			for ( const route of GET_ROUTES ) {
				expect( ( await restGet( page.request, route, null ) ).status(), `${ route } without a nonce` ).toBe( 401 );
				expect( ( await restGet( page.request, route, 'a1b2c3d4e5' ) ).status(), `${ route } with a wrong nonce` ).toBe( 403 );
			}
			expect( ourOptions() ).toBe( before );
			// The same request with the nonce reaches the route: the refusals above are the nonce's.
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			const allowed = await restPost( page.request, '/lists/refresh', nonce );
			expect( allowed.status() ).toBe( 409 );
			expect( ( await allowed.json() ).code ).toBe( 'perfacct_not_connected' );
		} );
	} );

	test.describe( 'as a subscriber', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );
		const login = 'perfacct_e2e_subscriber';
		const password = `E2e${ randomBytes( 16 ).toString( 'hex' ) }`;

		test.beforeAll( () => {
			wpCli( `user delete ${ login } --yes` );
			wpCli( `user create ${ login } ${ login }@example.com --role=subscriber --user_pass=${ password }` );
		} );

		test.afterAll( () => {
			wpCli( `user delete ${ login } --yes` );
		} );

		test( 'every route, even with the subscriber\'s own valid nonce: 403, nothing changes', async ( { page } ) => {
			await submitLoginForm( page, login, password );
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			expect( nonce ).not.toBe( '' );
			const before = ourOptions();
			for ( const route of ROUTES ) {
				const response = await restPost( page.request, route, nonce );
				expect( response.status(), route ).toBe( 403 );
				expect( ( await response.json() ).code, route ).toBe( 'rest_forbidden' );
			}
			for ( const route of GET_ROUTES ) {
				expect( ( await restGet( page.request, route, nonce ) ).status(), route ).toBe( 403 );
			}
			expect( ourOptions() ).toBe( before );
		} );
	} );

	test.describe( 'anonymous', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test( 'every route: 401, nothing changes', async ( { page } ) => {
			const before = ourOptions();
			for ( const route of ROUTES ) {
				const response = await restPost( page.request, route, null );
				expect( response.status(), route ).toBe( 401 );
				expect( ( await response.json() ).code, route ).toBe( 'rest_forbidden' );
			}
			for ( const route of GET_ROUTES ) {
				expect( ( await restGet( page.request, route, null ) ).status(), route ).toBe( 401 );
			}
			expect( ourOptions() ).toBe( before );
		} );
	} );
} );
