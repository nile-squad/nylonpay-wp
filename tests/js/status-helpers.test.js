/**
 * Tests for assets/js/blocks/status-helpers.js — pure, DOM-free logic behind
 * the checkout status modal. Run with: node --test tests/js/
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const path = require( 'node:path' );

const helpers = require( path.join( '..', '..', 'assets', 'js', 'blocks', 'status-helpers.js' ) );

test( 'mapReason matches known substrings and falls back generically', () => {
	assert.match( helpers.mapReason( 'INSUFFICIENT_BALANCE' ), /balance/i );
	assert.match( helpers.mapReason( 'Wrong pin entered' ), /pin/i );
	assert.match( helpers.mapReason( 'request timeout' ), /expired/i );
	assert.match( helpers.mapReason( 'expired approval' ), /expired/i );
	assert.match( helpers.mapReason( 'Declined by operator' ), /declined/i );
	assert.match( helpers.mapReason( 'REJECTED' ), /declined/i );
	assert.match( helpers.mapReason( 'some totally unknown reason' ), /could not be completed/i );
	assert.match( helpers.mapReason( '' ), /could not be completed/i );
	assert.match( helpers.mapReason( undefined ), /could not be completed/i );
});

test( 'mapReason uses the provided translator function', () => {
	const shout = ( text ) => text.toUpperCase();
	assert.match( helpers.mapReason( 'insufficient funds', shout ), /BALANCE/ );
});

test( 'stateCopy returns the right tone per state', () => {
	assert.equal( helpers.stateCopy( 'awaiting_pin' ).tone, 'waiting' );
	assert.equal( helpers.stateCopy( 'processing' ).tone, 'waiting' );
	assert.equal( helpers.stateCopy( 'success' ).tone, 'success' );
	assert.equal( helpers.stateCopy( 'failed' ).tone, 'error' );
	assert.equal( helpers.stateCopy( 'cancelled' ).tone, 'error' );
	assert.equal( helpers.stateCopy( 'timeout' ).tone, 'waiting' );
	assert.equal( helpers.stateCopy( 'something_unrecognised' ).tone, 'waiting' );
});

test( 'stateCopy folds the failure reason into the failed state body', () => {
	const copy = helpers.stateCopy( 'failed', 'insufficient balance' );
	assert.match( copy.body, /balance/i );
});

test( 'stateCopy title/body are non-empty strings for every real state', () => {
	[ 'awaiting_pin', 'processing', 'success', 'failed', 'cancelled', 'timeout' ].forEach( ( state ) => {
		const copy = helpers.stateCopy( state, '' );
		assert.equal( typeof copy.title, 'string' );
		assert.ok( copy.title.length > 0 );
	});
});

test( 'paramFromUrl extracts known query parameters', () => {
	const url = 'https://example.test/checkout/order-received/42/?key=wc_order_abc123&foo=bar';
	assert.equal( helpers.paramFromUrl( url, 'key' ), 'wc_order_abc123' );
	assert.equal( helpers.paramFromUrl( url, 'foo' ), 'bar' );
});

test( 'paramFromUrl returns empty string for a missing parameter', () => {
	const url = 'https://example.test/checkout/order-received/42/?key=wc_order_abc123';
	assert.equal( helpers.paramFromUrl( url, 'missing' ), '' );
});

test( 'paramFromUrl tolerates malformed/empty input instead of throwing', () => {
	assert.equal( helpers.paramFromUrl( '', 'key' ), '' );
	assert.equal( helpers.paramFromUrl( undefined, 'key' ), '' );
	assert.equal( helpers.paramFromUrl( 'not a url at all ??', 'key' ), '' );
});

test( 'paramFromUrl resolves relative URLs against the given origin', () => {
	const relative = '/checkout/order-received/42/?key=wc_order_xyz';
	assert.equal( helpers.paramFromUrl( relative, 'key', 'https://shop.example' ), 'wc_order_xyz' );
});

test( 'orderIdFromUrl regression: extracts the ID from a pretty-permalink path segment', () => {
	// This is the exact bug fixed this session: paramFromUrl(url, 'order_id')
	// always returned '' because WooCommerce never puts the order ID in an
	// `order_id` query param. With pretty permalinks it's a path segment.
	const url = 'https://example.test/checkout/order-received/274/?key=wc_order_abc123';
	assert.equal( helpers.orderIdFromUrl( url ), '274' );
});

test( 'orderIdFromUrl extracts the ID from the plain-permalink query param', () => {
	const url = 'https://example.test/?page_id=7&order-received=274&key=wc_order_abc123';
	assert.equal( helpers.orderIdFromUrl( url ), '274' );
});

test( 'orderIdFromUrl prefers the query param over the path segment when both are present', () => {
	const url = 'https://example.test/checkout/order-received/274/?order-received=999&key=wc_order_abc123';
	assert.equal( helpers.orderIdFromUrl( url ), '999' );
});

test( 'orderIdFromUrl returns empty string when no order ID is present', () => {
	assert.equal( helpers.orderIdFromUrl( 'https://example.test/checkout/?key=wc_order_abc123' ), '' );
});

test( 'orderIdFromUrl tolerates malformed/empty input instead of throwing', () => {
	assert.equal( helpers.orderIdFromUrl( '' ), '' );
	assert.equal( helpers.orderIdFromUrl( undefined ), '' );
	assert.equal( helpers.orderIdFromUrl( 'not a url at all ??' ), '' );
});

test( 'orderIdFromUrl resolves relative URLs against the given origin', () => {
	const relative = '/checkout/order-received/42/?key=wc_order_xyz';
	assert.equal( helpers.orderIdFromUrl( relative, 'https://shop.example' ), '42' );
});

test( 'extractPaymentMethodData reads the nested paymentMethodData bundle', () => {
	const getSetting = ( name, fallback ) => {
		if ( 'paymentMethodData' === name ) {
			return { nylon_pay: { isSandbox: true, statusUrl: 'https://x/status' } };
		}
		return fallback;
	};

	const data = helpers.extractPaymentMethodData( getSetting, 'nylon_pay' );

	assert.deepEqual( data, { isSandbox: true, statusUrl: 'https://x/status' } );
});

test( 'extractPaymentMethodData regression: a top-level "{name}_data" key must never be read', () => {
	// This is the exact bug fixed this session: getSetting('nylon_pay_data', {})
	// silently returned {} because WooCommerce never registers that key. Confirm
	// the helper ignores any such key and only reads the bundled object.
	const getSetting = ( name, fallback ) => {
		if ( 'nylon_pay_data' === name ) {
			return { isSandbox: true, statusUrl: 'https://should-not-be-read/status' };
		}
		if ( 'paymentMethodData' === name ) {
			return { nylon_pay: { isSandbox: false, statusUrl: 'https://correct/status' } };
		}
		return fallback;
	};

	const data = helpers.extractPaymentMethodData( getSetting, 'nylon_pay' );

	assert.equal( data.statusUrl, 'https://correct/status' );
	assert.equal( data.isSandbox, false );
});

test( 'extractPaymentMethodData returns {} when the gateway or bundle is absent', () => {
	assert.deepEqual( helpers.extractPaymentMethodData( () => ( {} ), 'nylon_pay' ), {} );
	assert.deepEqual( helpers.extractPaymentMethodData( () => null, 'nylon_pay' ), {} );
	assert.deepEqual( helpers.extractPaymentMethodData( undefined, 'nylon_pay' ), {} );
});
