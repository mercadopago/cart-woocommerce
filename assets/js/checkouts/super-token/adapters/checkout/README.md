# adapters/checkout/

Checkout-environment adapters: `ClassicCheckout` and `BlocksCheckout` — wire the
use cases into WooCommerce's Classic (`event-handler.js`) and Blocks
(`custom.block.js`) flows.

Populated by **TASK-009** (finalization), which also removes the direct `window.*`
reads from the Classic/Blocks consumers now kept alive by the bridge.

`ChoProHostGuard` is the CDN mitigation for the Checkout Pro row of plugins
8.11.0/8.11.1: it shows the hosted list again when WooCommerce swaps the payment boxes on a
click on the selected row. `bootstrap.ts` injects its DOM, jQuery, plugin signal and metric;
it reads no `window.*` itself and stays inert where the plugin publishes `host_guard`.

Depends on: `useCases/` and `ports/`.
