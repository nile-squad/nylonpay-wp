<?php
/**
 * Minimal WooCommerce Blocks payment-method-registration surface, just enough
 * for class-nylon-pay-blocks-support.php's interface_exists() guard to pass
 * and for Nylon_Pay_Blocks_Support to extend a real class. Kept in its own
 * file because a namespaced file can't mix bracket-free global code with
 * namespace blocks the way tests/bootstrap.php otherwise does.
 */

namespace Automattic\WooCommerce\Blocks\Payments;

interface PaymentMethodTypeInterface {}

namespace Automattic\WooCommerce\Blocks\Payments\Integrations;

abstract class AbstractPaymentMethodType {
	protected $settings = array();
	protected $name     = '';
}
