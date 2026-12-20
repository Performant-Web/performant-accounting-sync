// Unit tests for the risk-gate decision (RISK.md). Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { test } from 'node:test';

import { addedByReviewer, CONTEXT, decide, exitCode, GATE_LABELS, isGateLabel, REVIEWER_APP, statusFor } from './risk-gate.mjs';

const APPROVERS = [ 'Mike-pw' ];
const BOT = 'performant-agent[bot]';

function labeled( name, actor, at = '2026-12-07T10:00:00Z' ) {
	return { event: 'labeled', label: { name }, actor: { login: actor }, created_at: at };
}
// The reviewer app's label event: its bot is the actor, and GitHub names the app.
const REVIEWER = 'performant-reviewer[bot]';
function byReviewer( name, at = '2026-12-07T10:00:00Z' ) {
	return { ...labeled( name, REVIEWER, at ), performed_via_github_app: { slug: 'performant-reviewer', id: 1 } };
}
function unlabeled( name, actor, at = '2026-12-07T11:00:00Z' ) {
	return { event: 'unlabeled', label: { name }, actor: { login: actor }, created_at: at };
}
// When the PR's head was last pushed (the newest risk-gate.yml run for it),
// before the default label times below: approvals in these tests are fresh.
const PUSHED = '2026-12-07T08:00:00Z';

function gate( { labels = [], files = [ 'src/a.php' ], events = [], author = BOT, pushedAt = PUSHED, action } = {} ) {
	return decide( { labels, files, events, author, approvers: APPROVERS, pushedAt, action } );
}

test( 'low passes with no approval', () => {
	const r = gate( { labels: [ 'risk:low' ], files: [ 'README.md' ] } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'medium needs lead-approved', () => {
	const r = gate( { labels: [ 'risk:medium' ] } );
	assert.equal( r.tier, 'medium' );
	assert.equal( r.ok, false );
	assert.match( r.message, /lead-approved/ );
} );

test( 'medium passes with lead-approved added by the reviewer app (factory#305)', () => {
	const r = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ byReviewer( 'lead-approved' ) ] } );
	assert.equal( r.ok, true );
} );

test( 'lead-approved added by the agent bot does not count', () => {
	const r = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', BOT ) ] } );
	assert.equal( r.ok, false );
	assert.match( r.message, /lead-approved was added by 'performant-agent\[bot\]'/ );
} );

test( 'the last time a label was added decides who added it', () => {
	const events = [ labeled( 'lead-approved', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'lead-approved', BOT, '2026-12-07T09:30:00Z' ), labeled( 'lead-approved', BOT ) ];
	assert.equal( gate( { labels: [ 'lead-approved' ], events } ).ok, false );
} );

// #160, the lead's comment: Mike outranks the lead, so mike-approved also
// passes medium (it didn't on website #9). High still needs mike-approved.
test( 'medium passes with mike-approved added by Mike', () => {
	const r = gate( { labels: [ 'risk:medium', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] } );
	assert.equal( r.tier, 'medium' );
	assert.equal( r.ok, true );
	assert.equal( r.state, 'success' );
	assert.equal( r.message, 'Approved by Mike.' );
} );

test( 'medium: either approval by an approver passes, even beside one the bot added', () => {
	const events = [ labeled( 'lead-approved', BOT ), labeled( 'mike-approved', 'Mike-pw' ) ];
	assert.equal( gate( { labels: [ 'risk:medium', 'lead-approved', 'mike-approved' ], events } ).ok, true );
	const events2 = [ labeled( 'mike-approved', BOT ), byReviewer( 'lead-approved' ) ];
	assert.equal( gate( { labels: [ 'risk:medium', 'lead-approved', 'mike-approved' ], events: events2 } ).ok, true );
} );

test( 'medium: mike-approved added by the bot fails, naming it', () => {
	const r = gate( { labels: [ 'risk:medium', 'mike-approved' ], events: [ labeled( 'mike-approved', BOT ) ] } );
	assert.equal( r.ok, false );
	assert.equal( r.state, 'failure' );
	assert.match( r.message, /mike-approved was added by 'performant-agent\[bot\]', not Mike-pw/ );
} );

