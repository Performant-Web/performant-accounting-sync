// The risk-gate decision (RISK.md). risk-gate.yml runs this file as it is on
// the PR's base commit, never the PR's own copy, so a PR cannot change the
// rules it is judged by.
//
//   low    -> pass
//   medium -> pass once `lead-approved` (or `mike-approved`) was added by an approver
//   high   -> pass once `mike-approved` was added by an approver (Mike)
//
// Approvers are the accounts in APPROVERS (Mike's; the lead acts through it).
// The Performant Agent bot is not one, so its labels never approve anything.
// `needs-human` forces high, and only an approver can take it off.
// An approval is for the commits it saw (#148), like GitHub's "dismiss stale
// approvals". Every run checks it against the last push: an approval counts
// only if it was added after the newest risk-gate.yml run for the PR's head
// (those runs fire on opened, synchronize, reopened and ready_for_review, never
// on labels). That doesn't depend on any one run finishing: a push's own run
// can be cancelled by a label run in the same concurrency group, or fail to
// remove the label. Stale approvals are taken off, so people see it, and the
// PR is judged without them until someone re-approves. No push time (no run
// found, an API error) means stale.
// The verdict is success, pending when the only thing missing is the
// approval, or failure for a real problem, such as an approval label from
// someone who isn't an approver, or needs-human taken off by one. The verdict
// is posted as the `risk-gate` commit status, which is the required check
// (factory#305, DECISIONS row 82): pending shows yellow and still blocks the
// merge, and red means a real problem. The job itself fails only on failure.
// A WordPress release bump (only readme.txt's "Tested up to" line, upwards)
// is low: it merges itself once the full matrix is green (WPORG.md, #124).
// So is a dev-image pin bump (only docker/dev/pins.env's pin lines,
// factory#292).

const DEPENDABOT = 'dependabot[bot]';
// The factory's dev-pins job opens pin bumps as the agent app (factory#298).
const PIN_BUMPER = 'performant-agent[bot]';

// The labels decide() reads, besides `risk:*`. No other label, added or
// removed by anyone, can change the decision, so risk-gate-labels.yml runs the
// gate only for these (#119 item 2). Keep its filter in step with this list:
// risk-gate-workflows.test.mjs checks it.
export const GATE_LABELS = Object.freeze( [ 'needs-human', 'lead-approved', 'mike-approved' ] );

const APPROVALS = [ 'lead-approved', 'mike-approved' ];
// risk-gate.yml's STAGE while the plugin has not been submitted to wordpress.org.
export const PRE_LAUNCH = 'pre-launch';

export function isGateLabel( name ) {
	return typeof name === 'string' && ( name.startsWith( 'risk:' ) || GATE_LABELS.includes( name ) );
}
const DEPENDENCY_FILE = /(^|\/)(package(-lock)?\.json|composer\.(json|lock))$|^\.github\/workflows\//;

// When `name` was last added, or null.
function lastAdded( events, name ) {
	const adds = events.filter( ( e ) => e.event === 'labeled' && e.label?.name === name );
	return adds.length ? adds[ adds.length - 1 ].created_at ?? null : null;
}

// Who added `name` last, or null if it was never added.
function lastAdder( events, name ) {
	const adds = events.filter( ( e ) => e.event === 'labeled' && e.label?.name === name );
	return adds.length ? adds[ adds.length - 1 ].actor?.login ?? null : null;
}

// `lead-approved` counts only when the performant-reviewer GitHub App added it
// (review.yml, factory#305): never a label from Mike's account on an agent's
// behalf. The proof is the actor: only the app's own installation token makes
// `performant-reviewer[bot]` the actor of an event, and a bot login is unique
// on GitHub. performed_via_github_app is null on label events made with an
// installation token (seen 12-12), so it is checked only when GitHub sets it.
// Mike approves anything himself with mike-approved.
export const REVIEWER_APP = 'performant-reviewer';
export function addedByReviewer( events, name ) {
	const adds = events.filter( ( e ) => e.event === 'labeled' && e.label?.name === name );
	const last = adds[ adds.length - 1 ];
	if ( ! last || last.actor?.login !== `${ REVIEWER_APP }[bot]` ) {
		return false;
	}
	const app = last.performed_via_github_app;
	return ! app || app.slug === REVIEWER_APP;
}

// Who last removed `name`, if that was someone who isn't an approver; else null.
function removedByOther( events, name, approvers ) {
	const changes = events.filter( ( e ) => ( e.event === 'labeled' || e.event === 'unlabeled' ) && e.label?.name === name );
	const last = changes[ changes.length - 1 ];
	return last?.event === 'unlabeled' && ! approvers.includes( last.actor?.login ) ? last.actor?.login ?? 'unknown' : null;
}

