// Community contributions on a public repo (factory#259): issues and PRs from
// people outside the team are labelled `triage` from the author alone, join the
// board after the team reads them, and no workflow runs a contribution's code
// with our token. Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';

import { itemsToTriage, needsTriage, TEAM, TRUSTED_ASSOCIATIONS, TRUSTED_BOTS, trusted } from './triage.mjs';

const dir = new URL( '../workflows/', import.meta.url );
const workflows = readdirSync( dir ).filter( ( f ) => f.endsWith( '.yml' ) ).map( ( f ) => [ f, readFileSync( new URL( f, dir ), 'utf8' ) ] );
const item = ( author_association, login = 'someone', labels = [] ) => ( { author_association, user: { login }, labels } );

test( 'the team and our bots skip triage; community issues and PRs get it once', () => {
	for ( const a of [ 'OWNER', 'MEMBER', 'COLLABORATOR' ] ) {
		assert.ok( ! needsTriage( item( a ) ), a );
	}
	for ( const bot of [ 'performant-agent[bot]', 'dependabot[bot]' ] ) {
		assert.ok( ! needsTriage( item( 'NONE', bot ) ), bot );
	}
	for ( const a of [ 'NONE', 'CONTRIBUTOR', 'FIRST_TIME_CONTRIBUTOR', 'FIRST_TIMER', 'MANNEQUIN' ] ) {
		assert.ok( needsTriage( item( a ) ), `${ a } gets triage` );
	}
	assert.ok( ! needsTriage( item( 'NONE', 'someone', [ { name: 'triage' } ] ) ), 'labelled once, not again' );
	assert.ok( ! trusted( item( 'NONE', 'performant-agent' ) ), 'a user named like our bot is not the bot' );
} );

// cm#48-#50: the hourly pass read the team's PRs as CONTRIBUTOR (the issues
// list, read with the workflow's token, doesn't see private org membership)
// and labelled them triage. The team is trusted however the API reports it.
test( 'the hourly pass never labels the team: allowlist first, then repo permission', async () => {
	assert.ok( TEAM.includes( 'Mike-pw' ) );
	const mike = { number: 48, author_association: 'CONTRIBUTOR', user: { login: 'Mike-pw' }, labels: [] };
	const helper = { number: 60, author_association: 'CONTRIBUTOR', user: { login: 'helper' }, labels: [] };
	const stranger = { number: 61, author_association: 'NONE', user: { login: 'stranger' }, labels: [] };
	const asked = [];
	const permissionOf = async ( login ) => {
		asked.push( login );
		return { helper: 'write', stranger: 'read' }[ login ] ?? 'none';
	};
	const out = await itemsToTriage( [ mike, helper, stranger, { ...stranger, number: 62 } ], permissionOf );
	assert.deepEqual( out.map( ( i ) => i.number ), [ 61, 62 ], 'Mike-pw and a writer are the team; a reader is not' );
	assert.deepEqual( asked, [ 'helper', 'stranger' ], 'no lookup for the allowlist, and one per author' );
	assert.equal( trusted( stranger, 'maintain' ), true );
	const failing = await itemsToTriage( [ stranger ], async () => {
		throw new Error( '403' );
	} );
	assert.deepEqual( failing.map( ( i ) => i.number ), [ 61 ], 'a failed lookup still gets triage: a person can take it off' );
} );

test( 'no workflow runs a contribution\'s code with our token: no pull_request_target, issue_comment or workflow_run', () => {
	for ( const [ f, yml ] of workflows ) {
		assert.doesNotMatch( yml, /^\s*(pull_request_target|issue_comment|workflow_run)\s*:/m, `${ f }: these triggers run with our secrets on events anyone can start` );
	}
} );

test( 'the board adds the team\'s and our bots\' items itself, from the same lists as triage', () => {
	const board = workflows.find( ( [ f ] ) => f === 'board.yml' )[ 1 ];
	const lists = [ ...board.matchAll( /fromJSON\('(\[.*?\])'\)/g ) ].map( ( m ) => JSON.parse( m[ 1 ] ) );
	assert.deepEqual( lists[ 0 ], TRUSTED_ASSOCIATIONS );
	for ( const bot of lists[ 1 ] ) {
		assert.ok( TRUSTED_BOTS.includes( bot ), `${ bot } is trusted by triage too` );
	}
} );

test( 'triage reads no item text and runs no PR code', () => {
	const yml = workflows.find( ( [ f ] ) => f === 'triage.yml' )[ 1 ];
	assert.doesNotMatch( yml, /github\.event\.(issue|pull_request)\.(title|body)/ );
	assert.doesNotMatch( yml, /^\s*pull_request\s*:/m, 'fork PRs are labelled by the scheduled pass, not on PR events' );
	const src = readFileSync( new URL( './triage.mjs', import.meta.url ), 'utf8' );
	assert.doesNotMatch( src, /\.(title|body)\b/ );
} );

// The reviewer app files review findings on merged PRs (ci#50). GitHub reports
// its association as NONE; its issues are the team's, so the planner reads them.
test( 'the reviewer app\'s review finding is not sent to triage', async () => {
	const { needsTriage } = await import( './triage.mjs' );
	const finding = { author_association: 'NONE', user: { login: 'performant-reviewer[bot]' }, labels: [ { name: 'review-finding' } ] };
	assert.equal( needsTriage( finding, 'none' ), false );
	assert.equal( needsTriage( { ...finding, user: { login: 'someone-else' } }, 'none' ), true );
} );