test( 'medium waiting says either label will do', () => {
	const r = gate( { labels: [ 'risk:medium' ] } );
	assert.equal( r.state, 'pending' );
	assert.equal( r.title, 'Waiting for the lead' );
	assert.match( r.message, /lead-approved, or mike-approved/ );
} );

test( 'high still needs mike-approved: lead-approved by Mike is not enough', () => {
	const r = gate( { labels: [ 'risk:high', 'lead-approved' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ] } );
	assert.equal( r.ok, false );
	assert.equal( r.title, 'Waiting for Mike' );
} );

test( 'a stale mike-approved on a medium PR is reset like lead-approved', () => {
	const r = gate( { labels: [ 'risk:medium', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw', '2026-12-07T07:00:00Z' ) ] } );
	assert.deepEqual( r.reset, [ 'mike-approved' ] );
	assert.equal( r.ok, false );
} );

test( 'no risk label at all is medium', () => {
	assert.equal( gate().tier, 'medium' );
} );

test( 'high needs mike-approved, added by Mike', () => {
	assert.equal( gate( { labels: [ 'risk:high' ] } ).ok, false );
	assert.equal( gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] } ).ok, true );
} );

test( 'mike-approved added by the agent bot fails', () => {
	const r = gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', BOT ) ] } );
	assert.equal( r.ok, false );
	assert.match( r.message, /mike-approved was added by 'performant-agent\[bot\]', not Mike-pw/ );
} );

test( 'needs-human forces high', () => {
	const r = gate( { labels: [ 'risk:low', 'needs-human' ], files: [ 'README.md' ] } );
	assert.equal( r.tier, 'high' );
} );

test( 'needs-human removed by someone other than an approver still counts', () => {
	const events = [ labeled( 'needs-human', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', BOT ) ];
	assert.equal( gate( { labels: [ 'risk:medium' ], events } ).tier, 'high' );
} );

test( 'needs-human removed by an approver is gone', () => {
	const events = [ labeled( 'needs-human', BOT, '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', 'Mike-pw' ) ];
	assert.equal( gate( { labels: [ 'risk:medium' ], events } ).tier, 'medium' );
} );

// The labeler reads its rules from the PR's own .github/labeler.yml, so a PR
// could relabel itself. Anything under .github/ is high whatever the labels say.
test( 'a change under .github/ is high even if the labels say low', () => {
	const r = gate( { labels: [ 'risk:low' ], files: [ '.github/labeler.yml', 'README.md' ] } );
	assert.equal( r.tier, 'high' );
	assert.equal( r.ok, false );
} );

test( 'Dependabot dependency-only updates are medium', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'package.json', 'package-lock.json' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'medium' );
} );

test( 'Dependabot action bumps are medium', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ '.github/workflows/checks.yml' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'medium' );
} );

test( 'Dependabot touching anything else stays high', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'package.json', '.github/scripts/risk-gate.mjs' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'high' );
} );

// WPORG.md "Keeping up with WordPress releases" (#124): a PR whose only change
// is the "Tested up to" line of readme.txt is low risk and merges itself once
// the full matrix is green. Anything more stays as the labels say.
const BUMP = '@@ -3,7 +3,7 @@ Tags: cron\n Requires at least: 6.8\n-Tested up to: 7.1\n+Tested up to: 7.2\n Requires PHP: 8.0';

test( 'a WordPress release bump (only the "Tested up to" line) is low', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': BUMP }, events: [], author: BOT, approvers: APPROVERS } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'a readme change beyond the "Tested up to" line stays high', () => {
	const more = BUMP.replace( ' Requires PHP: 8.0', '-Requires PHP: 8.0\n+Requires PHP: 7.4' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': more }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	const words = BUMP.replace( '+Tested up to: 7.2', '+Tested up to: 7.2\n+Now with AI!' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': words }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	const down = BUMP.replace( '-Tested up to: 7.1\n+Tested up to: 7.2', '-Tested up to: 7.2\n+Tested up to: 7.1' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': down }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high', 'only upwards' );
} );

