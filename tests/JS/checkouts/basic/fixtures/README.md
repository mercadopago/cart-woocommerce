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