// True when a docker/dev/pins.env patch only moves existing pins: every
// changed line is `<setup>=<tag>@sha256:<digest>`, and the same setups are
// removed and added. The factory's pin-bump job opens these (factory#292).
const PIN = /^[+-]([a-z][a-z0-9-]*)=[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$/;
export function isPinBump( patch ) {
	if ( typeof patch !== 'string' ) {
		return false;
	}
	const changed = patch.split( '\n' ).filter( ( l ) => /^[+-]/.test( l ) && ! /^(\+\+\+|---)/.test( l ) );
	if ( ! changed.length || ! changed.every( ( l ) => PIN.test( l ) ) ) {
		return false;
	}
	const names = ( sign ) => changed.filter( ( l ) => l[ 0 ] === sign ).map( ( l ) => PIN.exec( l )[ 1 ] ).sort().join( ',' );
	return names( '-' ) === names( '+' );
}

// True when a readme.txt patch changes only its "Tested up to" line, to a
// newer version.
export function isTestedUpToBump( patch ) {
	if ( typeof patch !== 'string' ) {
		return false;
	}
	const changed = patch.split( '\n' ).filter( ( l ) => /^[+-]/.test( l ) && ! /^(\+\+\+|---)/.test( l ) );
	const from = changed.length === 2 && /^-Tested up to:\s*(\d+)\.(\d+)(\.\d+)?\s*$/.exec( changed[ 0 ] );
	const to = changed.length === 2 && /^\+Tested up to:\s*(\d+)\.(\d+)(\.\d+)?\s*$/.exec( changed[ 1 ] );
	if ( ! from || ! to ) {
		return false;
	}
	const [ a, b ] = [ [ +from[ 1 ], +from[ 2 ] ], [ +to[ 1 ], +to[ 2 ] ] ];
	return b[ 0 ] > a[ 0 ] || ( b[ 0 ] === a[ 0 ] && b[ 1 ] > a[ 1 ] );
}

export function decide( { labels: given, files, patches = {}, events, author, approvers, pushedAt, stage = '', headRef = '' } ) {
	// Approvals not added after the last push go, and the PR is judged without
	// them. On a push's own run that is every approval present. Only the time
	// decides, never the event: a re-run keeps its event's action (a push's
	// run re-run after an approval is still `synchronize`) and its created_at
	// (#160, the lead's comment).
	const pushed = pushedAt ? new Date( pushedAt ) : null;
	const stale = ( a ) => {
		const added = lastAdded( events, a );
		return ! pushed || ! added || new Date( added ) <= pushed;
	};
	const reset = APPROVALS.filter( ( a ) => given.includes( a ) && stale( a ) );
	const labels = given.filter( ( l ) => ! reset.includes( l ) );
	const r = judge( { labels, files, patches, events, author, approvers, stage, headRef } );
	if ( reset.length && ! r.ok ) {
		r.message = `New commits since approval: re-review and re-label (${ reset.join( ', ' ) } removed). ${ r.message }`;
	}
	r.state = r.ok ? 'success' : r.state;
	return { ...r, reset };
}

function judge( { labels, files, patches, events, author, approvers, stage, headRef } ) {
	const has = ( name ) => labels.includes( name );
	const remover = has( 'needs-human' ) ? null : removedByOther( events, 'needs-human', approvers );
	const needsHuman = has( 'needs-human' ) || !! remover;

	let tier;
	if ( has( 'risk:high' ) || needsHuman ) {
		tier = 'high';
	} else if ( has( 'risk:medium' ) ) {
		tier = 'medium';
	} else if ( has( 'risk:low' ) ) {
		tier = 'low';
	} else {
		tier = 'medium';
	}

	// The labeler reads .github/labeler.yml from the PR itself, so a PR that
	// changes anything under .github/ is high whatever its labels say.
	if ( files.some( ( f ) => f.startsWith( '.github/' ) ) ) {
		tier = 'high';
	}

	// Dependabot updates that only touch dependency files or workflow action
	// versions are routine: the lead reviews them (RISK.md).
	if ( author === DEPENDABOT && ! needsHuman && files.length && files.every( ( f ) => DEPENDENCY_FILE.test( f ) ) ) {
		tier = 'medium';
	}

	if ( ! needsHuman && files.length === 1 && files[ 0 ] === 'readme.txt' && isTestedUpToBump( patches[ 'readme.txt' ] ) ) {
		tier = 'low';
	}

	// A dev-image pin bump from the factory's job: CI runs the new image, so green
	// is the review. Anyone else's pins.env change stays as labelled.
	if ( author === PIN_BUMPER && ! needsHuman && files.length === 1 && files[ 0 ] === 'docker/dev/pins.env' && isPinBump( patches[ 'docker/dev/pins.env' ] ) ) {
		tier = 'low';
	}

	// Before the plugin's first release (factory DECISIONS row 111): the
	// developer's own medium PR on an issue (our agent's account, a branch named
	// agent/<issue>-…) merges on green, and the review follows the merge. Nobody
	// else's PR, no fork's, and nothing high or needs-human gets this.
	if ( tier === 'medium' && stage === PRE_LAUNCH && author === PIN_BUMPER && /^agent\/\d+-/.test( headRef ) ) {
		const message = 'Medium risk, before the first release: merges on green; the review follows the merge (factory DECISIONS row 111).';
		return { tier, ok: true, state: 'success', title: 'Medium risk, before the first release: no approval needed', message };
	}

	// Mike outranks the lead, so mike-approved also passes medium (#160, the
	// lead's comment). High needs mike-approved.
	const accepted = { medium: [ 'lead-approved', 'mike-approved' ], high: [ 'mike-approved' ] }[ tier ];
	if ( ! accepted ) {
		return { tier, ok: true, state: 'success', title: 'Low risk: no approval needed', message: 'Low risk: no approval needed.' };
	}
	const waiting = tier === 'medium' ? "Medium risk: waiting for the lead's review (label lead-approved, or mike-approved)." : 'High risk: waiting for Mike (label mike-approved).';
	const present = accepted.filter( has );
	if ( ! present.length ) {
		if ( remover ) {
			const message = `needs-human was removed by '${ remover }', not ${ approvers.join( ' or ' ) }, so it still counts: the PR is high risk. Put needs-human back, or Mike approves with mike-approved.`;
			return { tier, ok: false, state: 'failure', title: message, message };
		}
		return { tier, ok: false, state: 'pending', title: tier === 'medium' ? 'Waiting for the lead' : 'Waiting for Mike', message: waiting };
	}
	// mike-approved counts from an approver, lead-approved only from the
	// reviewer app; otherwise name the first label that didn't count.
	const counts = ( a ) => ( a === 'lead-approved' ? addedByReviewer( events, a ) : approvers.includes( lastAdder( events, a ) ) );
	const approved = present.find( counts );
	if ( ! approved ) {
		const who = present[ 0 ] === 'lead-approved' ? `the ${ REVIEWER_APP } app` : approvers.join( ' or ' );
		const message = `${ present[ 0 ] } was added by '${ lastAdder( events, present[ 0 ] ) }', not ${ who }.`;
		return { tier, ok: false, state: 'failure', title: message, message };
	}
	const message = approved === 'mike-approved' ? 'Approved by Mike.' : 'Approved by the lead.';
	return { tier, ok: true, state: 'success', title: message.slice( 0, -1 ), message };
}

// The required check is the `risk-gate` commit status this posts (factory#305),
// not the job, so the job fails only for a real problem: waiting is pending,
// and pending blocks the merge just as failure does. Anything unknown fails.
export function exitCode( state ) {
	return state === 'success' || state === 'pending' ? 0 : 1;
}

// The `risk-gate` commit status for a verdict. Only success, pending and
// failure: never neutral or skipped, which required checks treat as passing.
export const CONTEXT = 'risk-gate';
export function statusFor( r, targetUrl ) {
	const state = [ 'success', 'pending' ].includes( r.state ) ? r.state : 'failure';
	const text = String( r.title || r.message || state ).replace( /\s+/g, ' ' ).trim();
	return {
		state,
		context: CONTEXT,
		description: text.length > 140 ? `${ text.slice( 0, 139 ) }…` : text,
		...( targetUrl ? { target_url: targetUrl } : {} ),
	};
}

// Posts the status on the head commit. Throws if GitHub refuses, so the job
// fails and the "Deciding…" pending status stays: never a stale success.
async function postStatus( sha, body ) {
	const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/statuses/${ sha }`, {
		method: 'POST',
		headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json' },
		body: JSON.stringify( body ),
	} );
	if ( ! res.ok ) {
		throw new Error( `POST statuses/${ sha }: ${ res.status } ${ await res.text() }` );
	}
}

async function api( path ) {
	const out = [];
	for ( let page = 1; ; page++ ) {
		const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/${ path }${ path.includes( '?' ) ? '&' : '?' }per_page=100&page=${ page }`, {
			headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json' },
		} );
		if ( ! res.ok ) {
			throw new Error( `GET ${ path }: ${ res.status } ${ await res.text() }` );
		}
		const items = await res.json();
		out.push( ...items );
		if ( items.length < 100 ) {
			return out;
		}
	}
}

