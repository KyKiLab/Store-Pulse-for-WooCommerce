// @ts-check
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

/**
 * Seeds the wp-env site and hands the generated application passwords to the tests.
 *
 * The seed script prints one `STORE_PULSE_E2E=<json>` line with the credentials
 * of an administrator and a customer.
 */
module.exports = async function globalSetup() {
	const output = execFileSync(
		'npx',
		[
			'wp-env',
			'run',
			'cli',
			'--',
			'wp',
			'eval',
			"require WP_CONTENT_DIR . '/store-pulse-repo/tests/e2e/seed.php';",
		],
		{
			cwd: path.resolve( __dirname, '../..' ),
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		}
	);

	const match = output.match( /^STORE_PULSE_E2E=(.+)$/m );
	if ( ! match ) {
		throw new Error(
			`The seed script did not print credentials. Is wp-env running? Output:\n${ output }`
		);
	}

	process.env.STORE_PULSE_E2E = match[ 1 ];
};
