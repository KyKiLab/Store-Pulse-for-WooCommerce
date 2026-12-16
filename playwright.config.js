// @ts-check
const { defineConfig } = require( '@playwright/test' );

/**
 * End-to-end tests talk to the wp-env site over HTTP only (REST and MCP),
 * so no browser needs to be installed.
 */
module.exports = defineConfig( {
	testDir: './tests/e2e',
	globalSetup: require.resolve( './tests/e2e/global-setup.js' ),
	fullyParallel: false,
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ] ] : 'list',
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
	},
} );
