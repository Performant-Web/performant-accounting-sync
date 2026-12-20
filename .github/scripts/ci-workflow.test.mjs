// Contract tests for ci.yml's per-PR matrix (factory#212, Mike's terms): a
// draft tests only the most-common leg; marking the PR ready and every push
// to a ready PR run every leg; no required leg is skipped by `if`.
// Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const yml = readFileSync( new URL( '../workflows/ci.yml', import.meta.url ), 'utf8' );
const job = ( id ) => {
	const rest = yml.slice( yml.search( new RegExp( `^ {2}${ id }:$`, 'm' ) ) + 1 );
	const end = rest.search( /^ {2}[A-Za-z0-9_-]+:$/m );
	return end >= 0 ? rest.slice( 0, end ) : rest;
};

test( 'pull requests run on ready_for_review too, so marking a draft ready runs the full matrix', () => {
	assert.match( yml, /^ {2}pull_request:\n {4}types: \[opened, synchronize, reopened, ready_for_review\]$/m );
} );

test( 'the stack opts in to drafts-most-common-only', () => {
	assert.match( job( 'stack' ), /^ {6}drafts-most-common-only: true$/m );
} );

test( 'every CI building block comes from the public Performant-Web/ci, all at one commit (factory#263)', () => {
	// A public repo can't use actions or reusable workflows from a private one.
	assert.doesNotMatch( yml, /Performant-Web\/factory\//, 'the factory is private: use Performant-Web/ci' );
	const pins = [ ...yml.matchAll( /Performant-Web\/ci\/[^@\s]+@([^\s#]+)/g ) ].map( ( m ) => m[ 1 ] );
	assert.ok( pins.length >= 5 );
	for ( const pin of pins ) {
		assert.match( pin, /^[0-9a-f]{40}$/, `pinned by full commit SHA: ${ pin }` );
	}
	assert.equal( new Set( pins ).size, 1, `one ci commit: ${ [ ...new Set( pins ) ] }` );
} );

test( 'a docs-only PR passes plugin-check: after the plan, every step but the note is guarded', () => {
	// plugin-check is required, so it must finish green on a docs-only PR. Any
	// step that works on the checkout or dist/ fails there without the guard.
	const steps = job( 'plugin-check' ).split( /^ {6}- /m ).slice( 1 );
	const named = ( s ) => /^name: (.+)$/m.exec( s )?.[ 1 ] ?? /uses: ([^@\s]+)/.exec( s )?.[ 1 ];
	for ( const step of steps ) {
		const name = named( step );
		if ( /^id: plan$/m.test( step ) || name === 'Nothing to check' ) {
			continue;
		}
		assert.match( step, /^ {8}if: steps\.plan\.outputs\.docs-only != 'true'$/m, `${ name } runs on docs-only PRs` );
	}
} );

// 80/20 (Mike, 12-13): the PR tested the same tree, so a push to main does not
// run the stack again. It runs on the nightly, by hand and on wp-release PRs.
test( 'the stack does not run on pushes to main', () => {
	const cond = job( 'stack' ).match( /^ {4}if: (.*)$/m )[ 1 ];
	assert.doesNotMatch( cond, /event_name != 'pull_request'/ );
	assert.match( cond, /event_name == 'schedule'/ );
	assert.match( cond, /event_name == 'workflow_dispatch'/ );
	assert.match( cond, /startsWith\( ?github\.head_ref, 'wp-release\/' ?\)/ );
	assert.doesNotMatch( job( 'stack' ), /event_name == 'push' && 'push'/ );
} );