// factory#292: a PR that only moves dev-image pins is low; CI runs the image.
const D1 = 'a'.repeat( 64 );
const D2 = 'b'.repeat( 64 );
const PINS = `@@ -1,3 +1,3 @@\n-most-common=8.3-7.2-45878bda0fd7@sha256:${ D1 }\n+most-common=8.3-7.2-34a955b322f6@sha256:${ D2 }\n oldest-supported=8.0-6.8-45878bda0fd7@sha256:${ D1 }`;

test( 'a dev-image pin bump (only pins.env pin lines) is low', () => {
	const r = decide( { labels: [ 'risk:medium' ], files: [ 'docker/dev/pins.env' ], patches: { 'docker/dev/pins.env': PINS }, events: [], author: BOT, approvers: APPROVERS } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'a pins.env change that adds, drops or renames a setup, or is not a pin, stays as labelled', () => {
	const tier = ( patch, files = [ 'docker/dev/pins.env' ], labels = [ 'risk:medium' ] ) => decide( { labels, files, patches: { 'docker/dev/pins.env': patch }, events: [], author: BOT, approvers: APPROVERS } ).tier;
	assert.equal( tier( PINS.replace( '+most-common=', '+newest=' ) ), 'medium', 'renamed' );
	assert.equal( tier( `${ PINS }\n+extra=x@sha256:${ D1 }` ), 'medium', 'added' );
	assert.equal( tier( PINS.replace( /\n\+most-common=[^\n]+/, '' ) ), 'medium', 'dropped' );
	assert.equal( tier( PINS.replace( `@sha256:${ D2 }`, ':latest' ) ), 'medium', 'not a digest' );
	assert.equal( tier( `${ PINS }\n+# note` ), 'medium', 'a comment' );
	assert.equal( tier( undefined ), 'medium', 'no patch' );
	assert.equal( tier( PINS, [ 'docker/dev/pins.env', 'docker/dev/Dockerfile' ] ), 'medium', 'another file' );
	assert.equal( tier( PINS, undefined, [ 'risk:medium', 'needs-human' ] ), 'high' );
	const by = ( author ) => decide( { labels: [ 'risk:medium' ], files: [ 'docker/dev/pins.env' ], patches: { 'docker/dev/pins.env': PINS }, events: [], author, approvers: APPROVERS } ).tier;
	assert.equal( by( 'Mike-pw' ), 'medium', 'only the agent app' );
	assert.equal( by( 'someone-else' ), 'medium', 'only the agent app' );
	assert.equal( by( 'dependabot[bot]' ), 'medium', 'only the agent app' );
} );

test( 'a release bump with any other file, a missing patch, or needs-human stays high', () => {
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt', 'src/a.php' ], patches: { 'readme.txt': BUMP, 'src/a.php': '@@ -1 +1 @@\n-a\n+b' }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: {}, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	assert.equal( decide( { labels: [ 'risk:high', 'needs-human' ], files: [ 'readme.txt' ], patches: { 'readme.txt': BUMP }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
} );

// #119 item 2: label events run the gate only for the labels it reads
// (risk-gate-labels.yml). That is safe only if no other label can change the
// decision, whoever adds or removes it.
test( 'the gate labels: risk:*, needs-human and the two approvals', () => {
	assert.deepEqual( [ ...GATE_LABELS ].sort(), [ 'lead-approved', 'mike-approved', 'needs-human' ] );
	for ( const name of [ 'risk:low', 'risk:medium', 'risk:high', 'needs-human', 'lead-approved', 'mike-approved' ] ) {
		assert.equal( isGateLabel( name ), true, name );
	}
	for ( const name of [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'legal-impact', 'risk', 'risk-high', 'Risk:high', 'needs-human ', '' ] ) {
		assert.equal( isGateLabel( name ), false, JSON.stringify( name ) );
	}
} );

test( 'no other label changes the decision, added or removed by anyone', () => {
	const others = [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'legal-impact', 'approved', 'supervised' ];
	const scenarios = [
		{ labels: [ 'risk:low' ], files: [ 'README.md' ] },
		{ labels: [ 'risk:medium' ] },
		{ labels: [ 'risk:medium', 'lead-approved' ], events: [ byReviewer( 'lead-approved' ) ] },
		{ labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ] },
		{ labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', BOT ) ] },
		{ labels: [ 'risk:high' ] },
		{ labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] },
		{ labels: [ 'risk:high', 'mike-approved', 'needs-human' ], events: [ labeled( 'needs-human', BOT ), labeled( 'mike-approved', BOT ) ] },
		{ labels: [ 'risk:low' ], files: [ '.github/labeler.yml' ] },
		{ labels: [ 'risk:medium' ], events: [ labeled( 'needs-human', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', BOT ) ] },
	];
	for ( const base of scenarios ) {
		const before = gate( base );
		for ( const actor of [ 'Mike-pw', BOT, 'someone' ] ) {
			const noise = others.flatMap( ( name ) => [ labeled( name, actor, '2026-12-07T12:00:00Z' ), unlabeled( name, actor, '2026-12-07T12:30:00Z' ), labeled( name, actor, '2026-12-07T13:00:00Z' ) ] );
			const after = gate( { ...base, labels: [ ...base.labels, ...others ], events: [ ...( base.events ?? [] ), ...noise ] } );
			assert.deepEqual( after, before, `${ JSON.stringify( base.labels ) } + other labels by ${ actor }` );
		}
	}
} );

// #148: an approval is for the commits it saw. On a new push (synchronize)
// the gate takes the approval labels off and judges the PR without them, like
// GitHub's "dismiss stale approvals".
const approvedHigh = { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] };

test( 'a new push after mike-approved fails, and the label is reset', () => {
	const r = decide( { ...approvedHigh, files: [ 'src/a.php' ], events: approvedHigh.events, author: BOT, approvers: APPROVERS, action: 'synchronize' } );
	assert.equal( r.ok, false );
	assert.match( r.message, /New commits since approval: re-review and re-label/ );
	assert.deepEqual( r.reset, [ 'mike-approved' ] );
} );

test( 'a new push after lead-approved fails too; every approval label goes', () => {
	const r = decide( { labels: [ 'risk:medium', 'lead-approved', 'mike-approved' ], files: [ 'src/a.php' ], events: [ labeled( 'lead-approved', 'Mike-pw' ), labeled( 'mike-approved', 'Mike-pw' ) ], author: BOT, approvers: APPROVERS, action: 'synchronize' } );
	assert.equal( r.ok, false );
	assert.deepEqual( r.reset, [ 'lead-approved', 'mike-approved' ] );
} );

test( 'a new push on a low-risk PR still passes; a stray approval label is reset anyway', () => {
	const r = decide( { labels: [ 'risk:low', 'lead-approved' ], files: [ 'README.md' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ], author: BOT, approvers: APPROVERS, action: 'synchronize' } );
	assert.equal( r.ok, true );
	assert.deepEqual( r.reset, [ 'lead-approved' ] );
} );

test( 'no approval label, nothing to reset; an approval after the push stands, whatever the event', () => {
	assert.deepEqual( decide( { labels: [ 'risk:high' ], files: [ 'src/a.php' ], events: [], author: BOT, approvers: APPROVERS, action: 'synchronize' } ).reset, [] );
	for ( const action of [ 'synchronize', 'opened', 'reopened', 'ready_for_review', 'labeled', 'unlabeled', undefined ] ) {
		const r = decide( { ...approvedHigh, files: [ 'src/a.php' ], author: BOT, approvers: APPROVERS, action, pushedAt: PUSHED } );
		assert.equal( r.ok, true, String( action ) );
		assert.deepEqual( r.reset ?? [], [], String( action ) );
	}
} );

// #148, the lead's review: the reset must not depend on the synchronize run
// finishing. It can be cancelled by a label run in the same concurrency
// group, or fail to remove the label (Dependabot's read-only token, an API
// error). So every run checks the approval against the last push: it counts
// only if it was added after the newest risk-gate.yml run for the head.
test( 'approved, then a push, then a label run (the synchronize run cancelled): fails, and the stale label goes', () => {
	const r = gate( { labels: [ 'risk:high', 'mike-approved', 'needs-human' ], events: [ labeled( 'mike-approved', 'Mike-pw', '2026-12-07T10:00:00Z' ), labeled( 'needs-human', BOT, '2026-12-07T11:00:05Z' ) ], pushedAt: '2026-12-07T11:00:00Z', action: 'labeled' } );
	assert.equal( r.ok, false );
	assert.match( r.message, /New commits since approval: re-review and re-label/ );
	assert.deepEqual( r.reset, [ 'mike-approved' ] );
} );

test( 'approved after the last push: passes, and nothing is reset', () => {
	const r = gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw', '2026-12-07T11:05:00Z' ) ], pushedAt: '2026-12-07T11:00:00Z', action: 'labeled' } );
	assert.equal( r.ok, true );
	assert.deepEqual( r.reset, [] );
} );

test( 'no push time found (no risk-gate.yml run for the head, or the API failed): the approval is stale', () => {
	for ( const pushedAt of [ null, undefined, '' ] ) {
		// decide() itself: the gate() helper fills in a push time for undefined.
		const r = decide( { labels: [ 'risk:medium', 'lead-approved' ], files: [ 'src/a.php' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ], author: BOT, approvers: APPROVERS, pushedAt, action: 'labeled' } );
		assert.equal( r.ok, false, String( pushedAt ) );
		assert.deepEqual( r.reset, [ 'lead-approved' ], String( pushedAt ) );
	}
} );

test( 'the approval\'s latest add counts: re-approved after the push passes', () => {
	const events = [ labeled( 'mike-approved', 'Mike-pw', '2026-12-07T10:00:00Z' ), unlabeled( 'mike-approved', 'github-actions[bot]', '2026-12-07T11:00:10Z' ), labeled( 'mike-approved', 'Mike-pw', '2026-12-07T11:30:00Z' ) ];
	assert.equal( gate( { labels: [ 'risk:high', 'mike-approved' ], events, pushedAt: '2026-12-07T11:00:00Z', action: 'labeled' } ).ok, true );
} );

test( 'a low-risk PR needs no approval, so a missing push time doesn\'t fail it', () => {
	assert.equal( gate( { labels: [ 'risk:low' ], files: [ 'README.md' ], pushedAt: null } ).ok, true );
} );

// #160, the lead's comment: a re-run keeps its event's action, so a re-run of
// a push's own run has action `synchronize`. Only the time decides: for the
// push's first attempt every approval predates the push (the run's
// created_at), and a re-run keeps created_at. Seen on #162: approved at
// 14:30, the 13:53 push run re-run at 15:57, and mike-approved was taken off.
test( 'a re-run of the push\'s own run keeps an approval added after the push', () => {
	const r = decide( { labels: [ 'risk:high', 'mike-approved' ], files: [ '.github/x.yml' ], events: [ labeled( 'mike-approved', 'Mike-pw', '2026-12-09T14:30:00Z' ) ], author: BOT, approvers: APPROVERS, action: 'synchronize', pushedAt: '2026-12-09T13:53:00Z' } );
	assert.equal( r.ok, true );
	assert.deepEqual( r.reset, [] );
	assert.equal( r.state, 'success' );
} );

// #160 part 2: waiting for an approval is pending (yellow), not a failure, so
// a red risk-gate always means a real problem. Pending still blocks merging.
test( 'state: success when it passes, pending when only the approval is missing', () => {
	assert.equal( gate( { labels: [ 'risk:low' ], files: [ 'README.md' ] } ).state, 'success' );
	assert.equal( gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ byReviewer( 'lead-approved' ) ] } ).state, 'success' );
	for ( const labels of [ [ 'risk:medium' ], [ 'risk:high' ], [ 'risk:low', 'needs-human' ], [] ] ) {
		const r = gate( { labels } );
		assert.equal( r.ok, false, JSON.stringify( labels ) );
		assert.equal( r.state, 'pending', JSON.stringify( labels ) );
	}
	assert.match( gate( { labels: [ 'risk:medium' ] } ).title, /^Waiting for the lead$/ );
	assert.match( gate( { labels: [ 'risk:high' ] } ).title, /^Waiting for Mike$/ );
} );

