// Contract tests for the two risk-gate workflows (#119 item 2, #160). Run: node --test .github/scripts
//
// risk-gate.yml decides on every pull_request event except label events. Its
// one job posts the `risk-gate` commit status, the required check: success,
// pending while the PR waits for its approval, or failure (factory#305).
// risk-gate-labels.yml takes the label events. For the labels the decision
// reads (risk-gate.mjs GATE_LABELS) it re-runs the head's newest
// risk-gate.yml run instead of reporting a result of its own, so there is one
// verdict per head (#160 part 1).
//
// Why only that job (#173): GitHub's merge box counted a `risk-gate` check run
// only when it came from risk-gate.yml's own run for the head. On #162 a
// success from the label workflow's job left the PR blocked until risk-gate.yml's
// run was re-run; on #173 a success posted through the Checks API (GitHub
// filed it under another workflow's check suite) left both required entries
// "Expected". So nothing else may produce a check named `risk-gate`, and the
// gate posts no check runs through the API.
//
// The trap: GitHub reports a job skipped by its `if` as success under the
// job's name, so the label job is never named `risk-gate`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { GATE_LABELS, isGateLabel } from './risk-gate.mjs';

const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );
const main = read( 'risk-gate.yml' );
const labels = read( 'risk-gate-labels.yml' );

const types = ( yml ) => /^ {4}types: \[([^\]]*)\]$/m.exec( yml )?.[ 1 ].split( ',' ).map( ( s ) => s.trim() );
const jobIds = ( yml ) => [ ...yml.slice( yml.search( /^jobs:$/m ) ).matchAll( /^ {2}([A-Za-z0-9_-]+):$/gm ) ].map( ( m ) => m[ 1 ] );
const steps = ( yml ) => {
	const at = yml.search( /^ {4}steps:$/m );
	assert.ok( at >= 0, 'the job has steps' );
	return yml.slice( at );
};
const expr = ( yml, key ) => {
	const m = new RegExp( `^ {4}${ key }: \\$\\{\\{ (.*) \\}\\}$`, 'm' ).exec( yml );
	assert.ok( m, `${ key } is one expression` );
	return m[ 1 ];
};

const name = ( yml ) => /^ {4}name: (.*)$/m.exec( yml.slice( yml.search( /^jobs:$/m ) ) )?.[ 1 ];
const step = ( yml, stepName ) => {
	const at = yml.indexOf( `      - name: ${ stepName }\n` );
	assert.ok( at >= 0, `a step named ${ stepName }` );
	const next = yml.indexOf( '\n      - ', at + 1 );
	return yml.slice( at, next < 0 ? undefined : next + 1 );
};
const perms = ( yml ) => /^permissions:\n((?: {2}.*\n)+)/m.exec( yml )?.[ 1 ] ?? '';
const jobPerms = ( yml ) => /^ {4}permissions:\n((?: {6}.*\n)+)/m.exec( yml )?.[ 1 ] ?? '';

// The label job runs only for gate labels.
const cond = expr( labels, 'if' );

