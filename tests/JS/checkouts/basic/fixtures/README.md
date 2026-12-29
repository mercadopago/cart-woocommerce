# WooCommerce lifecycle fixtures

These files are unchanged copies from WooCommerce 10.3.5:

- `woocommerce-10.3.5-checkout.js`: https://raw.githubusercontent.com/woocommerce/woocommerce/10.3.5/plugins/woocommerce/client/legacy/js/frontend/checkout.js
- `woocommerce-10.3.5-blockui.js`: https://raw.githubusercontent.com/woocommerce/woocommerce/10.3.5/plugins/woocommerce/client/legacy/js/jquery-blockui/jquery.blockUI.js

WooCommerce is GPL-3.0-or-later. BlockUI retains its original MIT/GPL license notice.
SHA-256 hashes:

```text
174e211753e73f365461a309a6f8586c6242068779700bb046daa6b365d42909  woocommerce-10.3.5-checkout.js
9838c0f46531f21668549956aa677872ae479c87759ee4ef209ddd89f6f4e02a  woocommerce-10.3.5-blockui.js
```

The lifecycle regression loads real jQuery, BlockUI and checkout.js into jsdom before
the plugin. It verifies the native Order Pay submit-handler order and the resulting
overlay, including a rejected second submit during authorization. The separate
cart-refresh cases replay WooCommerce's `update_checkout` → `checkout_error` →
`updated_checkout` sequence against the real plugin controller and finalizer.
Only the SDK/network boundaries and unrelated card-form effects use test doubles;
these checks do not prove a payment against the live SDK or a store.

## Checkout Pro row controller of plugins 8.11.0 and 8.11.1

`mp-checkout-pro-fast-payments-8.11.1.js` is an unchanged copy of
`assets/js/checkouts/basic/mp-checkout-pro-fast-payments.js` at the 8.11.1 release (`master`
`a096cf1eb`; identical in 8.11.0). It has no own restoration of the hosted list.
`tests/JS/checkouts/super-token/adapters/checkout/ChoProHostGuard.integration.test.js` runs the
Super Token CDN mitigation against it, because the mitigation targets stores that
still run those versions; the current controller restores the list by itself and would hide a
broken guard. Do not update this copy when the controller changes.

```text
91bdad97c8abb3dea46cbfe07796c0f89bb79b5ad42f699bce3288a52c8a62b3  mp-checkout-pro-fast-payments-8.11.1.js
```
