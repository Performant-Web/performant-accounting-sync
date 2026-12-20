// Copied from Performant-Web/factory. Keeps agent instructions model-neutral (PRINCIPLES.md 14, DECISIONS.md row 38,
// #55): the shared rules live in AGENTS.md, and every CLAUDE.md is only the
// pointer `@AGENTS.md`, so the two can't drift apart. AGENTS.md is high risk
// like CLAUDE.md (RISK.md), so the labeler must say so.
//
// Run from the repo root: node .github/scripts/agent-files.mjs

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';

const SKIP = new Set( [ '.git', 'node_modules', 'vendor', 'research' ] );
const problems = [];

function walk( dir ) {
	for ( const name of readdirSync( dir ) ) {
		if ( SKIP.has( name ) ) {
			continue;
		}
		const path = join( dir, name );
		if ( statSync( path ).isDirectory() ) {
			walk( path );
		} else if ( name === 'CLAUDE.md' ) {
			if ( readFileSync( path, 'utf8' ).trim() !== '@AGENTS.md' ) {
				problems.push( `${ path } must contain only "@AGENTS.md"; move its rules into AGENTS.md.` );
			}
			if ( ! existsSync( join( dirname( path ), 'AGENTS.md' ) ) ) {
				problems.push( `${ path } points to an AGENTS.md that doesn't exist.` );
			}
		}
	}
}

walk( '.' );

if ( ! existsSync( 'AGENTS.md' ) ) {
	problems.push( 'AGENTS.md is missing at the repo root.' );
}

// The risk:high block runs from its key to the next top-level key.
const labeler = existsSync( '.github/labeler.yml' ) ? readFileSync( '.github/labeler.yml', 'utf8' ) : '';
const high = /^risk:high:\n((?:[ \t#].*\n|\n)*)/m.exec( labeler )?.[ 1 ] ?? '';
if ( labeler && ! high.includes( '"AGENTS.md"' ) ) {
	problems.push( '.github/labeler.yml: risk:high must include "AGENTS.md".' );
}

if ( problems.length ) {
	for ( const p of problems ) {
		console.log( `::error::${ p }` );
	}
	process.exit( 1 );
}
console.log( 'Agent files OK: every CLAUDE.md points to AGENTS.md, and AGENTS.md is high risk.' );
