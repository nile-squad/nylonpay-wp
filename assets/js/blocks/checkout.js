/**
 * Nylon Pay — WooCommerce Checkout block payment method registration.
 */
( function ( wp, wc ) {
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var decodeEntities = wp.htmlEntities.decodeEntities;
	var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
	var getSetting = wc.wcSettings.getSetting;

	var settings = getSetting( 'nylon_pay_data', {} );
	var defaultLabel = __( 'Mobile Money (Nylon Pay)', 'nylon-pay-woocommerce' );
	var label = settings.title ? decodeEntities( settings.title ) : defaultLabel;

	var Content = function ( props ) {
		var emitResponse = props.emitResponse;
		var onPaymentSetup = props.eventRegistration.onPaymentSetup;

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

		var children = [];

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
} )( window.wp, window.wc );
