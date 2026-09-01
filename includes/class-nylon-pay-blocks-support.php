<?php
/**
 * Nylon Pay WooCommerce Blocks payment method integration.
 *
 * Registers Nylon Pay with the Checkout block's payment method registry.
 * The classic Nylon_Pay_Gateway class still handles validation and payment
 * processing — WooCommerce's Store API forwards Blocks checkout data into
 * $_POST-equivalent payment_data before calling those methods.
 *
 * @package NylonPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Payments\PaymentMethodTypeInterface' ) ) {
	return;
}

/**
 * Exposes Nylon Pay to the WooCommerce Checkout block.
 */
class Nylon_Pay_Blocks_Support extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

	/**
	 * Payment method name, matching Nylon_Pay_Gateway::$id.
	 *
	 * @var string
	 */
	protected $name = 'nylon_pay';

	/**
	 * Load settings and register the frontend script.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_nylon_pay_settings', array() );

		$helpers_path   = NYLON_PAY_PLUGIN_DIR . 'assets/js/blocks/status-helpers.js';
		$helpers_version = file_exists( $helpers_path ) ? (string) filemtime( $helpers_path ) : NYLON_PAY_VERSION;

		// Pure, DOM-free logic (state copy, reason mapping, URL parsing, the
		// paymentMethodData extraction) lives here so it's unit-testable outside
		// the browser — see tests/js/status-helpers.test.js. Registered as its
		// own handle and pulled in as a dependency below so it loads first.
		wp_register_script(
			'nylon-pay-status-helpers',
			NYLON_PAY_PLUGIN_URL . 'assets/js/blocks/status-helpers.js',
			array(),
			$helpers_version,
			true
		);

		$script_path    = NYLON_PAY_PLUGIN_DIR . 'assets/js/blocks/checkout.js';
		$script_version = file_exists( $script_path ) ? (string) filemtime( $script_path ) : NYLON_PAY_VERSION;

		wp_register_script(
			'nylon-pay-blocks-integration',
			NYLON_PAY_PLUGIN_URL . 'assets/js/blocks/checkout.js',
			array( 'nylon-pay-status-helpers', 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-data' ),
			$script_version,
			true
		);
		wp_set_script_translations( 'nylon-pay-blocks-integration', 'nylon-pay-woocommerce' );
	}

	/**
	 * Whether Nylon Pay should be shown on the Checkout block.
	 *
	 * @return bool
	 */
	public function is_active() {
		return isset( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
	}

	/**
	 * Script handles required to render Nylon Pay on the Checkout block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		return array( 'nylon-pay-status-helpers', 'nylon-pay-blocks-integration' );
	}

	/**
	 * Data made available to the frontend script via wc.wcSettings.getSetting().
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$mode = isset( $this->settings['mode'] ) ? $this->settings['mode'] : 'sandbox';

		return array(
			'title'          => isset( $this->settings['title'] ) ? $this->settings['title'] : __( 'Mobile Money (Nylon Pay)', 'nylon-pay-woocommerce' ),
			'description'    => isset( $this->settings['description'] ) ? $this->settings['description'] : '',
			'supports'       => array( 'products' ),
			'enabledMethods' => $this->get_enabled_methods_for_js(),
			// Realtime status modal wiring — see assets/js/blocks/checkout.js.
			'isSandbox'      => 'live' !== $mode,
			'statusUrl'      => rest_url( 'nylon-pay/v1/status' ),
			'restNonce'      => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Re-derive the enabled payment methods list for the JS frontend.
	 *
	 * Mirrors Nylon_Pay_Gateway::get_enabled_methods() since that method is
	 * private on a different class.
	 *
	 * @return array[] List of [ 'value' => ..., 'label' => ... ] entries.
	 */
	private function get_enabled_methods_for_js() {
		$methods = array();

		$mobile_money_enabled = isset( $this->settings['enabled_mobile_money'] ) ? $this->settings['enabled_mobile_money'] : 'yes';
		if ( 'yes' === $mobile_money_enabled ) {
			$methods[] = array(
				'value' => 'mobileMoney',
				'label' => __( 'MTN MoMo / Airtel Money', 'nylon-pay-woocommerce' ),
			);
		}

		$bank_transfer_enabled = isset( $this->settings['enabled_bank_transfer'] ) ? $this->settings['enabled_bank_transfer'] : 'no';
		if ( 'yes' === $bank_transfer_enabled ) {
			$methods[] = array(
				'value' => 'bank',
				'label' => __( 'Bank Transfer', 'nylon-pay-woocommerce' ),
			);
		}

		return $methods;
	}
}
