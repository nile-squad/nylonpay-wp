/**
 * Nylon Pay — WooCommerce Checkout block payment method registration.
 *
 * Renders the phone/method fields, and — after the order is placed — holds the
 * shopper in a status modal that polls the server for the live payment state
 * (awaiting PIN → processing → success/failed/cancelled) instead of redirecting
 * immediately. The SDK's payment events run server-side only, so the browser
 * learns the state by polling GET /wp-json/nylon-pay/v1/status; the private API
 * secret never leaves the server.
 */
( function ( wp, wc, helpers ) {
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var decodeEntities = wp.htmlEntities.decodeEntities;
	var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
	var getSetting = wc.wcSettings.getSetting;

	var settings = helpers.extractPaymentMethodData( getSetting, 'nylon_pay' );
	var defaultLabel = __( 'Mobile Money (Nylon Pay)', 'nylon-pay-woocommerce' );
	var label = settings.title ? decodeEntities( settings.title ) : defaultLabel;

	// Poll cadence and the overall wait window before we surface a timeout state.
	var POLL_INTERVAL_MS = 3000;
	var POLL_TIMEOUT_MS = 150000; // ~2.5 minutes.
	var SUCCESS_HOLD_MS = 1200;

	// Copy (mapReason/stateCopy) and URL parsing live in status-helpers.js so
	// they're unit-testable without a browser — see assets/js/blocks/status-helpers.js.
	function stateCopy( state, reason ) {
		return helpers.stateCopy( state, reason, __ );
	}

	// ---------------------------------------------------------------------------
	// Status modal (vanilla DOM — no extra dependencies / React root to manage).
	// ---------------------------------------------------------------------------

	/**
	 * Create and mount the status modal overlay.
	 *
	 * @param {boolean} isSandbox Whether to show the TEST MODE badge.
	 * @return {{setState: Function, remove: Function}}
	 */
	function createModal( isSandbox ) {
		var overlay = document.createElement( 'div' );
		overlay.className = 'nylon-pay-modal-overlay';

		var box = document.createElement( 'div' );
		box.className = 'nylon-pay-modal';
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-live', 'polite' );
		box.setAttribute( 'aria-modal', 'true' );

		if ( isSandbox ) {
			var badge = document.createElement( 'div' );
			badge.className = 'nylon-pay-modal__badge';
			badge.textContent = __( 'TEST MODE — no real charge', 'nylon-pay-woocommerce' );
			box.appendChild( badge );
		}

		var spinner = document.createElement( 'div' );
		spinner.className = 'nylon-pay-modal__spinner';
		box.appendChild( spinner );

		var title = document.createElement( 'h2' );
		title.className = 'nylon-pay-modal__title';
		box.appendChild( title );

		var body = document.createElement( 'p' );
		body.className = 'nylon-pay-modal__body';
		box.appendChild( body );

		var actions = document.createElement( 'div' );
		actions.className = 'nylon-pay-modal__actions';
		box.appendChild( actions );

		overlay.appendChild( box );
		document.body.appendChild( overlay );

		/**
		 * Update the modal to reflect a new state.
		 *
		 * @param {string} state   Modal state.
		 * @param {Object} options { reason, onRetry, onView }.
		 */
		function setState( state, options ) {
			options = options || {};
			var copy = stateCopy( state, options.reason );

			box.className = 'nylon-pay-modal nylon-pay-modal--' + copy.tone;
			spinner.style.display = 'waiting' === copy.tone ? 'block' : 'none';
			title.textContent = copy.title;
			body.textContent = copy.body;

			while ( actions.firstChild ) {
				actions.removeChild( actions.firstChild );
			}

			if ( 'function' === typeof options.onRetry ) {
				var retryBtn = document.createElement( 'button' );
				retryBtn.type = 'button';
				retryBtn.className = 'nylon-pay-modal__btn nylon-pay-modal__btn--primary';
				retryBtn.textContent = __( 'Try again', 'nylon-pay-woocommerce' );
				retryBtn.addEventListener( 'click', options.onRetry );
				actions.appendChild( retryBtn );
			}

			if ( 'function' === typeof options.onView ) {
				var viewBtn = document.createElement( 'button' );
				viewBtn.type = 'button';
				viewBtn.className = 'nylon-pay-modal__btn nylon-pay-modal__btn--primary';
				viewBtn.textContent = __( 'View order status', 'nylon-pay-woocommerce' );
				viewBtn.addEventListener( 'click', options.onView );
				actions.appendChild( viewBtn );
			}
		}

		function remove() {
			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
		}

		return { setState: setState, remove: remove };
	}

	// ---------------------------------------------------------------------------
	// Polling.
	// ---------------------------------------------------------------------------

	/**
	 * Fetch the current status once.
	 *
	 * Resolves the parsed body on success, or null when the endpoint says this
	 * is not a pollable Nylon Pay order (400/403/404) so we bail to a normal
	 * redirect. Rejects on network/5xx errors so the caller can keep retrying.
	 *
	 * @param {number} orderId Order ID.
	 * @param {string} key     Order key.
	 * @return {Promise<Object|null>}
	 */
	function fetchStatus( orderId, key ) {
		var sep = settings.statusUrl.indexOf( '?' ) === -1 ? '?' : '&';
		var url = settings.statusUrl + sep + 'order_id=' + encodeURIComponent( orderId ) + '&key=' + encodeURIComponent( key );

		return fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': settings.restNonce || '' },
		} ).then( function ( response ) {
			if ( 400 === response.status || 403 === response.status || 404 === response.status ) {
				return null;
			}
			if ( ! response.ok ) {
				throw new Error( 'status ' + response.status );
			}
			return response.json();
		} );
	}

	/**
	 * Poll until the payment reaches a terminal state or the timeout elapses.
	 *
	 * @param {number}   orderId Order ID.
	 * @param {string}   key     Order key.
	 * @param {Function} onState Called with (state, reason) on each intermediate update.
	 * @return {Promise<{state: string, reason: string}>}
	 */
	function pollUntilResolved( orderId, key, onState ) {
		var startedAt = Date.now();

		return new Promise( function ( resolve ) {
			function tick() {
				fetchStatus( orderId, key ).then( function ( result ) {
					if ( null === result ) {
						resolve( { state: 'bail', reason: '' } );
						return;
					}

					if ( result && result.state ) {
						if ( 'success' === result.state || 'failed' === result.state || 'cancelled' === result.state ) {
							resolve( { state: result.state, reason: result.reason || '' } );
							return;
						}
						onState( result.state, result.reason || '' );
					}

					if ( Date.now() - startedAt >= POLL_TIMEOUT_MS ) {
						resolve( { state: 'timeout', reason: '' } );
						return;
					}
					setTimeout( tick, POLL_INTERVAL_MS );
				} ).catch( function () {
					if ( Date.now() - startedAt >= POLL_TIMEOUT_MS ) {
						resolve( { state: 'timeout', reason: '' } );
						return;
					}
					setTimeout( tick, POLL_INTERVAL_MS );
				} );
			}

			tick();
		} );
	}

	/**
	 * Parse a query parameter from a URL string, tolerating malformed input.
	 *
	 * @param {string} urlString URL to parse.
	 * @param {string} name      Parameter name.
	 * @return {string} Value or empty string.
	 */
	function paramFromUrl( urlString, name ) {
		return helpers.paramFromUrl( urlString, name, window.location.origin );
	}

	/**
	 * Run the full post-checkout status flow: modal + polling + resolution.
	 *
	 * @param {Object}   data        onCheckoutSuccess payload.
	 * @param {Object}   emitResponse Response-type/context constants from props.
	 * @return {Promise<boolean|Object>} true to allow WC's redirect, or an error response to stay.
	 */
	function runStatusFlow( data, emitResponse ) {
		// The onCheckoutSuccess payload does not reliably carry the redirect URL
		// or order key, so read them from the checkout data store (stable public
		// selectors), falling back to whatever the event happens to provide.
		var store = ( wp.data && wp.data.select ) ? wp.data.select( 'wc/store/checkout' ) : null;
		var redirectUrl = data.redirectUrl
			|| ( data.processingResponse && data.processingResponse.redirectUrl )
			|| ( store && store.getRedirectUrl && store.getRedirectUrl() )
			|| '';
		var orderId = data.orderId
			|| ( store && store.getOrderId && store.getOrderId() )
			|| helpers.orderIdFromUrl( redirectUrl, window.location.origin );
		var key = paramFromUrl( redirectUrl, 'key' );

		if ( ! settings.statusUrl || ! orderId || ! key ) {
			return Promise.resolve( true );
		}

		// Probe once before showing anything, so a non-Nylon order (or a bad key)
		// never flashes a modal — it just proceeds with WC's normal redirect.
		return fetchStatus( orderId, key ).then( function ( first ) {
			if ( null === first || ! first || ! first.state ) {
				return true;
			}

			var modal = createModal( !! settings.isSandbox );
			modal.setState( first.state, { reason: first.reason || '' } );

			var terminal = ( 'success' === first.state || 'failed' === first.state || 'cancelled' === first.state )
				? Promise.resolve( { state: first.state, reason: first.reason || '' } )
				: pollUntilResolved( orderId, key, function ( state, reason ) {
					modal.setState( state, { reason: reason } );
				} );

			return terminal.then( function ( final ) {
				if ( 'success' === final.state ) {
					modal.setState( 'success' );
					return new Promise( function ( resolve ) {
						setTimeout( function () {
							modal.remove();
							resolve( true );
						}, SUCCESS_HOLD_MS );
					} );
				}

				if ( 'timeout' === final.state ) {
					return new Promise( function ( resolve ) {
						modal.setState( 'timeout', {
							onView: function () {
								modal.remove();
								resolve( true );
							},
						} );
					} );
				}

				if ( 'bail' === final.state ) {
					modal.remove();
					return true;
				}

				// failed / cancelled — keep the shopper on checkout to retry.
				return new Promise( function ( resolve ) {
					modal.setState( final.state, {
						reason: final.reason,
						onRetry: function () {
							modal.remove();
							resolve( {
								type: emitResponse.responseTypes.ERROR,
								message: stateCopy( final.state, final.reason ).body,
								messageContext: emitResponse.noticeContexts.PAYMENTS,
							} );
						},
					} );
				} );
			} );
		} ).catch( function () {
			return true;
		} );
	}

	// ---------------------------------------------------------------------------
	// Payment method component.
	// ---------------------------------------------------------------------------

	var Content = function ( props ) {
		var emitResponse = props.emitResponse;
		var onPaymentSetup = props.eventRegistration.onPaymentSetup;
		var onCheckoutSuccess = props.eventRegistration.onCheckoutSuccess;

		var phoneState = useState( '' );
		var phone = phoneState[ 0 ];
		var setPhone = phoneState[ 1 ];

		var methods = settings.enabledMethods || [];
		var methodState = useState( methods.length ? methods[ 0 ].value : 'mobileMoney' );
		var method = methodState[ 0 ];
		var setMethod = methodState[ 1 ];

		useEffect(
			function () {
				return onPaymentSetup( function () {
					var cleanPhone = ( phone || '' ).replace( /[\s+]/g, '' );
					if ( ! cleanPhone || ! /^\d{9,15}$/.test( cleanPhone ) ) {
						return {
							type: emitResponse.responseTypes.ERROR,
							message: __( 'Please enter a valid Mobile Money phone number.', 'nylon-pay-woocommerce' ),
						};
					}
					return {
						type: emitResponse.responseTypes.SUCCESS,
						meta: {
							paymentMethodData: {
								nylon_pay_phone: cleanPhone,
								nylon_pay_method: method,
							},
						},
					};
				} );
			},
			[ phone, method ]
		);

		// Hold the shopper in the status modal until the payment resolves. WC
		// awaits this observer's promise before performing its redirect, so we
		// keep it pending while polling and resolve once we know the outcome.
		useEffect(
			function () {
				if ( ! onCheckoutSuccess ) {
					return undefined;
				}
				return onCheckoutSuccess( function ( data ) {
					return runStatusFlow( data, emitResponse );
				} );
			},
			[]
		);

		var children = [];

		if ( settings.isSandbox ) {
			children.push(
				el(
					'div',
					{ className: 'nylon-pay-testmode-banner', key: 'testmode' },
					__( 'TEST MODE — payments are simulated and no real money is charged.', 'nylon-pay-woocommerce' )
				)
			);
		}

		if ( settings.description ) {
			children.push( el( 'p', { key: 'description' }, decodeEntities( settings.description ) ) );
		}

		children.push(
			el( 'div', { className: 'nylon-pay-phone-field', key: 'phone-field' }, [
				el(
					'label',
					{ key: 'phone-label', htmlFor: 'nylon_pay_phone_blocks' },
					__( 'Mobile Money Phone Number', 'nylon-pay-woocommerce' )
				),
				el( 'input', {
					key: 'phone-input',
					type: 'tel',
					id: 'nylon_pay_phone_blocks',
					className: 'input-text',
					placeholder: '256700000000',
					value: phone,
					onChange: function ( event ) {
						setPhone( event.target.value );
					},
				} ),
				el(
					'span',
					{ className: 'nylon-pay-field-hint', key: 'phone-hint' },
					__( 'Enter your number without a leading + sign, e.g. 256700000000', 'nylon-pay-woocommerce' )
				),
			] )
		);

		if ( methods.length > 1 ) {
			children.push(
				el(
					'select',
					{
						key: 'method-select',
						className: 'select nylon-pay-method-select',
						value: method,
						onChange: function ( event ) {
							setMethod( event.target.value );
						},
					},
					methods.map( function ( item ) {
						return el( 'option', { key: item.value, value: item.value }, item.label );
					} )
				)
			);
		}

		return el( 'div', {}, children );
	};

	registerPaymentMethod( {
		name: 'nylon_pay',
		label: el( 'span', {}, label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: label,
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )( window.wp, window.wc, window.NylonPayStatusHelpers );