// Takes a label off the PR. A read-only token (Dependabot's runs) can't: the
// gate still fails, since decide() judged the PR without the label.
async function removeLabel( name ) {
	const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/issues/${ process.env.PR }/labels/${ encodeURIComponent( name ) }`, {
		method: 'DELETE',
		headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json' },
	} );
	if ( ! res.ok && res.status !== 404 ) {
		console.log( `::warning::Couldn't remove ${ name }: ${ res.status }. Remove it by hand before re-approving.` );
	}
}

// When the PR's head was last pushed, as GitHub saw it (committer dates can be
// forged): the newest risk-gate.yml run for the head. Null if there is none or
// the API fails, which makes every approval stale.
async function pushedAt( head ) {
	try {
		const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/actions/workflows/risk-gate.yml/runs?head_sha=${ head }&per_page=100`, {
			headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json' },
		} );
		if ( ! res.ok ) {
			console.log( `::warning::Couldn't read risk-gate.yml's runs: ${ res.status }. Approvals count as stale.` );
			return null;
		}
		const times = ( await res.json() ).workflow_runs.map( ( r ) => r.created_at ).sort();
		return times.at( -1 ) ?? null;
	} catch ( e ) {
		console.log( `::warning::Couldn't read risk-gate.yml's runs: ${ e.message }. Approvals count as stale.` );
		return null;
	}
}

async function main() {
	const { PR, AUTHOR, APPROVERS, HEAD_SHA, GITHUB_STEP_SUMMARY } = process.env;
	const [ labels, changed, events, pushed ] = await Promise.all( [
		api( `issues/${ PR }/labels` ).then( ( l ) => l.map( ( x ) => x.name ) ),
		api( `pulls/${ PR }/files` ),
		api( `issues/${ PR }/events` ),
		pushedAt( HEAD_SHA ),
	] );
	const files = changed.map( ( x ) => x.filename );
	const patches = Object.fromEntries( changed.filter( ( x ) => typeof x.patch === 'string' ).map( ( x ) => [ x.filename, x.patch ] ) );
	const r = decide( { labels, files, patches, events, author: AUTHOR, approvers: APPROVERS.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean ), pushedAt: pushed, stage: process.env.STAGE ?? '', headRef: process.env.HEAD_REF ?? '' } );
	console.log( `Last push (newest risk-gate.yml run for ${ HEAD_SHA }): ${ pushed ?? 'none found' }` );
	console.log( `Risk tier: ${ r.tier }` );
	for ( const name of r.reset ) {
		console.log( `${ name } was added before the last push: removing it.` );
		await removeLabel( name );
	}
	const { appendFileSync } = await import( 'node:fs' );
	if ( GITHUB_STEP_SUMMARY ) {
		appendFileSync( GITHUB_STEP_SUMMARY, `### Risk tier: ${ r.tier }\n\n${ r.message }\n` );
	}
	const { GITHUB_SERVER_URL, GITHUB_RUN_ID, RISK_GATE_POSTED } = process.env;
	const status = statusFor( r, GITHUB_RUN_ID ? `${ GITHUB_SERVER_URL || 'https://github.com' }/${ process.env.REPO }/actions/runs/${ GITHUB_RUN_ID }` : '' );
	await postStatus( HEAD_SHA, status );
	if ( RISK_GATE_POSTED ) {
		// Tells the workflow's fallback step that this run posted the verdict.
		appendFileSync( RISK_GATE_POSTED, `${ status.state }\n` );
	}
	console.log( `Posted ${ CONTEXT }: ${ status.state } (${ status.description })` );
	process.exitCode = exitCode( r.state );
	if ( r.state === 'success' ) {
		console.log( r.message );
	} else if ( r.state === 'pending' ) {
		const clean = ( v ) => String( v ).replace( /[\r\n]+/g, ' ' ).replace( /::/g, ': ' );
		console.log( `::notice title=${ clean( r.title ).replace( /,/g, ';' ) }::${ clean( r.message ) }` );
	} else {
		// The annotation is what the PR shows: its title says whether the gate
		// only waits for an approval or found a problem.
		const clean = ( v ) => String( v ).replace( /[\r\n]+/g, ' ' ).replace( /::/g, ': ' );
		console.log( `::error title=${ clean( r.title ).replace( /,/g, ';' ) }::${ clean( r.message ) }` );
	}
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	await main();
}