test( 'state: a stale approval taken off leaves the PR waiting, so pending', () => {
	const r = gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw', '2026-12-07T10:00:00Z' ) ], pushedAt: '2026-12-07T11:00:00Z' } );
	assert.deepEqual( r.reset, [ 'mike-approved' ] );
	assert.equal( r.state, 'pending' );
	assert.match( r.message, /New commits since approval/ );
} );

test( 'state: a real problem stays a failure', () => {
	const bot = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', BOT ) ] } );
	assert.equal( bot.state, 'failure' );
	assert.match( bot.title, /lead-approved was added by/ );
	const highByBot = gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', BOT ) ] } );
	assert.equal( highByBot.state, 'failure' );
} );

test( 'state: needs-human removed by someone other than an approver is a failure until Mike approves', () => {
	const events = [ labeled( 'needs-human', BOT, '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', BOT ) ];
	const r = gate( { labels: [ 'risk:low' ], files: [ 'README.md' ], events } );
	assert.equal( r.tier, 'high' );
	assert.equal( r.state, 'failure' );
	assert.match( r.message, /needs-human was removed by 'performant-agent\[bot\]'/ );
	const approved = gate( { labels: [ 'risk:low', 'mike-approved' ], files: [ 'README.md' ], events: [ ...events, labeled( 'mike-approved', 'Mike-pw', '2026-12-07T12:00:00Z' ) ] } );
	assert.equal( approved.state, 'success' );
} );

