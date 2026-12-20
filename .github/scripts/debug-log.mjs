// CI debug-log check (the pilot plugins, QUALITY §8 item 4): fails the job
// when either site's debug.log has a notice, warning or deprecation from our files,
// or any fatal error. Reads the live copies the factory's wp-stack keeps in
// $WP_STACK_DIR/logs (debug-development.log, debug-tests.log), which cover the
// whole job, even when a test cleared wp-content/debug.log on the way.
//
//   node .github/scripts/debug-log.mjs "$WP_STACK_DIR/logs"

import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const SITES = [ 'development', 'tests' ];
const OURS = 'wp-content/plugins/performant-accounting-sync-for-woocommerce/';
// tests/e2e/debug-log.spec.ts makes this notice on purpose to prove the check sees ours.
const DELIBERATE = 'perfacct-deliberate-notice';

/** The lines of a debug.log that fail the check. */
export function problems( log ) {
	return log.split( '\n' ).filter( ( line ) => {
		if ( /PHP (Fatal error|Parse error|Recoverable fatal error):/.test( line ) ) {
			return true;
		}
		return /PHP (Notice|Warning|Deprecated|Strict Standards):/.test( line ) &&
			line.includes( OURS ) &&
			! line.includes( DELIBERATE );
	} );
}

/** Every problem in both sites' logs. A missing log is an error: no log is not a clean log. */
export function checkLogs( dir ) {
	const found = [];
	for ( const site of SITES ) {
		const file = `debug-${ site }.log`;
		const path = join( dir, file );
		if ( ! existsSync( path ) ) {
			throw new Error( `${ path } is missing, so the ${ site } site's debug.log can't be checked.` );
		}
		for ( const line of problems( readFileSync( path, 'utf8' ) ) ) {
			found.push( { file, line } );
		}
	}
	return found;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	const dir = process.argv[ 2 ];
	if ( ! dir ) {
		console.error( 'Usage: node .github/scripts/debug-log.mjs <logs folder>' );
		process.exit( 2 );
	}
	const found = checkLogs( dir );
	for ( const { file, line } of found ) {
		console.log( `::error title=debug.log (${ file })::${ line }` );
	}
	console.log( found.length ? `debug-log: ${ found.length } problem(s).` : 'debug-log: clean on both sites.' );
	process.exit( found.length ? 1 : 0 );
}
