// The CI debug-log check (the pilot plugins): fails the job when either
// site's debug.log has a notice, warning or deprecation from our files, or any fatal.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { problems, checkLogs } from './debug-log.mjs';

const OURS = '/var/www/html/wp-content/plugins/performant-accounting-sync-for-woocommerce/src/Plugin.php';
const OTHER = '/var/www/html/wp-content/plugins/action-scheduler/classes/ActionScheduler.php';
const line = ( kind, file, msg = 'Undefined variable $x' ) => `[07-Dec-2026 10:00:00 UTC] PHP ${ kind }:  ${ msg } in ${ file } on line 12`;

test( 'a notice, warning or deprecation from our files is a problem', () => {
	for ( const kind of [ 'Notice', 'Warning', 'Deprecated' ] ) {
		assert.deepEqual( problems( line( kind, OURS ) ), [ line( kind, OURS ) ], kind );
	}
} );

test( 'the same from another plugin or core is not ours', () => {
	const log = [ line( 'Notice', OTHER ), line( 'Deprecated', '/var/www/html/wp-includes/functions.php' ) ].join( '\n' );
	assert.deepEqual( problems( log ), [] );
} );

test( 'a fatal error anywhere is a problem', () => {
	const fatal = line( 'Fatal error', OTHER, 'Uncaught Error: Call to undefined function foo()' );
	assert.deepEqual( problems( fatal ), [ fatal ] );
} );

test( 'the e2e test\'s deliberate notice is not a problem', () => {
	const deliberate = line( 'Notice', '/var/www/html/wp-content/plugins/performant-accounting-sync-for-woocommerce/tests/e2e/fixtures/deliberate-notice.php', 'perfacct-deliberate-notice: the e2e debug.log check must catch this' );
	assert.deepEqual( problems( deliberate ), [] );
} );

test( 'other lines that mention our path are not problems', () => {
	assert.deepEqual( problems( `[07-Dec-2026 10:00:00 UTC] Cron reschedule event error for hook: perfacct_tick in ${ OURS }` ), [] );
} );

test( 'checkLogs reads both sites and reports each problem with its file', () => {
	const dir = mkdtempSync( join( tmpdir(), 'debug-log-' ) );
	writeFileSync( join( dir, 'debug-development.log' ), '' );
	writeFileSync( join( dir, 'debug-tests.log' ), line( 'Warning', OURS ) + '\n' );
	assert.deepEqual( checkLogs( dir ), [ { file: 'debug-tests.log', line: line( 'Warning', OURS ) } ] );
} );

test( 'checkLogs fails when a site\'s debug.log is missing, so the check can\'t pass by reading nothing', () => {
	const dir = mkdtempSync( join( tmpdir(), 'debug-log-' ) );
	writeFileSync( join( dir, 'debug-tests.log' ), '' );
	assert.throws( () => checkLogs( dir ), /debug-development\.log/ );
} );
