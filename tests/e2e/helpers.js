// @ts-check

/**
 * @typedef {'admin'|'customer'} Role
 */

/**
 * Returns the HTTP headers that authenticate as a seeded user with an application password.
 *
 * @param {Role|null} role Seeded user, or null for an anonymous request.
 * @return {Record<string, string>} Request headers.
 */
function authHeaders( role ) {
	if ( ! role ) {
		return {};
	}

	const credentials = JSON.parse( process.env.STORE_PULSE_E2E || '{}' )[ role ];
	if ( ! credentials ) {
		throw new Error( `No seeded credentials for "${ role }".` );
	}

	const token = Buffer.from(
		`${ credentials.username }:${ credentials.password }`
	).toString( 'base64' );

	return { Authorization: `Basic ${ token }` };
}

/**
 * Runs a Store Pulse ability through the Abilities REST API.
 *
 * `rest_route` is used instead of `/wp-json/` so the tests work with any permalink setting.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright request context.
 * @param {Role|null}                                    role    Seeded user, or null for anonymous.
 * @param {string}                                       name    Ability name, e.g. `store-pulse/stuck-orders`.
 * @param {Record<string, string|number>}                [input] Input as query parameters, e.g. `{ 'input[limit]': 5 }`.
 * @return {Promise<import('@playwright/test').APIResponse>} The HTTP response.
 */
function runAbility( request, role, name, input = {} ) {
	return request.get( '/', {
		headers: authHeaders( role ),
		params: {
			rest_route: `/wp-abilities/v1/abilities/${ name }/run`,
			...input,
		},
	} );
}

/**
 * Minimal MCP client for the MCP Adapter's default server (Streamable HTTP, JSON responses).
 */
class McpClient {
	/**
	 * @param {import('@playwright/test').APIRequestContext} request Playwright request context.
	 * @param {Role|null}                                    role    Seeded user, or null for anonymous.
	 */
	constructor( request, role ) {
		this.request = request;
		this.role = role;
		this.nextId = 1;
		/** @type {Record<string, string>} */
		this.sessionHeaders = {};
	}

	/**
	 * Sends one JSON-RPC message to the default server.
	 *
	 * @param {Record<string, unknown>} message JSON-RPC message.
	 * @return {Promise<import('@playwright/test').APIResponse>} The HTTP response.
	 */
	post( message ) {
		return this.request.post( '/', {
			params: { rest_route: '/mcp/mcp-adapter-default-server' },
			headers: {
				Accept: 'application/json, text/event-stream',
				...authHeaders( this.role ),
				...this.sessionHeaders,
			},
			data: { jsonrpc: '2.0', ...message },
		} );
	}

	/**
	 * Sends a JSON-RPC request and returns its `result`.
	 *
	 * @param {string}                  method   JSON-RPC method.
	 * @param {Record<string, unknown>} [params] Method parameters.
	 * @return {Promise<any>} The JSON-RPC result.
	 */
	async call( method, params ) {
		const response = await this.post( {
			id: this.nextId++,
			method,
			...( params ? { params } : {} ),
		} );
		const body = await response.json();

		if ( ! response.ok() || body.error ) {
			throw new Error(
				`MCP ${ method } failed (HTTP ${ response.status() }): ${ JSON.stringify( body ) }`
			);
		}

		return body.result;
	}

	/**
	 * Opens an MCP session: `initialize`, then the `initialized` notification.
	 *
	 * @return {Promise<any>} The `initialize` result.
	 */
	async initialize() {
		const response = await this.post( {
			id: this.nextId++,
			method: 'initialize',
			params: {
				protocolVersion: '2025-06-18',
				capabilities: {},
				clientInfo: { name: 'store-pulse-e2e', version: '1.0.0' },
			},
		} );
		const body = await response.json();

		if ( ! response.ok() || body.error ) {
			throw new Error(
				`MCP initialize failed (HTTP ${ response.status() }): ${ JSON.stringify( body ) }`
			);
		}

		this.sessionHeaders = {
			'Mcp-Session-Id': response.headers()[ 'mcp-session-id' ],
			'MCP-Protocol-Version': body.result.protocolVersion,
		};
		await this.post( { method: 'notifications/initialized' } );

		return body.result;
	}

	/**
	 * Calls an MCP tool and returns the raw tool result.
	 *
	 * @param {string}                  name   Tool name.
	 * @param {Record<string, unknown>} [args] Tool arguments.
	 * @return {Promise<{isError?: boolean, content: Array<{type: string, text: string}>, structuredContent?: any}>} The tool result.
	 */
	callTool( name, args = {} ) {
		return this.call( 'tools/call', { name, arguments: args } );
	}
}

module.exports = { authHeaders, runAbility, McpClient };
