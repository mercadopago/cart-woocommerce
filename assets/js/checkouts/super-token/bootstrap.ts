/**
 * Bundle entrypoint for the refactored Super Token runtime — the only runtime after the cutover.
 * In dev/self-construct mode this file is built locally (build/super-token/bootstrap.ts.js) and
 * enqueued by CustomGateway; in bundle mode it is the single CDN bundle. Emergency rollback is
 * CDN-first (republish the previous bundle), no longer a per-store toggle.
 *
 * This is a thin orchestrator: it wires the three composition concerns and holds no logic itself.
 * Loading it (1) publishes every legacy-delegation seam to window.mpSuperToken* through the
 * transitional bridge so the still-legacy JS classes delegate each orchestration step to the TS use
 * cases, (2) composes v2.1 and — once the SDK exists — builds and publishes the stateful
 * runtime instances + saved-methods render, and (3) starts the SDK-readiness/init-health resilience.
 *
 * In the pre-cutover hybrid the legacy `mp-super-token.js` still builds the stateful classes and
 * mirrors them to `window.mpSuperToken*`; the runtime composition reuses those instances through
 * typed session adapters (guarded so it never rebuilds them) and the delegation seams keep a
 * fallback path so stores stay safe if a seam fails.
 */
import { CoreMonitorMetricsAdapter } from '@super-token/adapters/platform/CoreMonitorMetricsAdapter';
import type { SuperTokenDomainParams } from '@super-token/adapters/platform/createDomainConfig';
import { SUPER_TOKEN_JS_VERSION } from '@super-token/adapters/platform/constants';
import type { SuperTokenBundleParams } from '@super-token/types/external-globals';
import { publishLegacyDelegationSeams } from '@super-token/composition/legacyDelegationSeams';
import { composeRuntime } from '@super-token/composition/runtimeComposition';
import { startInitializationResilience } from '@super-token/composition/initializationResilience';
import { ensureSuperTokenCss } from '@super-token/adapters/platform/ensureSuperTokenCss';
import { ChoProHostGuard } from '@super-token/adapters/checkout/ChoProHostGuard';
import type { ChoProHostJQuery } from '@super-token/adapters/checkout/ChoProHostGuard';

// Publish the legacy-delegation seams (synchronous, both modes).
publishLegacyDelegationSeams();

// Order + decorate (Phase 5) + render (Phase 6). Platform edge: read the localized params once.
// When they are absent the seam is not published, so the legacy organizePaymentMethodsElements
// keeps its inline reorder + normalize (the decoration would otherwise lack its copy/thumbnails).
const domainParams = window.wc_mercadopago_supertoken_bundle_params as unknown as
  | SuperTokenDomainParams
  | undefined;

// Shared late-bound composition trigger. `buildAndPublishInstances` is a closure created only once
// the asynchronous composition runs, so it cannot be referenced when the resilience watcher starts at
// module load. composeRuntime binds it here; the watcher's card-form recovery path re-invokes it for
// a late SDK that missed the poll window. Idempotent via the trigger-handler guard (PSW-4277).
const recompose: { current: () => void } = { current: () => {} };

// One Core Monitor adapter shared by the runtime composition (compose failures) and the init
// resilience (SDK-readiness + recovery). Lazy SDK read so it works before the SDK exists.
const PARAMS_FALLBACK: SuperTokenBundleParams = {
  plugin_version: '',
  platform_version: '',
  site_id: '',
  cust_id: '',
  location: '',
  platform_id: '',
};
const metrics = new CoreMonitorMetricsAdapter(
  () => window.mpSdkInstance,
  SUPER_TOKEN_JS_VERSION,
  window.wc_mercadopago_supertoken_bundle_params ?? PARAMS_FALLBACK,
);

// Check cached CDN CSS independently; rendering and SDK readiness never await this repair.
ensureSuperTokenCss(metrics);

// CDN mitigation for plugins 8.11.0/8.11.1: keep the hosted Checkout Pro list on screen
// when WooCommerce swaps the payment boxes on a click on the selected row. Independent of the SDK
// and of the composition; inert where the plugin publishes `host_guard`. Never blocks the runtime.
try {
  new ChoProHostGuard({
    document,
    MutationObserver: window.MutationObserver,
    jQuery: () => window.jQuery as unknown as ChoProHostJQuery | undefined,
    pluginGuardsHost: () => !!window.wc_mercadopago_checkout_pro_fast_payments_params?.host_guard,
    reportRestored: () => metrics.choProHostRestored?.(),
  }).start();
} catch (error) {
  // The checkout keeps working without the mitigation.
}

if (domainParams) {
  // The SDK watcher must observe the real composition callback. Starting it before this Promise
  // settles can mark an empty callback as initialized when the SDK was already present.
  void composeRuntime(domainParams, recompose, metrics).then(() => {
    startInitializationResilience(recompose, metrics);
  });
} else {
  startInitializationResilience(recompose, metrics);
}
