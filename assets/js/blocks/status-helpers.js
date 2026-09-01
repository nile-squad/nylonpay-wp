/**
 * Nylon Pay — pure, DOM-free helpers for the checkout status modal.
 *
 * Extracted from checkout.js so this logic can be unit-tested with a plain
 * Node test runner (no browser, no WordPress). Loaded as a plain script on the
 * frontend (attaches `window.NylonPayStatusHelpers`) and as a CommonJS module
 * under Node (`module.exports`) — same file, same behaviour, either way.
 */
( function ( root, factory ) {
	if ( 'object' === typeof module && module.exports ) {
		module.exports = factory();
	} else {
		root.NylonPayStatusHelpers = factory();
	}
} ( 'undefined' !== typeof window ? window : this, function () { // eslint-disable-line no-invalid-this
	'use strict';

	/**
	 * Map a raw NylonPay failure reason to friendly copy, with a safe fallback.
	 *
	 * The API does not publish an exact reason taxonomy, so this matches known
	 * substrings and falls back to a generic message for anything unrecognised.
	 *
	 * @param {string}   reason Raw failure reason.
	 * @param {Function} __     Translator function, e.g. wp.i18n.__. Defaults to identity.
	 * @return {string} Friendly failure message.
	 */
	function mapReason( reason, __ ) {
		var t = 'function' === typeof __ ? __ : function ( s ) { return s; };
		var r = ( reason || '' ).toLowerCase();

		if ( r.indexOf( 'insufficient' ) !== -1 || r.indexOf( 'balance' ) !== -1 ) {
			return t( 'Your mobile-money balance was too low to complete this payment.', 'nylon-pay-woocommerce' );
		}
		if ( r.indexOf( 'pin' ) !== -1 ) {
			return t( 'The PIN entered was incorrect. Please try again.', 'nylon-pay-woocommerce' );
		}
		if ( r.indexOf( 'timeout' ) !== -1 || r.indexOf( 'expired' ) !== -1 ) {
			return t( 'The approval request expired before it was confirmed. Please try again.', 'nylon-pay-woocommerce' );
		}
		if ( r.indexOf( 'declin' ) !== -1 || r.indexOf( 'reject' ) !== -1 ) {
			return t( 'The payment was declined. Please try again or use another number.', 'nylon-pay-woocommerce' );
		}
		return t( 'Your payment could not be completed. Please try again.', 'nylon-pay-woocommerce' );
	}

	/**
	 * Resolve the title/body/tone for a given modal state.
	 *
	 * @param {string}   state  Modal state.
	 * @param {string}   reason Raw failure reason (for the failed state).
	 * @param {Function} __     Translator function, e.g. wp.i18n.__. Defaults to identity.
	 * @return {{title: string, body: string, tone: string}}
	 */
	function stateCopy( state, reason, __ ) {
		var t = 'function' === typeof __ ? __ : function ( s ) { return s; };

		switch ( state ) {
			case 'awaiting_pin':
				return {
					title: t( 'Approve on your phone', 'nylon-pay-woocommerce' ),
					body: t( 'Payment request sent. Check your phone and enter your Mobile Money PIN to approve.', 'nylon-pay-woocommerce' ),
					tone: 'waiting',
				};
			case 'processing':
				return {
					title: t( 'Confirming your payment…', 'nylon-pay-woocommerce' ),
					body: t( 'Hold on while we confirm your payment. This only takes a moment.', 'nylon-pay-woocommerce' ),
					tone: 'waiting',
				};
			case 'success':
				return {
					title: t( 'Payment successful!', 'nylon-pay-woocommerce' ),
					body: t( 'Redirecting you to your order…', 'nylon-pay-woocommerce' ),
					tone: 'success',
				};
			case 'failed':
				return {
					title: t( 'Payment failed', 'nylon-pay-woocommerce' ),
					body: mapReason( reason, __ ),
					tone: 'error',
				};
			case 'cancelled':
				return {
					title: t( 'Payment cancelled', 'nylon-pay-woocommerce' ),
					body: t( 'The payment was cancelled. You can try again.', 'nylon-pay-woocommerce' ),
					tone: 'error',
				};
			case 'timeout':
				return {
					title: t( 'Still waiting for confirmation', 'nylon-pay-woocommerce' ),
					body: t( "If you approved on your phone, we'll email your receipt shortly. You can safely check your order status.", 'nylon-pay-woocommerce' ),
					tone: 'waiting',
				};
			default:
				return {
					title: t( 'Processing…', 'nylon-pay-woocommerce' ),
					body: '',
					tone: 'waiting',
				};
		}
	}

	/**
	 * Parse a query parameter from a URL string, tolerating malformed input.
	 *
	 * @param {string} urlString URL to parse.
	 * @param {string} name      Parameter name.
	 * @param {string} [origin]  Base origin used to resolve relative URLs. Defaults to 'http://example.com'.
	 * @return {string} Value or empty string.
	 */
	function paramFromUrl( urlString, name, origin ) {
		try {
			return new URL( urlString, origin || 'http://example.com' ).searchParams.get( name ) || '';
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * Extract a WooCommerce order ID from an order-received/order-pay URL.
	 *
	 * WooCommerce's order-received URL (WC_Order::get_checkout_order_received_url())
	 * never carries the order ID as an `order_id` query parameter — it's either a
	 * path segment with pretty permalinks (".../order-received/274/") or, with
	 * plain permalinks, a query parameter literally named `order-received`
	 * (".../?order-received=274&key=..."). Checking `order_id` (as an earlier
	 * version of this helper did) silently matches neither shape and always
	 * returns ''; this is the fix for that regression.
	 *
	 * @param {string} urlString URL to parse.
	 * @param {string} [origin]  Base origin used to resolve relative URLs. Defaults to 'http://example.com'.
	 * @return {string} Numeric order ID as a string, or '' if not found.
	 */
	function orderIdFromUrl( urlString, origin ) {
		try {
			var url = new URL( urlString, origin || 'http://example.com' );

			var fromQuery = url.searchParams.get( 'order-received' );
			if ( fromQuery ) {
				return fromQuery;
			}

			var match = url.pathname.match( /order-received\/(\d+)/ );
			return match ? match[ 1 ] : '';
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * Pull one gateway's payment-method data out of WooCommerce's bundled
	 * settings object.
	 *
	 * WooCommerce does not register a per-gateway "{name}_data" setting — every
	 * gateway's get_payment_method_data() output is bundled under one shared
	 * key, `paymentMethodData`, keyed by gateway name (see
	 * PaymentMethodRegistry::get_all_registered_script_data() in WooCommerce
	 * core). Reading a non-existent top-level "{name}_data" key silently
	 * returns the getSetting() default instead of erroring, which is exactly
	 * the bug this helper exists to prevent from recurring.
	 *
	 * @param {Function} getSetting  wc.wcSettings.getSetting.
	 * @param {string}   gatewayName Gateway name, e.g. 'nylon_pay'.
	 * @return {Object} The gateway's settings object, or {} when absent.
	 */
	function extractPaymentMethodData( getSetting, gatewayName ) {
		var bundle = ( 'function' === typeof getSetting ? getSetting( 'paymentMethodData', {} ) : {} ) || {};
		return bundle[ gatewayName ] || {};
	}

	return {
		mapReason: mapReason,
		stateCopy: stateCopy,
		paramFromUrl: paramFromUrl,
		orderIdFromUrl: orderIdFromUrl,
		extractPaymentMethodData: extractPaymentMethodData,
	};
} ) );