// Waiting passes the Decide step only when the job posts the risk-gate check
// run itself. A job that is the risk-gate check (Dependabot's runs, a workflow
// from before #160) must fail while waiting, or the PR merges unapproved.
test( 'statusFor: success, pending or failure on the risk-gate context, never neutral or skipped (factory#305)', () => {
	assert.equal( CONTEXT, 'risk-gate' );
	assert.deepEqual( statusFor( { state: 'pending', title: 'Waiting for Mike' }, 'https://x/run' ), { state: 'pending', context: 'risk-gate', description: 'Waiting for Mike', target_url: 'https://x/run' } );
	assert.equal( statusFor( { state: 'success', title: 'Low risk: no approval needed' } ).state, 'success' );
	assert.equal( statusFor( { state: 'failure', title: 'x' } ).state, 'failure' );
	for ( const odd of [ 'neutral', 'skipped', 'error', undefined ] ) {
		assert.equal( statusFor( { state: odd, title: 'x' } ).state, 'failure', String( odd ) );
	}
	assert.equal( statusFor( { state: 'pending', title: 'y'.repeat( 300 ) } ).description.length, 140, 'GitHub caps descriptions at 140' );
	assert.equal( 'target_url' in statusFor( { state: 'pending', title: 'x' }, '' ), false );
} );

