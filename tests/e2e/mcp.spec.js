// @ts-check
const { test, expect } = require( '@playwright/test' );
const { McpClient } = require( './helpers' );

const ABILITIES = [ 'store-pulse/stuck-orders', 'store-pulse/stock-forecast' ];

/**
 * Parses the JSON text content of an MCP tool result.
 *
 * @param {{content: Array<{type: string, text: string}>}} result Tool result.
 * @return {any} The decoded payload.
 */
function payload( result ) {
	return JSON.parse( result.content[ 0 ].text );
}

test.describe( 'MCP Adapter default server as an administrator', () => {
	/** @type {McpClient} */
	let mcp;

	test.beforeEach( async ( { request } ) => {
		mcp = new McpClient( request, 'admin' );
		await mcp.initialize();
	} );

	test( 'the default server exposes the discover, info and execute tools', async () => {
		const { tools } = await mcp.call( 'tools/list' );

		expect( tools.map( ( tool ) => tool.name ) ).toEqual(
			expect.arrayContaining( [
				'mcp-adapter-discover-abilities',
				'mcp-adapter-get-ability-info',
				'mcp-adapter-execute-ability',
			] )
		);
	} );

	test( 'both Store Pulse abilities are discovered', async () => {
		const result = await mcp.callTool( 'mcp-adapter-discover-abilities' );
		expect( result.isError ).toBeFalsy();

		const names = payload( result ).abilities.map( ( ability ) => ability.name );
		expect( names ).toEqual( expect.arrayContaining( ABILITIES ) );
	} );

	for ( const name of ABILITIES ) {
		test( `${ name } describes itself as read-only with its input schema`, async () => {
			const result = await mcp.callTool( 'mcp-adapter-get-ability-info', {
				ability_name: name,
			} );
			expect( result.isError ).toBeFalsy();

			const info = payload( result );
			expect( info.name ).toBe( name );
			expect( info.input_schema.type ).toBe( 'object' );
			expect( info.meta.annotations ).toMatchObject( {
				readonly: true,
				idempotent: true,
			} );
		} );
	}

	test( 'stuck-orders executes with no arguments', async () => {
		const result = await mcp.callTool( 'mcp-adapter-execute-ability', {
			ability_name: 'store-pulse/stuck-orders',
			parameters: {},
		} );
		expect( result.isError ).toBeFalsy();

		const { success, data } = payload( result );
		expect( success ).toBe( true );
		expect( data.total_matching ).toBeGreaterThanOrEqual( 2 );
		expect( data.orders ).toContainEqual(
			expect.objectContaining( {
				status: 'on-hold',
				total: '129.00',
				hours_since_update: 50,
			} )
		);
	} );

	test( 'stock-forecast executes with arguments', async () => {
		const result = await mcp.callTool( 'mcp-adapter-execute-ability', {
			ability_name: 'store-pulse/stock-forecast',
			parameters: { horizon_days: 7, window_days: 30 },
		} );
		expect( result.isError ).toBeFalsy();

		const { success, data } = payload( result );
		expect( success ).toBe( true );

		const skus = data.products.map( ( product ) => product.sku );
		expect( skus ).toEqual(
			expect.arrayContaining( [ 'SP-FILTERS', 'SP-HOODIE-L' ] )
		);
		// The espresso blend has 10 days of stock left, outside a 7-day horizon.
		expect( skus ).not.toContain( 'SP-ESPRESSO' );
		for ( const product of data.products ) {
			expect( product.days_left ).toBeLessThanOrEqual( 7 );
		}
	} );

	test( 'invalid arguments come back as a tool error naming the field', async () => {
		const result = await mcp.callTool( 'mcp-adapter-execute-ability', {
			ability_name: 'store-pulse/stuck-orders',
			parameters: { older_than_hours: 0 },
		} );

		expect( result.isError ).toBe( true );
		expect( result.content[ 0 ].text ).toContain( 'older_than_hours' );
	} );
} );

test.describe( 'MCP Adapter default server without store manager rights', () => {
	for ( const name of ABILITIES ) {
		test( `a customer cannot execute ${ name }`, async ( { request } ) => {
			const mcp = new McpClient( request, 'customer' );
			await mcp.initialize();

			const result = await mcp.callTool( 'mcp-adapter-execute-ability', {
				ability_name: name,
				parameters: {},
			} );
			const text = JSON.stringify( result );

			expect( result.isError ).toBe( true );
			expect( text ).not.toContain( 'total_matching' );
			expect( text ).not.toContain( 'edit_url' );
		} );
	}

	test( 'an anonymous client cannot open a session', async ( { request } ) => {
		const response = await new McpClient( request, null ).post( {
			id: 1,
			method: 'initialize',
			params: {
				protocolVersion: '2025-06-18',
				capabilities: {},
				clientInfo: { name: 'store-pulse-e2e', version: '1.0.0' },
			},
		} );

		expect( response.status() ).toBe( 401 );
	} );
} );
