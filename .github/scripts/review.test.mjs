// Tests for the per-PR review's workflow contract (factory#305, #328): the
// reviewer key never meets a fork PR or the PR's code, and the guard and post
// scripts come from Performant-Web/ci at a pinned commit. The scripts
// themselves are tested in ci (ops/review-gate.test.mjs, recorded fixtures).
// Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );
const review = read( 'review.yml' );
const ci = read( 'ci.yml' );
const job = ( yml, id ) => {
	const at = yml.indexOf( `\n  ${ id }:\n` );
	assert.ok( at >= 0, `a job ${ id }` );
	const rest = yml.slice( at + 1 );
	const next = rest.slice( 1 ).search( /\n {2}[A-Za-z0-9_-]+:\n/ );
	return next < 0 ? rest : rest.slice( 0, next + 2 );
};

test( 'review.yml is started by dispatch only: never workflow_run, pull_request_target or pull_request', () => {
	const on = review.slice( review.search( /^on:$/m ), review.search( /^permissions:/m ) );
	assert.match( on, /^ {2}workflow_dispatch:$/m );
	assert.doesNotMatch( on, /workflow_run|pull_request_target|pull_request:|issue_comment|issues:/ );
	assert.match( review, /^permissions: \{\}$/m );
} );

test( 'the reviewer key is minted only in post, after guard and review, and only when the guard said ok', () => {
	const guard = job( review, 'guard' );
	const rev = job( review, 'review' );
	const post = job( review, 'post' );
	assert.doesNotMatch( guard, /secrets\.|REVIEWE?R?_APP|create-github-app-token|CLAUDE_CODE_OAUTH_TOKEN/, 'the guard holds no secret at all' );
	assert.doesNotMatch( rev, /REVIEWE?R?_APP/, 'the review job never sees the reviewer key' );
	assert.match( post, /client-id: \$\{\{ vars\.REVIEWER_CLIENT_ID \}\}/ );
	assert.match( post, /private-key: \$\{\{ secrets\.REVIEWER_APP_PRIVATE_KEY \}\}/ );
	assert.match( post, /needs: \[guard, review\]/ );
	assert.match( post, /^ {4}if: needs\.guard\.outputs\.ok == 'true'$/m );
	assert.match( rev, /^ {4}if: needs\.guard\.outputs\.ok == 'true'$/m );
	assert.doesNotMatch( post, /CLAUDE_CODE_OAUTH_TOKEN|run\.sh|setup\.sh/, 'no model runs where the key is' );
	assert.match( post, /permission-pull-requests: write/ );
	assert.match( post, /permission-issues: write/ );
	assert.doesNotMatch( post, /permission-contents: write|permission-actions|permission-workflows/ );
} );

test( 'the PR\'s code is never checked out or run: every checkout is main, the factory or ci at a pinned commit, and the model has no shell', () => {
	for ( const m of review.matchAll( /uses: actions\/checkout@[^\n]*\n((?: {10}.*\n)+)/g ) ) {
		const w = m[ 1 ];
		// No ref: the dispatched ref (main, from ci.yml). Never the PR's head.
		// The factory (rules, prompt) and ci (the scripts, at a pinned commit) are the only other repos.
		const ci = /repository: \$\{\{ github\.repository_owner \}\}\/ci\n {10}ref: [0-9a-f]{40} /.test( w );
		assert.ok( ! /ref:|repository:/.test( w ) || ci || /repository: \$\{\{ github\.repository_owner \}\}\/factory/.test( w ), `a checkout of something else:\n${ w }` );
		assert.doesNotMatch( w, /inputs\.|head\.sha|needs\.guard\.outputs\.sha|pull_request/ );
	}
	assert.match( review, /Accept: application\/vnd\.github\.diff/, 'the diff comes through the API as data' );
	assert.match( review, /run\.sh "\$RUNNER_TEMP\/prompt\.md" \d+ "Read,Grep,Glob" / );
	assert.doesNotMatch( review, /"Read,Grep,Glob,|Bash|WebFetch|WebSearch|Write|Edit/ );
	assert.match( review, /AGENT_MODEL: claude-sonnet-5-5/ );
	assert.match( review, /egress\.sh "\$\$"/ );
} );

test( 'ci.yml asks for the review only for this repo\'s non-draft PRs, with nothing but actions: write', () => {
	const rr = job( ci, 'request-review' );
	assert.match( rr, /github\.event\.pull_request\.head\.repo\.full_name == github\.repository/ );
	assert.match( rr, /!github\.event\.pull_request\.draft/ );
	assert.match( rr, /github\.event_name == 'pull_request'/ );
	assert.doesNotMatch( rr, /always\(\)/, 'only when every leg succeeded' );
	assert.match( rr, /^ {4}permissions:\n {6}actions: write\n(?! {6})/m );
	assert.doesNotMatch( rr, /secrets\./ );
	assert.match( rr, /gh workflow run review\.yml/ );
	assert.doesNotMatch( ci, /^ {4}name: review$/m, 'never a required check' );
} );

test( 'the guard and post scripts come from ci, the same pinned commit in both jobs, and nothing of this repo\'s own', () => {
	const pins = [ ...review.matchAll( /repository: \$\{\{ github\.repository_owner \}\}\/ci\n {10}ref: ([0-9a-f]{40}) /g ) ].map( ( m ) => m[ 1 ] );
	assert.equal( pins.length, 2, 'one checkout of ci in guard, one in post' );
	assert.equal( pins[ 0 ], pins[ 1 ] );
	assert.match( job( review, 'guard' ), /run: node _ci\/ops\/review-guard\.mjs/ );
	assert.match( job( review, 'post' ), /run: node _ci\/ops\/review-post\.mjs/ );
	assert.doesNotMatch( review, /\.github\/scripts\/review-/ );
} );