test( 'exitCode: the job fails only for a real problem; the status carries pending (factory#305)', () => {
	assert.equal( exitCode( 'success' ), 0 );
	assert.equal( exitCode( 'pending' ), 0 );
	assert.equal( exitCode( 'failure' ), 1 );
	assert.equal( exitCode( undefined ), 1 );
} );

// #35 and #36 together: mike-approved passes medium only when it was added
// after the last push, like lead-approved; a stale one is reset.
test( 'mike-approved on a medium PR: fresh passes, added before the last push is reset', () => {
	const before = new Date( new Date( PUSHED ).getTime() - 60000 ).toISOString();
	const after = new Date( new Date( PUSHED ).getTime() + 60000 ).toISOString();
	const fresh = gate( { labels: [ 'risk:medium', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw', after ) ] } );
	assert.equal( fresh.ok, true );
	const stale = gate( { labels: [ 'risk:medium', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw', before ) ] } );
	assert.equal( stale.ok, false );
	assert.deepEqual( stale.reset, [ 'mike-approved' ] );
	assert.match( stale.message, /New commits since approval/ );
} );

// factory#305: lead-approved is the reviewer app's, never Mike's account acting
// for an agent; a look-alike login or another app doesn't count either.
test( 'lead-approved from Mike\'s account is a failure that says to use mike-approved', () => {
	const r = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ] } );
	assert.equal( r.ok, false );
	assert.equal( r.state, 'failure' );
	assert.match( r.message, /lead-approved was added by 'Mike-pw', not the performant-reviewer app/ );
} );

test( 'addedByReviewer: the app slug and its bot actor, on the last add only', () => {
	assert.equal( REVIEWER_APP, 'performant-reviewer' );
	assert.equal( addedByReviewer( [ byReviewer( 'lead-approved' ) ], 'lead-approved' ), true );
	const otherApp = { ...labeled( 'lead-approved', 'performant-reviewer[bot]' ), performed_via_github_app: { slug: 'performant-agent' } };
	assert.equal( addedByReviewer( [ otherApp ], 'lead-approved' ), false, 'another app' );
	assert.equal( addedByReviewer( [ labeled( 'lead-approved', 'performant-reviewer[bot]' ) ], 'lead-approved' ), true, 'no app on the event: GitHub omits it for installation tokens; the bot actor is the proof' );
	const viaAppAsUser = { ...labeled( 'lead-approved', 'Mike-pw' ), performed_via_github_app: { slug: 'performant-reviewer' } };
	assert.equal( addedByReviewer( [ viaAppAsUser ], 'lead-approved' ), false, 'the app acting for a user' );
	assert.equal( addedByReviewer( [ byReviewer( 'lead-approved', '2026-12-07T09:00:00Z' ), labeled( 'lead-approved', 'Mike-pw' ) ], 'lead-approved' ), false, 'a later add by someone else' );
	assert.equal( addedByReviewer( [], 'lead-approved' ), false );
} );

test( 'high still needs mike-approved: the reviewer app\'s lead-approved is not enough', () => {
	const r = gate( { labels: [ 'risk:high', 'lead-approved' ], events: [ byReviewer( 'lead-approved' ) ] } );
	assert.equal( r.ok, false );
	assert.equal( r.tier, 'high' );
} );

// Factory DECISIONS row 111: before the first release the developer's own
// medium PR merges on green. Everything else waits as before.
test( 'pre-launch: the agent\'s medium PR on an issue needs no approval; nothing else changes', () => {
	const base = { labels: [ 'risk:medium' ], files: [ 'src/Thing.php' ], events: [], approvers: [ 'Mike-pw' ], pushedAt: null };
	const agent = { ...base, author: 'performant-agent[bot]', headRef: 'agent/12-thing', stage: 'pre-launch' };
	const r = decide( agent );
	assert.equal( r.ok, true );
	assert.equal( r.state, 'success' );
	assert.match( r.message, /merges on green/ );
	assert.equal( decide( { ...agent, stage: '' } ).state, 'pending', 'not pre-launch' );
	assert.equal( decide( { ...agent, headRef: 'agent-selftest/gate-1' } ).state, 'pending', 'not an issue branch' );
	assert.equal( decide( { ...agent, author: 'someone' } ).state, 'pending', 'not our agent' );
	assert.equal( decide( { ...agent, author: 'Mike-pw' } ).state, 'pending', 'a person\'s PR is still reviewed' );
	assert.equal( decide( { ...agent, labels: [ 'risk:high' ] } ).state, 'pending', 'high waits for Mike' );
	assert.equal( decide( { ...agent, files: [ '.github/workflows/ci.yml' ] } ).tier, 'high' );
	assert.equal( decide( { ...agent, labels: [ 'risk:medium', 'needs-human' ] } ).state, 'pending', 'needs-human waits for Mike' );
} );