// Evaluates the condition as GitHub does for these two functions: string
// comparison ignores case. Only these tokens may appear.
function runsGate( label ) {
	assert.match( cond, /^(?:startsWith\(github\.event\.label\.name, '[^']*'\)|contains\(fromJSON\('\[[^\]]*\]'\), github\.event\.label\.name\)|\|\||\(|\)|\s)+$/, 'the condition uses only startsWith, contains and fromJSON on the label name' );
	const startsWith = ( a, b ) => a.toLowerCase().startsWith( b.toLowerCase() );
	const contains = ( list, item ) => list.some( ( x ) => x.toLowerCase() === item.toLowerCase() );
	return new Function( 'L', 'startsWith', 'contains', 'fromJSON', `return ${ cond.replaceAll( 'github.event.label.name', 'L' ) };` )( label, startsWith, contains, JSON.parse );
}

test( 'risk-gate.yml runs on every pull_request event but label events', () => {
	assert.deepEqual( types( main ), [ 'opened', 'synchronize', 'reopened', 'ready_for_review' ] );
	assert.deepEqual( jobIds( main ), [ 'decide' ] );
} );

test( 'risk-gate-labels.yml runs only on label events', () => {
	assert.deepEqual( types( labels ), [ 'labeled', 'unlabeled' ] );
} );

// factory#305: the required check is the `risk-gate` commit status. The job is
// named so its check run never matches it, posts no check run through the API
// (#173), and the decision runs from the base branch.
test( 'risk-gate.yml posts the risk-gate status; its job is not called risk-gate', () => {
	assert.equal( name( main ), 'risk-gate (decide)' );
	assert.match( perms( main ), /^ {2}statuses: write/m );
	assert.doesNotMatch( main, /checks: write/ );
	assert.doesNotMatch( main, /risk-gate-report|check-runs|CHECK_RUN/ );
	assert.doesNotMatch( main, /state=(?:neutral|skipped)|conclusion/, 'never neutral or skipped: required checks treat them as passing' );
	const decideStep = step( main, 'Decide' );
	assert.match( decideStep, /run: node base\/\.github\/scripts\/risk-gate\.mjs$/m, 'the decision always runs from the base branch' );
	const first = main.indexOf( '      - name: Mark deciding\n' );
	assert.ok( first >= 0 && first < main.indexOf( '      - name: Decide\n' ), 'pending "Deciding…" is posted before anything can fail' );
	assert.match( step( main, 'Mark deciding' ), /state=pending -f context=risk-gate/ );
} );

test( 'the fallback posts only when the base script posted nothing, and success only on success', () => {
	const fb = main.slice( main.indexOf( "      - name: Post the base script's verdict\n" ) );
	assert.ok( fb.length > 0 && ! /\n {6}- /.test( fb.slice( 1 ) ), 'it is the last step' );
	assert.match( fb, /\[ -s "\$POSTED" \] && exit 0/ );
	assert.match( fb, /if \[ "\$OUTCOME" = success \]; then state=success;.* else state=failure;/ );
	assert.match( step( main, 'Decide' ), /RISK_GATE_POSTED: \$\{\{ runner\.temp \}\}\/risk-gate-posted/ );
	assert.match( fb, /POSTED: \$\{\{ runner\.temp \}\}\/risk-gate-posted/ );
} );

test( 'no other workflow produces a check named risk-gate', async () => {
	const { readdirSync } = await import( 'node:fs' );
	const dir = new URL( '../workflows/', import.meta.url );
	for ( const f of readdirSync( dir ).filter( ( n ) => /\.ya?ml$/.test( n ) ) ) {
		if ( f === 'risk-gate.yml' ) {
			continue;
		}
		const yml = readFileSync( new URL( f, dir ), 'utf8' );
		assert.doesNotMatch( yml, /^ {4}name: (?:risk-gate|.*'risk-gate'.*)$/m, `${ f } has a job named risk-gate` );
		assert.doesNotMatch( yml, /context[=:] ?['"]?risk-gate\b/, `${ f } posts a risk-gate status` );
	}
} );

// #160 part 1: a label event re-runs risk-gate.yml's run instead of reporting
// its own result, so it needs no labeler and no decision, and is never named
// risk-gate (a skipped job reports success under its name).
test( 'the label job re-runs the gate and is never called risk-gate', () => {
	assert.deepEqual( jobIds( labels ), [ 'rerun' ] );
	assert.equal( name( labels ), 're-run risk-gate' );
	assert.doesNotMatch( labels, /actions\/labeler@|checks: write/ );
	assert.doesNotMatch( steps( labels ), /risk-gate\.mjs/, 'no decision of its own' );
	assert.match( steps( labels ), /risk-gate-rerun\.mjs/ );
} );

test( 'only the label job may re-run workflows', () => {
	assert.doesNotMatch( perms( labels ), /actions: write/ );
	assert.match( jobPerms( labels ), /^ {6}actions: write/m );
	assert.doesNotMatch( labels, /(contents|pull-requests|issues): write/, 'and the label job writes nothing else' );
	assert.doesNotMatch( main, /actions: write/ );
} );

test( 'the filter runs the gate for every label the decision reads, and no other', () => {
	for ( const label of [ 'risk:low', 'risk:medium', 'risk:high', ...GATE_LABELS ] ) {
		assert.equal( isGateLabel( label ), true, label );
		assert.equal( runsGate( label ), true, label );
	}
	// GitHub compares without case, so the workflow may run the gate for more
	// spellings than isGateLabel accepts. Running it more is always safe.
	assert.equal( runsGate( 'Mike-Approved' ), true );
	for ( const label of [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'github_actions', 'legal-impact', 'supervised', 'approved', 'risk', 'triage' ] ) {
		assert.equal( runsGate( label ), false, label );
	}
} );

test( 'one cancel-in-progress group per PR head for the gate, per PR for re-runs; an ignored label joins none', () => {
	assert.doesNotMatch( main, /^concurrency:/m, 'no workflow-level group: the job holds it' );
	assert.doesNotMatch( labels, /^concurrency:/m, 'no workflow-level group: the job holds it' );
	// Per head, not just per PR: reopening a PR after a push made while it was
	// closed starts runs for the old head and the new one at the same moment,
	// and with one group per PR the old head's run could cancel the new head's,
	// leaving the head with no verdict (agent-selftest run 48448454394).
	assert.match( main, /^ {4}concurrency:\n {6}group: risk-gate-\$\{\{ github\.event\.pull_request\.number \}\}-\$\{\{ github\.event\.pull_request\.head\.sha \}\}\n {6}cancel-in-progress: true$/m );
	// A skipped run in the re-run group would cancel a re-run waiting for the
	// gate run to finish, and the new label would never be judged.
	const group = /^ {4}concurrency:\n {6}group: \$\{\{ (.*) \}\}\n {6}cancel-in-progress: true$/m.exec( labels )?.[ 1 ];
	assert.equal( group, `(${ cond }) && format('risk-gate-rerun-{0}', github.event.pull_request.number) || format('label-ignored-{0}', github.run_id)` );
} );

test( 'both read their scripts from the base branch, without credentials', () => {
	for ( const yml of [ main, labels ] ) {
		assert.match( yml, /ref: \$\{\{ github\.event\.pull_request\.base\.sha \}\}\n {10}path: base\n {10}persist-credentials: false/ );
		assert.doesNotMatch( yml, /persist-credentials: true/ );
	}
} );
