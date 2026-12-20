// Labels community issues and PRs (from people outside the team) `triage`
// (factory#259), so the team reads them first. Decides from the author alone
// (author_association, login and their permission on the repo), never from
// the text. Runs from the default branch (triage.yml), never on PR code.
// Usage: GH_TOKEN=... REPO=owner/name [DRY_RUN=true] node .github/scripts/triage.mjs
//
// author_association is not enough here. The event payload board.yml reads
// says MEMBER for the team, but the issues list this script reads with the
// workflow's token says CONTRIBUTOR for a member whose org membership is
// private, so the hourly pass labelled the team's own PRs (cm#48-#50). So the
// team is also an allowlist, and anyone else with write access to the repo
// counts as the team too (the collaborator permission API sees private
// membership).
export const TRUSTED_ASSOCIATIONS = [ 'OWNER', 'MEMBER', 'COLLABORATOR' ];
// Bots installed on the org report author_association NONE.
// performant-reviewer[bot] files review findings on merged PRs (ci#50): the
// team's own review, which the planner must be able to read.
export const TRUSTED_BOTS = [ 'performant-agent[bot]', 'performant-reviewer[bot]', 'dependabot[bot]', 'github-actions[bot]' ];
// The team's accounts, trusted whatever the API reports about them.
export const TEAM = [ 'Mike-pw' ];
// Repo permissions that make an author part of the team.
export const TEAM_PERMISSIONS = [ 'admin', 'maintain', 'write' ];

// `permission` is the author's repo permission when it was looked up
// (`admin`, `maintain`, `write`, `triage`, `read` or `none`).
export function trusted( item, permission ) {
	return (
		TRUSTED_ASSOCIATIONS.includes( item.author_association ) ||
		TRUSTED_BOTS.includes( item.user?.login ) ||
		TEAM.includes( item.user?.login ) ||
		TEAM_PERMISSIONS.includes( permission )
	);
}

export function needsTriage( item, permission ) {
	return ! trusted( item, permission ) && ! ( item.labels ?? [] ).some( ( l ) => l.name === 'triage' );
}

// The permission lookup only for items that would otherwise get triage, once
// per author. A lookup that fails counts as no permission: the item gets
// triage, which a person can take off, rather than skipping review.
export async function itemsToTriage( items, permissionOf ) {
	const cache = new Map();
	const out = [];
	for ( const item of items ) {
		if ( ! needsTriage( item ) ) {
			continue;
		}
		const login = item.user?.login ?? '';
		if ( ! cache.has( login ) ) {
			cache.set( login, await permissionOf( login ).catch( () => 'none' ) );
		}
		if ( needsTriage( item, cache.get( login ) ) ) {
			out.push( item );
		}
	}
	return out;
}

async function main() {
	const { GH_TOKEN, REPO } = process.env;
	const dryRun = process.env.DRY_RUN === 'true';
	const api = ( path, init = {} ) =>
		fetch( `https://api.github.com/repos/${ REPO }${ path }`, {
			...init,
			headers: { authorization: `Bearer ${ GH_TOKEN }`, accept: 'application/vnd.github+json', 'x-github-api-version': '2022-11-28' },
		} ).then( async ( r ) => {
			if ( ! r.ok ) {
				throw new Error( `${ init.method ?? 'GET' } ${ path }: ${ r.status }` );
			}
			return r.json();
		} );
	let labelled = 0;
	for ( let page = 1; ; page++ ) {
		const items = await api( `/issues?state=open&per_page=100&page=${ page }` );
		const permissionOf = ( login ) => api( `/collaborators/${ encodeURIComponent( login ) }/permission` ).then( ( r ) => r.permission );
		for ( const item of await itemsToTriage( items, permissionOf ) ) {
			if ( ! dryRun ) {
				await api( `/issues/${ item.number }/labels`, { method: 'POST', body: JSON.stringify( { labels: [ 'triage' ] } ) } );
			}
			console.log( `triage${ dryRun ? ' (dry run)' : '' }: #${ item.number } (${ item.pull_request ? 'PR' : 'issue' } by ${ item.user.login }, ${ item.author_association })` );
			labelled++;
		}
		if ( items.length < 100 ) {
			break;
		}
	}
	console.log( `${ labelled } item(s) ${ dryRun ? 'would be ' : '' }labelled triage.` );
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	main().catch( ( e ) => {
		console.error( `::error::${ e.message }. Re-run the triage workflow; if it fails again, check the token's issues and pull-requests write permission.` );
		process.exit( 1 );
	} );
}
