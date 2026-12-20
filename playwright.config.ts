import fs from 'node:fs';
import path from 'node:path';
import { defineConfig, devices } from '@playwright/test';

// The e2e tests run against wp-env's tests site (port 8889), so the dev site (8888) keeps its data.
process.env.WP_ARTIFACTS_PATH ??= path.join( process.cwd(), 'artifacts' );
process.env.STORAGE_STATE_PATH ??= path.join( process.env.WP_ARTIFACTS_PATH, 'storage-states/admin.json' );

// In CI the factory's wp-stack makes an account per role on each site, with a random
// password (#16, factory#60). Tests log in as its administrator instead of wp-env's
// admin / password; other roles are in the same accounts.json. Without
// WP_STACK_DIR (plain wp-env), @wordpress/e2e-test-utils-playwright keeps admin / password.
if ( process.env.WP_STACK_DIR ) {
	const { tests } = JSON.parse( fs.readFileSync( path.join( process.env.WP_STACK_DIR, 'accounts/accounts.json' ), 'utf8' ) );
	process.env.WP_USERNAME = tests.users.administrator.username;
	process.env.WP_PASSWORD = tests.users.administrator.password;
}

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8889';

// The wordpress.org screenshots (tests/e2e/screenshots.spec.ts) run only when asked for:
// `npx playwright test --grep @screenshots`.
const screenshots = process.argv.some( ( arg ) => arg.includes( '@screenshots' ) );

// Google Chrome stable by default. bin/check runs inside the dev image, which has
// Playwright's own Chromium instead: it sets PERFCRON_BROWSER_CHANNEL=chromium.
// The sandbox stays on either way.
const channel = process.env.PERFCRON_BROWSER_CHANNEL ?? 'chrome';

export default defineConfig( {
	testDir: './tests/e2e',
	outputDir: path.join( process.env.WP_ARTIFACTS_PATH, 'test-results' ),
	reporter: process.env.CI
		? [ [ 'github' ], [ 'list' ], [ 'html', { open: 'never', outputFolder: path.join( process.env.WP_ARTIFACTS_PATH, 'playwright-report' ) } ] ]
		: [ [ 'list' ] ],
	forbidOnly: !! process.env.CI,
	grepInvert: screenshots ? undefined : /@screenshots/,
	workers: 1,
	retries: process.env.CI ? 1 : 0,
	timeout: 100_000,
	globalSetup: './tests/e2e/global-setup.ts',
	// Screenshot baselines are made in the dev image and compared only there. The
	// factory's wp-stack has another browser and other fonts, so they can never match.
	ignoreSnapshots: !! process.env.WP_STACK_DIR,
	use: {
		baseURL,
		headless: true,
		locale: 'en-US',
		storageState: process.env.STORAGE_STATE_PATH,
		actionTimeout: 10_000,
		trace: 'on',
		screenshot: 'on',
		video: 'on',
	},
	// Google Chrome stable with its sandbox on, as users run it (factory wp-stack README,
	// factory#61). Never --no-sandbox.
	projects: [
		{
			name: 'chrome',
			use: { ...devices[ 'Desktop Chrome' ], channel: channel || undefined, launchOptions: { chromiumSandbox: true } },
		},
	],
} );
