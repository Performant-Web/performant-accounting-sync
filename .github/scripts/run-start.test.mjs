// What a run needs before it can start: its images, and its issue back when it
// never started (12-16: Docker Hub refused the runners for 25 minutes, and each
// run that died held its issue for three hours). Run: node --test '.github/scripts/*.test.mjs'
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const read = ( name ) => readFileSync( new URL( name, import.meta.url ), 'utf8' );
const path = ( name ) => fileURLToPath( new URL( name, import.meta.url ) );

/** Run a script with stand-ins for these commands (bash bodies), first on PATH. */
function run( script, commands, env = {} ) {
	const bin = mkdtempSync( join( tmpdir(), 'bin-' ) );
	for ( const [ name, body ] of Object.entries( commands ) ) {
		writeFileSync( join( bin, name ), `#!/usr/bin/env bash\n${ body }\n` );
		chmodSync( join( bin, name ), 0o755 );
	}
	return { bin, ...spawnSync( 'bash', [ script ], { encoding: 'utf8', env: { ...process.env, PATH: `${ bin }:${ process.env.PATH }`, BIN: bin, ...env } } ) };
}

test( 'docker-mirror.sh keeps the daemon\'s other settings, restarts Docker, and never fails a job', () => {
	const commands = { docker: 'cat "$BIN/up" 2>/dev/null || true', sudo: 'if [ "$1" = systemctl ]; then echo "[https://mirror.gcr.io]" > "$BIN/up"; else "$@"; fi' };
	const config = join( mkdtempSync( join( tmpdir(), 'daemon-' ) ), 'daemon.json' );
	writeFileSync( config, '{ "cgroup-parent": "/actions_job" }' );
	const set = run( path( './docker-mirror.sh' ), commands, { GITHUB_ACTIONS: 'true', DOCKER_DAEMON_JSON: config } );
	assert.equal( set.status, 0, set.stderr );
	assert.deepEqual( JSON.parse( readFileSync( config, 'utf8' ) ), { 'cgroup-parent': '/actions_job', 'registry-mirrors': [ 'https://mirror.gcr.io' ] } );
	assert.match( set.stdout, /Docker Hub mirror: \[https:\/\/mirror\.gcr\.io\]/ );

	const fresh = join( mkdtempSync( join( tmpdir(), 'daemon-' ) ), 'daemon.json' );
	run( path( './docker-mirror.sh' ), commands, { GITHUB_ACTIONS: 'true', DOCKER_DAEMON_JSON: fresh } );
	assert.deepEqual( JSON.parse( readFileSync( fresh, 'utf8' ) ), { 'registry-mirrors': [ 'https://mirror.gcr.io' ] }, 'no config yet' );

	const broken = run( path( './docker-mirror.sh' ), { docker: 'exit 1', sudo: 'exit 1' }, { GITHUB_ACTIONS: 'true', DOCKER_DAEMON_JSON: config } );
	assert.equal( broken.status, 0 );
	assert.match( broken.stdout, /::warning::/ );

	const local = run( path( './docker-mirror.sh' ), { docker: 'exit 1', sudo: 'touch "$BIN/touched"' }, { GITHUB_ACTIONS: '' } );
	assert.equal( local.status, 0 );
	assert.throws( () => readFileSync( join( local.bin, 'touched' ) ), 'nothing outside CI' );
} );

test( 'dev-image.sh uses the mirror and tries each pull three times', () => {
	const sh = read( './dev-image.sh' );
	assert.match( sh, /docker-mirror\.sh"\n/ );
	assert.doesNotMatch( sh.replace( /^pull\(\) \{[\s\S]*?^\}/m, '' ), /docker pull/, 'every pull goes through pull()' );
	const fn = /^pull\(\) \{[\s\S]*?^\}/m.exec( sh )[ 0 ];
	const script = join( mkdtempSync( join( tmpdir(), 'pull-' ) ), 'pull.sh' );
	writeFileSync( script, `set -euo pipefail\n${ fn }\npull some:image\n` );
	const count = 'echo x >> "$BIN/tries"; [ "$(wc -l < "$BIN/tries")" -ge ';
	const second = run( script, { docker: `${ count }2 ]`, sleep: 'exit 0' } );
	assert.equal( second.status, 0 );
	const never = run( script, { docker: `${ count }9 ]`, sleep: 'exit 0' } );
	assert.equal( never.status, 1 );
	assert.equal( readFileSync( join( never.bin, 'tries' ), 'utf8' ), 'x\nx\nx\n' );
} );

test( 'developer.yml pulls the images first, and a run whose agent never started gives its issue back', () => {
	const yml = read( '../workflows/developer.yml' );
	const pulls = yml.indexOf( '.github/scripts/dev-image.sh most-common' );
	assert.ok( pulls > 0 && pulls < yml.indexOf( '_factory/.github/agent/dev-setup.sh' ), 'images, then the stack' );
	assert.match( yml, /- name: Agent\n {8}id: agent\n/ );
	const step = /- name: Report a failed run\n[\s\S]*?(?=\n\n)/.exec( yml )[ 0 ];
	assert.match( step, /AGENT: \$\{\{ steps\.agent\.outcome \}\}/ );
	const script = join( mkdtempSync( join( tmpdir(), 'report-' ) ), 'report.sh' );
	writeFileSync( script, /run: \|\n([\s\S]*)$/.exec( step )[ 1 ] );
	const calls = ( AGENT, MODE ) => run( script, { gh: 'echo "$*" | head -n 1' }, { AGENT, MODE, ISSUE_NUMBER: '7', TARGET: 'o/r', RUN_URL: 'URL' } ).stdout;
	assert.match( calls( 'skipped', 'new' ), /issue edit 7 -R o\/r --remove-label agent-working/ );
	assert.match( calls( '', 'new' ), /--remove-label agent-working/ );
	assert.doesNotMatch( calls( 'failure', 'new' ), /--remove-label/, 'the agent ran: a person looks' );
	assert.doesNotMatch( calls( 'skipped', 'resume' ), /--remove-label/, 'a follow-up\'s PR holds the issue' );
} );

test( 'ci.yml\'s Plugin Check, which pulls wp-env\'s images, uses the mirror too', () => {
	const yml = read( '../workflows/ci.yml' );
	const mirror = yml.indexOf( 'run: .github/scripts/docker-mirror.sh' );
	assert.ok( mirror > 0 && mirror < yml.indexOf( 'uses: wordpress/plugin-check-action@' ) );
} );
