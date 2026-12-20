// The second half of visual-baselines.yml: commits regenerated screenshot
// baselines through GitHub's API, on a PR's branch, or on a new branch with a
// PR when they are for main. Runs with the app's token, so it trusts nothing
// in the folder it is given: only real PNG files under
// tests/e2e/<spec>-snapshots/ are taken, and anything else stops it.
//
//   node visual-baselines.mjs FOLDER
//   env: GH_TOKEN, GITHUB_REPOSITORY, BRANCH, SHA (what was rendered), RUN_URL
import { lstatSync, readFileSync, readdirSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { pathToFileURL } from 'node:url';

export const MAX_FILES = 60;
export const MAX_BYTES = 5 * 1024 * 1024;
export const LABEL = 'update-baselines';

const PATH = /^tests\/e2e\/[A-Za-z0-9][A-Za-z0-9._-]*-snapshots\/[A-Za-z0-9][A-Za-z0-9._-]*\.png$/;
const PNG = Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] );

/** Why a file may not be committed, or null. */
export function refuse( path, bytes ) {
	if ( ! PATH.test( path ) ) {
		return 'not a PNG under tests/e2e/<spec>-snapshots/';
	}
	if ( bytes.length > MAX_BYTES ) {
		return `over ${ MAX_BYTES / 1024 / 1024 } MB`;
	}
	return bytes.subarray( 0, 8 ).equals( PNG ) ? null : 'not a PNG file';
}

/** Every file under a folder, as { path, bytes }; a link or an odd file stops it. */
export function collect( folder ) {
	const files = [];
	const walk = ( dir ) => {
		for ( const name of readdirSync( dir ).sort() ) {
			const full = join( dir, name );
			const path = relative( folder, full ).split( sep ).join( '/' );
			const stat = lstatSync( full );
			if ( stat.isDirectory() ) {
				walk( full );
				continue;
			}
			const bytes = stat.isFile() && stat.size <= MAX_BYTES + 1 ? readFileSync( full ) : null;
			const why = bytes ? refuse( path, bytes ) : 'not a regular file, or too large';
			if ( why ) {
				throw new Error( `${ path }: ${ why }` );
			}
			files.push( { path, bytes } );
		}
	};
	walk( folder );
	if ( files.length > MAX_FILES ) {
		throw new Error( `${ files.length } images, more than ${ MAX_FILES }: look at the run before accepting them` );
	}
	return files;
}

/** The description: each image before and after, at the commits named. */
export function describe( { repo, files, existing, before, after, run } ) {
	const img = ( sha, path ) => `<img width="420" src="https://github.com/${ repo }/blob/${ sha }/${ path }?raw=true">`;
	const rows = files.map( ( { path } ) => `| \`${ path.replace( 'tests/e2e/', '' ) }\` | ${ existing.has( path ) ? img( before, path ) : 'new' } | ${ img( after, path ) } |` );
	return [
		'## What and why',
		'',
		`${ files.length } screenshot baseline${ files.length === 1 ? '' : 's' } made again in the dev image (${ run }). After writing them, the same specs passed against them.`,
		'',
		'**The review is the check:** every difference below must be one a merged change meant to make. If one is not, close this and file the bug.',
		'',
		'| Baseline | Before | After |',
		'| --- | --- | --- |',
		...rows,
	].join( '\n' );
}

async function api( method, path, body ) {
	const res = await fetch( `https://api.github.com/repos/${ process.env.GITHUB_REPOSITORY }${ path }`, {
		method,
		headers: { authorization: `Bearer ${ process.env.GH_TOKEN }`, accept: 'application/vnd.github+json', 'x-github-api-version': '2022-11-28' },
		body: body ? JSON.stringify( body ) : undefined,
	} );
	if ( ! res.ok ) {
		const error = new Error( `${ method } ${ path }: HTTP ${ res.status } ${ ( await res.text() ).slice( 0, 300 ) }` );
		error.status = res.status;
		throw error;
	}
	return res.status === 204 ? null : res.json();
}

async function main() {
	const { GITHUB_REPOSITORY: repo, BRANCH: branch, SHA: sha, RUN_URL: run, GITHUB_RUN_ID: id } = process.env;
	const files = collect( process.argv[ 2 ] );
	const ref = encodeURIComponent( branch ).replaceAll( '%2F', '/' );
	const owner = repo.split( '/' )[ 0 ];
	const [ pr ] = branch === 'main' ? [] : await api( 'GET', `/pulls?state=open&head=${ owner }:${ encodeURIComponent( branch ) }` );
	const done = async ( text ) => {
		console.log( text );
		if ( pr ) {
			await api( 'POST', `/issues/${ pr.number }/comments`, { body: text } );
			await api( 'DELETE', `/issues/${ pr.number }/labels/${ LABEL }` ).catch( ( e ) => {
				if ( e.status !== 404 ) {
					throw e;
				}
			} );
		}
	};
	if ( ! files.length ) {
		return done( `Baselines: nothing to change. Every image still matches ${ sha.slice( 0, 7 ) } (${ run }).` );
	}
	const head = ( await api( 'GET', `/git/ref/heads/${ ref }` ) ).object.sha;
	if ( branch !== 'main' && head !== sha ) {
		return done( `Baselines: not committed. They were made for ${ sha.slice( 0, 7 ) } and the branch has moved on (${ run }). Add the label \`${ LABEL }\` again.` );
	}
	const base = await api( 'GET', `/git/commits/${ sha }` );
	const old = new Set( ( await api( 'GET', `/git/trees/${ sha }?recursive=1` ) ).tree.map( ( t ) => t.path ) );
	const tree = [];
	for ( const { path, bytes } of files ) {
		const blob = await api( 'POST', '/git/blobs', { content: bytes.toString( 'base64' ), encoding: 'base64' } );
		tree.push( { path, mode: '100644', type: 'blob', sha: blob.sha } );
	}
	const next = await api( 'POST', '/git/trees', { base_tree: base.tree.sha, tree } );
	const commit = await api( 'POST', '/git/commits', { message: `Screenshot baselines made again in the dev image (${ files.length })`, tree: next.sha, parents: [ sha ] } );
	const body = describe( { repo, files, existing: old, before: sha, after: commit.sha, run } );
	if ( branch !== 'main' ) {
		await api( 'PATCH', `/git/refs/heads/${ ref }`, { sha: commit.sha, force: false } );
		return done( body );
	}
	const name = `visual-baselines/${ id }`;
	await api( 'POST', '/git/refs', { ref: `refs/heads/${ name }`, sha: commit.sha } );
	const opened = await api( 'POST', '/pulls', { title: 'Screenshot baselines made again in the dev image', head: name, base: 'main', body } );
	console.log( `Opened ${ opened.html_url }` );
}

if ( import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	await main();
}
