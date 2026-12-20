// Run: node --test '.github/scripts/*.test.mjs'
import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, readFileSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';

import { LABEL, MAX_FILES, collect, describe, refuse } from './visual-baselines.mjs';

const PNG = Buffer.concat( [ Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] ), Buffer.from( 'pixels' ) ] );
const GOOD = 'tests/e2e/visual.spec.ts-snapshots/Box-chrome-linux.png';
const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );

function folder( files ) {
	const dir = mkdtempSync( join( tmpdir(), 'baselines-' ) );
	for ( const [ path, bytes ] of Object.entries( files ) ) {
		mkdirSync( join( dir, path, '..' ), { recursive: true } );
		writeFileSync( join( dir, path ), bytes );
	}
	return dir;
}

test( 'only PNG files in a snapshots folder are taken', () => {
	assert.equal( refuse( GOOD, PNG ), null );
	for ( const path of [ '.github/workflows/ci.yml', 'src/Plugin.php', 'tests/e2e/visual.spec.ts', 'tests/e2e/x-snapshots/../../../bin/check.png', 'tests/e2e/x-snapshots/deep/a.png', 'tests/e2e/x-snapshots/a.php' ] ) {
		assert.notEqual( refuse( path, PNG ), null, path );
	}
	assert.equal( refuse( GOOD, Buffer.from( '<?php evil();' ) ), 'not a PNG file' );
} );

test( 'one bad file stops the lot', () => {
	assert.deepEqual( collect( folder( { [ GOOD ]: PNG } ) ).map( ( f ) => f.path ), [ GOOD ] );
	assert.deepEqual( collect( folder( {} ) ), [] );
	assert.throws( () => collect( folder( { [ GOOD ]: PNG, 'uninstall.php': '<?php' } ) ), /uninstall\.php/ );
	const dir = folder( { [ GOOD ]: PNG } );
	symlinkSync( '/etc/passwd', join( dir, 'tests/e2e/visual.spec.ts-snapshots/link.png' ) );
	assert.throws( () => collect( dir ), /link\.png/ );
	const many = Object.fromEntries( Array.from( { length: MAX_FILES + 1 }, ( _, i ) => [ `tests/e2e/a-snapshots/${ i }.png`, PNG ] ) );
	assert.throws( () => collect( folder( many ) ), /more than/ );
} );

test( 'the description shows before and after, and says when an image is new', () => {
	const files = [ { path: GOOD }, { path: GOOD.replace( 'Box', 'Cube' ) } ];
	const text = describe( { repo: 'o/r', files, existing: new Set( [ GOOD ] ), before: 'aaa', after: 'bbb', run: 'RUN' } );
	assert.match( text, /blob\/aaa\/tests\/e2e\/visual\.spec\.ts-snapshots\/Box-chrome-linux\.png/ );
	assert.match( text, /blob\/bbb\/tests\/e2e\/visual\.spec\.ts-snapshots\/Cube-chrome-linux\.png/ );
	assert.match( text, /Cube-chrome-linux\.png` \| new \|/ );
} );

test( 'the branch under test never runs beside a secret', () => {
	const yml = read( 'visual-baselines.yml' );
	const [ , render, propose ] = /\n {2}render:\n([\s\S]*?)\n {2}propose:\n([\s\S]*)$/.exec( yml );
	assert.doesNotMatch( render, /secrets\.|: write/ );
	assert.doesNotMatch( propose, /inputs\.branch \}\}\n\s+path|bin\/|npm |ref:/, 'propose checks out main and runs only the script' );
	assert.deepEqual( yml.match( /^on:\n((?: .*\n|\n)*)/m )[ 1 ].match( /^ {2}\w+/gm ), [ '  workflow_dispatch' ] );
	const label = read( 'visual-baselines-label.yml' );
	assert.ok( label.includes( `if: github.event.label.name == '${ LABEL }' && github.event.pull_request.head.repo.full_name == github.repository` ), 'the label starts it; forks are left out' );
	assert.doesNotMatch( label, /secrets\.|pull_request_target|run:.*\$\{\{/ );
} );
