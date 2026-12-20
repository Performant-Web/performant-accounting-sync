// Tests for .github/scripts/plugin-check.mjs: Plugin Check's JSON output read
// as CI's plugin-check-action reads it (factory#301).
import assert from 'node:assert/strict';
import { test } from 'node:test';

import { parse, summarize } from './plugin-check.mjs';

// The shape `wp plugin check --format=json` prints: the failure from #71.
const RESULTS = [
	'FILE: src/MissedSchedule.php',
	JSON.stringify( [ { line: 92, column: 5, type: 'ERROR', code: 'WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters', message: 'Setting `suppress_filters` to `true` is prohibited.' } ] ),
	'FILE: readme.txt',
	JSON.stringify( [ { line: 0, column: 0, type: 'WARNING', code: 'readme_parser_warnings', message: 'A warning.' } ] ),
	'',
].join( '\n' );

test( 'reads each FILE line and its results', () => {
	const found = parse( RESULTS );
	assert.equal( found.length, 2 );
	assert.deepEqual( found[ 0 ], { file: 'src/MissedSchedule.php', line: 92, type: 'ERROR', code: 'WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters', message: 'Setting `suppress_filters` to `true` is prohibited.' } );
} );

test( 'an error fails and names the first; warnings only count, as in CI', () => {
	assert.deepEqual( summarize( parse( RESULTS ) ), { errors: 1, warnings: 1, first: 'src/MissedSchedule.php:92 WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters' } );
	const warningsOnly = parse( RESULTS.split( '\n' ).slice( 2 ).join( '\n' ) );
	assert.deepEqual( summarize( warningsOnly ), { errors: 0, warnings: 1, first: '' } );
} );

test( 'no results is a pass', () => {
	assert.deepEqual( summarize( parse( 'Success: Checks complete. No errors found.\n' ) ), { errors: 0, warnings: 0, first: '' } );
} );
