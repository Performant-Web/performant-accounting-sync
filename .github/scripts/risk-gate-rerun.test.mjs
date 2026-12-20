// Unit tests for risk-gate-rerun.mjs (#160 part 1). Run: node --test '.github/scripts/*.test.mjs'
//
// A gate label event re-runs the head's newest risk-gate.yml run instead of
// reporting a result of its own, so there is one risk-gate verdict per head
// and it always comes from risk-gate.yml. A re-run keeps the run's created_at,
// which the gate takes as the push time (#148).
import assert from 'node:assert/strict';
import { test } from 'node:test';

import { newestRun } from './risk-gate-rerun.mjs';

const run = ( id, created_at, status = 'completed' ) => ( { id, created_at, status } );

test( 'newestRun: the run created last, which is the head\'s last push', () => {
	assert.equal( newestRun( [] ), null );
	assert.equal( newestRun( undefined ), null );
	assert.equal( newestRun( [ run( 1, '2026-12-09T10:00:00Z' ), run( 3, '2026-12-09T12:00:00Z' ), run( 2, '2026-12-09T11:00:00Z' ) ] ).id, 3 );
	assert.equal( newestRun( [ run( 5, '2026-12-09T10:00:00Z' ), run( 4, '2026-12-09T10:00:00Z' ) ] ).id, 5, 'same second: the higher id' );
} );
