// Re-runs the PR head's newest risk-gate.yml run, for risk-gate-labels.yml
// (#160 part 1).
//
// A gate label (risk:*, needs-human, lead-approved, mike-approved) can change
// the verdict, but the label job reports nothing itself: it re-runs
// risk-gate.yml's run for the head, which reads the labels as they are now and
// posts the one risk-gate commit status. A re-run keeps the run's created_at,
// which risk-gate.mjs takes as the push time (#148), so an approval added
// after the push stands.
//
// If that run is still going it may have read the labels before this one was
// added, so this waits for it to finish, then re-runs it.
// Run from the PR's base commit, like risk-gate.mjs.

export function newestRun( runs ) {
	return ( runs ?? [] ).slice().sort( ( a, b ) => new Date( b.created_at ) - new Date( a.created_at ) || b.id - a.id )[ 0 ] ?? null;
}

const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

async function gh( method, path ) {
	const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/${ path }`, {
		method,
		headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28' },
	} );
	if ( ! res.ok ) {
		throw new Error( `${ method } ${ path }: ${ res.status } ${ await res.text() }` );
	}
	return res.status === 201 || res.status === 204 ? null : res.json();
}

async function main() {
	// The head now, not the event's: a push since the label has its own run.
	const { head } = await gh( 'GET', `pulls/${ process.env.PR }` );
	const deadline = Date.now() + 4 * 60 * 1000;
	let missing = 0;
	for ( ;; ) {
		const { workflow_runs: runs } = await gh( 'GET', `actions/workflows/risk-gate.yml/runs?head_sha=${ head.sha }&per_page=100` );
		const run = newestRun( runs );
		if ( ! run ) {
			// GitHub creates a push's run a few seconds after the push.
			if ( ++missing > 3 ) {
				console.log( `::warning::No risk-gate.yml run for ${ head.sha }, so there is nothing to re-run. GitHub runs no workflows for a head commit with a skip-CI string: push again, or close and reopen the PR.` );
				return;
			}
		} else if ( run.status === 'completed' ) {
			await gh( 'POST', `actions/runs/${ run.id }/rerun` );
			console.log( `Re-running ${ run.html_url } (attempt ${ run.run_attempt + 1 }, created ${ run.created_at }) for ${ head.sha }.` );
			return;
		} else {
			console.log( `${ run.html_url } is ${ run.status }: waiting for it to finish.` );
		}
		if ( Date.now() > deadline ) {
			throw new Error( `risk-gate.yml's run for ${ head.sha } didn't finish within 4 minutes, so it wasn't re-run. Re-run it by hand.` );
		}
		await sleep( 10000 );
	}
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	await main();
}
