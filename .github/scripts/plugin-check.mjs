// Plugin Check's results, read the way CI's wordpress/plugin-check-action
// reads them: `wp plugin check --format=json` prints a "FILE: <path>" line,
// then a JSON array of that file's results. An ERROR fails, a WARNING doesn't
// (the action's default, strict off). bin/check --full runs this on the
// distributable, so a local pass means CI's plugin-check job passes too
// (factory#301: 4 of 10 runs passed locally and failed it).
//
//   node .github/scripts/plugin-check.mjs RESULTS   prints the problems and a
//   count line, exits 1 on any error.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/** [{ file, line, type, code, message }] from the results text. */
export function parse( text ) {
	const found = [];
	const lines = text.split( '\n' );
	for ( let i = 0; i < lines.length - 1; i++ ) {
		if ( ! lines[ i ].startsWith( 'FILE: ' ) ) {
			continue;
		}
		const file = lines[ i ].slice( 6 ).trim();
		for ( const r of JSON.parse( lines[ ++i ] ) || [] ) {
			found.push( { file, line: r.line, type: r.type, code: r.code, message: r.message } );
		}
	}
	return found;
}

/** The counts and the first error, for bin/check's one-line summary. */
export function summarize( found ) {
	const errors = found.filter( ( r ) => r.type === 'ERROR' );
	const warnings = found.filter( ( r ) => r.type !== 'ERROR' );
	const first = errors[ 0 ] ?? null;
	return {
		errors: errors.length,
		warnings: warnings.length,
		first: first ? `${ first.file }:${ first.line } ${ first.code }` : '',
	};
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	const found = parse( readFileSync( process.argv[ 2 ], 'utf8' ) );
	for ( const r of found ) {
		console.log( `${ r.type } ${ r.file }:${ r.line } ${ r.code } ${ String( r.message ).slice( 0, 200 ) }` );
	}
	const s = summarize( found );
	console.log( `plugin check: ${ s.errors } error(s), ${ s.warnings } warning(s)${ s.first ? `; first: ${ s.first }` : '' }` );
	process.exit( s.errors ? 1 : 0 );
}
