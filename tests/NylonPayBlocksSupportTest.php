<?php
/**
 * Tests for Nylon_Pay_Blocks_Support::get_payment_method_data() — the PHP
 * side of the data contract the checkout.js key-mismatch bug depended on.
 *
 * WooCommerce bundles every gateway's get_payment_method_data() output under
 * one shared `paymentMethodData` JS setting, keyed by gateway name. These
 * tests don't reach into WooCommerce (it isn't loaded here) — they confirm
 * the PHP side keeps emitting the exact shape the frontend now reads from
 * `paymentMethodData.nylon_pay` (see assets/js/blocks/status-helpers.js).
 */

final class NylonPayBlocksSupportTest extends Nylon_Pay_TestCase {

	private function make_instance(): Nylon_Pay_Blocks_Support {
		$instance = new Nylon_Pay_Blocks_Support();
		$instance->initialize();
		return $instance;
	}

	public function test_sandbox_mode_reports_is_sandbox_true(): void {
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array( 'mode' => 'sandbox' );

		$data = $this->make_instance()->get_payment_method_data();

		$this->assertTrue( $data['isSandbox'] );
	}

	public function test_live_mode_reports_is_sandbox_false(): void {
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array( 'mode' => 'live' );

		$data = $this->make_instance()->get_payment_method_data();

		$this->assertFalse( $data['isSandbox'] );
	}

	public function test_missing_mode_defaults_to_sandbox(): void {
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array();

		$data = $this->make_instance()->get_payment_method_data();

		$this->assertTrue( $data['isSandbox'] );
	}

	public function test_exposes_status_url_and_rest_nonce(): void {
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array();

		$data = $this->make_instance()->get_payment_method_data();

		$this->assertSame( 'https://example.test/wp-json/nylon-pay/v1/status', $data['statusUrl'] );
		$this->assertSame( 'test-nonce', $data['restNonce'] );
	}

	public function test_script_handles_include_the_shared_helpers_module(): void {
		$instance = $this->make_instance();

		$this->assertSame(
			array( 'nylon-pay-status-helpers', 'nylon-pay-blocks-integration' ),
			$instance->get_payment_method_script_handles()
		);
	}
}
