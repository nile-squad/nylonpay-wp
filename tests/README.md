# Automated tests

These cover the realtime checkout-status feature (the status REST endpoint, the
shared order-status helper, the blocks-support data contract, and the pure JS
helpers behind the status modal). They complement — not replace — the manual
QA checklist in `../TESTING.md`.

There is no Composer/PHPUnit or npm/Jest setup in this environment by default,
so both suites deliberately need zero package installs.

## PHP (PHPUnit, no Composer)

```
bash tools/get-phpunit.sh        # downloads tools/phpunit.phar once
php tools/phpunit.phar           # or: /opt/homebrew/bin/php tools/phpunit.phar
```

`tests/bootstrap.php` stubs the small slice of WordPress/WooCommerce these
classes call (options, transients, `wc_get_order()`, REST classes, a fake
`WC_Order`, and the WooCommerce Blocks payment-method base class) — no
WordPress install, no database. Tests exercise the real plugin source under
`includes/`.

## JavaScript (Node's built-in test runner, no Jest)

```
node --test
```

Run from the plugin root; Node auto-discovers `tests/js/*.test.js`. Covers the
pure helpers in `assets/js/blocks/status-helpers.js` (state copy, failure-reason
mapping, URL parsing, and the `paymentMethodData` extraction — the exact
regression test for the `nylon_pay_data` key-mismatch bug).
