// @ts-check
const { test, expect } = require( '@playwright/test' );
const { authHeaders, runAbility } = require( './helpers' );

const ABILITIES = [ 'store-pulse/stuck-orders', 'store-pulse/stock-forecast' ];

const ORDER_KEYS = [
	'id',
	'number',
	'status',
	'total',
	'currency',
	'payment_method_title',
	'last_modified_gmt',
	'hours_since_update',
	'edit_url',
];

const PRODUCT_KEYS = [
	'product_id',
	'parent_id',
	'sku',
	'name',
	'stock_quantity',
	'avg_daily_sales',
	'days_left',
	'edit_url',
];

test.describe( 'Abilities REST API as an administrator', () => {
	test( 'stuck-orders returns the seeded stuck orders, oldest first', async ( {
		request,
	} ) => {
		const response = await runAbility(
			request,
			'admin',
			'store-pulse/stuck-orders'
		);
		expect( response.status() ).toBe( 200 );

		const result = await response.json();
		expect( result.total_matching ).toBeGreaterThanOrEqual( 2 );
		expect( result.orders.length ).toBeGreaterThanOrEqual( 2 );

		for ( const order of result.orders ) {
			expect( Object.keys( order ) ).toEqual( ORDER_KEYS );
			expect( [ 'pending', 'on-hold' ] ).toContain( order.status );
			expect( order.hours_since_update ).toBeGreaterThanOrEqual( 24 );
		}

		const ages = result.orders.map( ( order ) => order.hours_since_update );
		expect( ages ).toEqual( [ ...ages ].sort( ( a, b ) => b - a ) );

		expect( result.orders ).toContainEqual(
			expect.objectContaining( {
				status: 'on-hold',
				total: '129.00',
				currency: 'USD',
				hours_since_update: 50,
			} )
		);
		expect( result.orders ).toContainEqual(
			expect.objectContaining( {
				status: 'pending',
				total: '49.50',
				hours_since_update: 30,
			} )
		);

		// The 2-hour-old pending order is not stuck yet.
		const totals = result.orders.map( ( order ) => order.total );
		expect( totals ).not.toContain( '15.00' );
	} );

	test( 'stuck-orders accepts input as query parameters', async ( {
		request,
	} ) => {
		const response = await runAbility(
			request,
			'admin',
			'store-pulse/stuck-orders',
			{ 'input[statuses][0]': 'processing', 'input[older_than_hours]': 48 }
		);
		expect( response.status() ).toBe( 200 );

		const result = await response.json();
		expect( result.orders.length ).toBeGreaterThanOrEqual( 1 );
		for ( const order of result.orders ) {
			expect( order.status ).toBe( 'processing' );
		}
		expect( result.orders ).toContainEqual(
			expect.objectContaining( { total: '80.00', hours_since_update: 72 } )
		);
	} );

	test( 'stock-forecast returns the seeded products that run out soon, soonest first', async ( {
		request,
	} ) => {
		const response = await runAbility(
			request,
			'admin',
			'store-pulse/stock-forecast'
		);
		expect( response.status() ).toBe( 200 );

		const result = await response.json();
		expect( result.total_matching ).toBeGreaterThanOrEqual( 3 );

		for ( const product of result.products ) {
			expect( Object.keys( product ) ).toEqual( PRODUCT_KEYS );
			expect( product.days_left ).toBeLessThanOrEqual( 14 );
		}

		const daysLeft = result.products.map( ( product ) => product.days_left );
		expect( daysLeft ).toEqual( [ ...daysLeft ].sort( ( a, b ) => a - b ) );

		expect( result.products ).toContainEqual(
			expect.objectContaining( {
				sku: 'SP-FILTERS',
				stock_quantity: 0,
				avg_daily_sales: 0.5,
				days_left: 0,
			} )
		);
		expect( result.products ).toContainEqual(
			expect.objectContaining( {
				sku: 'SP-ESPRESSO',
				parent_id: 0,
				stock_quantity: 20,
				avg_daily_sales: 2,
				days_left: 10,
			} )
		);

		const hoodie = result.products.find(
			( product ) => product.sku === 'SP-HOODIE-L'
		);
		expect( hoodie ).toMatchObject( { avg_daily_sales: 1.5, days_left: 4 } );
		expect( hoodie.parent_id ).toBeGreaterThan( 0 );

		// 400 grinders at one sale a day will not run out within 14 days.
		const skus = result.products.map( ( product ) => product.sku );
		expect( skus ).not.toContain( 'SP-GRINDER' );
	} );

	test( 'invalid input is rejected with an error naming the field', async ( {
		request,
	} ) => {
		const stuck = await runAbility(
			request,
			'admin',
			'store-pulse/stuck-orders',
			{ 'input[older_than_hours]': 0 }
		);
		expect( stuck.status() ).toBe( 400 );
		expect( ( await stuck.json() ).message ).toContain( 'older_than_hours' );

		const forecast = await runAbility(
			request,
			'admin',
			'store-pulse/stock-forecast',
			{ 'input[window_days]': 3 }
		);
		expect( forecast.status() ).toBe( 400 );
		expect( ( await forecast.json() ).message ).toContain( 'window_days' );
	} );

	for ( const name of ABILITIES ) {
		test( `${ name } is published as a read-only ability in the store-pulse category`, async ( {
			request,
		} ) => {
			const response = await request.get( '/', {
				headers: authHeaders( 'admin' ),
				params: { rest_route: `/wp-abilities/v1/abilities/${ name }` },
			} );
			expect( response.status() ).toBe( 200 );

			const ability = await response.json();
			expect( ability.category ).toBe( 'store-pulse' );
			expect( ability.meta.annotations ).toMatchObject( {
				readonly: true,
				idempotent: true,
				destructive: false,
			} );
			expect( ability.input_schema.type ).toBe( 'object' );
			expect( ability.output_schema.type ).toBe( 'object' );
		} );
	}
} );

test.describe( 'Abilities REST API without store manager rights', () => {
	for ( const name of ABILITIES ) {
		test( `${ name } rejects a customer with a permission error and no store data`, async ( {
			request,
		} ) => {
			const response = await runAbility( request, 'customer', name );
			expect( response.status() ).toBe( 403 );

			const body = await response.text();
			expect( JSON.parse( body ).code ).toBe( 'rest_ability_cannot_execute' );
			expect( body ).not.toContain( 'orders' );
			expect( body ).not.toContain( 'products' );
			expect( body ).not.toContain( 'total_matching' );
		} );

		test( `${ name } rejects an anonymous request with a permission error`, async ( {
			request,
		} ) => {
			const response = await runAbility( request, null, name );
			expect( response.status() ).toBe( 401 );
			expect( ( await response.json() ).code ).toBe(
				'rest_ability_cannot_execute'
			);
		} );
	}
} );
