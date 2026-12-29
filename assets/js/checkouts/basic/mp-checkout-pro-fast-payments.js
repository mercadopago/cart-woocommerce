/**
 * Fast Payments inside the Checkout Pro (Mercado Pago) row — Classic and Order Pay checkouts
 * (the Blocks checkout extends this class in assets/js/blocks/helpers/checkout-pro-fast-payments.helper.js).
 *
 * Reuses the Super Token runtime owned by the Custom gateway as-is (authentication, rendering,
 * selection and payment) and only re-hosts its list inside the Checkout Pro row. Both rows behave
 * the same way; the only difference is the last option:
 *
 *   card row:          [saved methods] + "New card"                (card form)
 *   Mercado Pago row:  [saved methods] + "Other payment methods"   (Checkout Pro redirect)
 *
 * Lifecycle of the Mercado Pago row:
 * 1. Inert unless the server rendered the decision loader (BasicGateway::isFastPaymentsEnabled():
 *    Super Token available; the card row may be off). Without the card row on the page, the server
 *    also renders this row's own list element (SELECTORS.ownHost), kept hidden inside the row's box.
 * 2. The selected row shows loading during its applicable decision. The A/B arm is drawn only
 *    after eligibility; known control keeps conventional Checkout Pro. Resource availability and
 *    cart fees are separate from an account-methods request. Pro waits at most 30 seconds per
 *    selection; expiry does not cancel the shared request used by cards.
 * 3. Eligible (the runtime rendered saved methods) and in the treatment arm → the list replaces the
 *    Checkout Pro content. Anything else (test off, no e-mail, runtime absent, not eligible, control
 *    arm or failure) → the regular Checkout Pro content, exactly as before this feature.
 * 4. "Other payment methods" is one more selectable option at the end of the "You can also use"
 *    block: with it selected, "Place order" keeps the Checkout Pro redirect. No choice keeps the
 *    buyer on the checkout with the same selection message as the card row. Paying with
 *    a saved method authorizes it with the card row's Super Token finalizer and posts with this row
 *    still selected, plus the `fast_payments_origin` marker: the order keeps this row's
 *    discount/commission and the server hands it to the Custom gateway (BasicGateway::process_payment).
 *
 * The runtime instances are read from the globals the Super Token bridge publishes for Classic
 * consumers (the same ones the Custom checkout handler reads); this script never writes them.
 * WooCommerce replaces the payment section on every `updated_checkout`, so the last decision is
 * re-applied to the new section instead of patching it incrementally.
 */
/**
 * Plugin side of the A/B test of Fast Payments in the Mercado Pago row. The test itself (config,
 * weighted draw, `mp_st_variant` cookie and A/B metrics) lives in the scripts repository bundle
 * `cho-pro-fast-payments/v1`, loaded from a CDN URL the server selects
 * (Scripts::registerCheckoutProFastPaymentsAbAssets). The bundle publishes `window.mpChoProFastPaymentsAb`
 * and dispatches READY_EVENT:
 *
 *   isActive(): Promise<boolean>                                   the test runs on this page
 *   assign(context): Promise<'cho_pro_A' | 'cho_pro_B' | null>   arm of an eligible buyer
 *   reportEligibility(result, context)                             optional, A/B metrics
 *   reportResolution(context)                                      optional, applied decision without an arm
 *
 * The arm is drawn only AFTER the buyer is known to be eligible, so both arms hold the same audience
 * (Fast Payments against no Fast Payments). While an unknown group is resolved the row shows
 * loading. Inactive or unavailable experiments recover conventional Checkout Pro without loading
 * Super Token:
 *
 *   bundle missing, late, failing or inactive → the row stays as today; Super Token is not called
 *   not eligible                              → out of the test: no draw
 *   eligible, cho_pro_B (treatment)          → the list replaces the Checkout Pro, unless the buyer is paying
 *   eligible, cho_pro_A (control) or other   → the Checkout Pro stays
 *
 * Answers are only compared with the two known arms: nothing the bundle returns reaches the DOM.
 */
class MPCheckoutProFastPaymentsAb {
  static GLOBAL = 'mpChoProFastPaymentsAb';
  static READY_EVENT = 'mp:cho-pro-fast-payments-ab:ready';
  static CONTROL = 'cho_pro_A';
  static TREATMENT = 'cho_pro_B';
  // How long the row waits for the bundle, and then for each of its answers, before keeping today's row.
  static TIMEOUT_MS = 3000;
  // One isActive() per page, shared by every controller (Blocks remounts the block content).
  static activeRequest = null;
  // The answer of activeRequest once it settles, kept with the request it belongs to.
  static settledRequest = null;
  static settledActive = null;

  constructor({ win }) {
    this.window = win;
    // undefined = not resolved yet; null = out of the test (no arm).
    this.variant = undefined;
  }

  api() {
    const api = this.window[MPCheckoutProFastPaymentsAb.GLOBAL];
    return api && typeof api.isActive === 'function' && typeof api.assign === 'function' ? api : null;
  }

  /** The bundle API, or null when it is not published within the timeout. */
  waitForApi() {
    const ready = this.api();
    if (ready) return Promise.resolve(ready);

    return new Promise((resolve) => {
      const { READY_EVENT, TIMEOUT_MS } = MPCheckoutProFastPaymentsAb;
      let timer = null;
      const done = () => {
        clearTimeout(timer);
        this.window.removeEventListener?.(READY_EVENT, done);
        resolve(this.api());
      };
      timer = setTimeout(done, TIMEOUT_MS);
      this.window.addEventListener?.(READY_EVENT, done);
    });
  }

  /** One call to the bundle: a throw, a rejection or no answer within the timeout gives null. */
  ask(call) {
    let timer = null;
    const timeout = new Promise((resolve) => {
      timer = setTimeout(() => resolve(null), MPCheckoutProFastPaymentsAb.TIMEOUT_MS);
    });
    const answer = Promise.resolve().then(call).catch(() => null);
    return Promise.race([answer, timeout]).finally(() => clearTimeout(timer));
  }

  isActive() {
    const cls = MPCheckoutProFastPaymentsAb;
    if (!cls.activeRequest) {
      const request = this.waitForApi()
        .then((api) => (api ? this.ask(() => api.isActive()) : false))
        .then((active) => active === true);
      cls.activeRequest = request;
      request.then((active) => {
        if (cls.activeRequest !== request) return;
        cls.settledRequest = request;
        cls.settledActive = active;
      });
    }
    return cls.activeRequest;
  }

  /** The page already knows the test is off (inactive, missing or failing bundle): nothing to wait for. */
  isKnownInactive() {
    const cls = MPCheckoutProFastPaymentsAb;
    return cls.activeRequest !== null && cls.settledRequest === cls.activeRequest && cls.settledActive === false;
  }

  /** Resolves the buyer's arm once per controller: only for an eligible buyer (see the header). */
  resolveVariant(context) {
    if (this.variant !== undefined) return Promise.resolve(this.variant);

    const { CONTROL, TREATMENT } = MPCheckoutProFastPaymentsAb;
    return this.isActive()
      .then((active) => {
        const api = active ? this.api() : null;
        return api ? this.ask(() => api.assign(context)) : null;
      })
      .then((variant) => {
        if (this.variant === undefined) this.variant = variant === CONTROL || variant === TREATMENT ? variant : null;
        return this.variant;
      });
  }

  reportEligibility(result, context) {
    try {
      const api = this.api();
      if (typeof api?.reportEligibility === 'function') api.reportEligibility(result, context);
    } catch (error) {
      // Reporting never breaks the checkout.
    }
  }

  /** Confirms an applied decision without an arm; older bundles need not provide this hook. */
  reportResolution(context) {
    try {
      const api = this.api();
      if (typeof api?.reportResolution === 'function') {
        Promise.resolve(api.reportResolution(context)).catch(() => {});
      }
    } catch (error) {
      // Telemetry, including an asynchronous failure, never delays or breaks the checkout.
    }
  }
}

class MPCheckoutProFastPayments {
  static SELECTORS = {
    form: 'form.checkout',
    orderPayForm: 'form#order_review',
    orderPayError: '.woocommerce-error',
    emailFields: 'form[name="checkout"] input[type="email"], #email, #billing_email',
    basicRadio: '#payment_method_woo-mercado-pago-basic',
    customRadio: '#payment_method_woo-mercado-pago-custom',
    basicBox: 'div.payment_box.payment_method_woo-mercado-pago-basic',
    customBox: 'div.payment_box.payment_method_woo-mercado-pago-custom',
    // Rendered by basic-checkout-container.php only when the card row is not on the page.
    ownHost: '[data-fp-cho-pro-host]',
    ownList: '[data-fp-cho-pro-host] > :first-child',
    stMethod: '.mp-super-token-payment-method',
    stNewCardAccordion: '.mp-super-token-payment-method__accordion',
    stOtherBlock: '.mp-super-token-block--other-mp',
    stPrivacyFooter: '.mp-privacy-policy-footer',
    stDivider: '.mp-payment-methods-list-horizontal-row',
    cardFormLoader: '.mp-checkout-custom-load',
  };

  static CLASSES = {
    loader: 'mp-fp-cho-pro-loader',
    decided: 'mp-fp-cho-pro-decided',
    // The loader covers an applicable unresolved decision, including an unknown group.
    loading: 'mp-fp-cho-pro-loading',
    host: 'mp-fp-cho-pro-host',
    noTransition: 'mp-fp-cho-pro-no-transition',
    hidden: 'mp-fp-cho-pro-hidden',
    other: 'mp-fp-cho-pro-other',
    otherSelected: 'mp-fp-cho-pro-other--selected',
    otherHeader: 'mp-fp-cho-pro-other__header',
    otherIcon: 'mp-fp-cho-pro-other__icon',
    otherContent: 'mp-fp-cho-pro-other__content',
    otherTitle: 'mp-fp-cho-pro-other__title',
    otherDescription: 'mp-fp-cho-pro-other__description',
    otherDescriptionWrapper: 'mp-fp-cho-pro-other__expand',
    createdBlockAttribute: 'data-fp-cho-pro-block',
    // Owned by the Super Token / card form CSS.
    stInitialState: 'mp-initial-state',
    displayNone: 'mp-display-none',
  };

  static TIMING = {
    // Availability and total Pro presentation waits are separate. Neither cancels shared SDK work.
    runtimeAvailability: 15000,
    decisionTimeout: 30000,
    poll: 100,
    // Same debounce and initial check as the Super Token e-mail listener.
    emailDebounce: 3000,
    emailInitialCheck: 1500,
  };

  static METRIC_TARGET = 'mp_checkout_pro_fast_payments';
  static PRESENTATION_ATTRIBUTE = 'data-mp-fast-payments-presentation';
  static PRESENTATION_EVENT = 'mp:fast-payments:presentation';
  static VARIANT_FIELD = 'mercadopago_custom[fast_payments_ab_variant]';
  // Read by BasicGateway::getFastPaymentsSubmissionGateway() (FAST_PAYMENTS_ORIGIN).
  static ORIGIN_FIELD = 'mercadopago_custom[fast_payments_origin]';
  static ORIGIN = 'cho_pro';
  // Super Token fields a saved-method attempt is authorized for (same list as the card row's
  // event-handler.js captureSuperTokenContext), and the proof the authorizer writes for it.
  static ATTEMPT_FIELDS = ['amount', 'payment_method_id', 'payment_type_id', 'installments'];
  static PROOF_FIELD = 'authorized_pseudotoken';
  static EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

  static DECISION_FAST_PAYMENTS = 'fast_payments';
  static DECISION_CHECKOUT_PRO = 'checkout_pro';
  static CHOICE_FAST_PAYMENTS = 'fast_payments';
  static CHOICE_CHECKOUT_PRO = 'checkout_pro';
  // The SDK authorization in progress (attemptAuthenticator): the next one waits for it. Shared by
  // every controller, since the Blocks checkout creates a new one each time the block mounts.
  static authorization = null;

  constructor({ $, win, doc, params }) {
    this.$ = $;
    this.window = win;
    this.document = doc;
    this.params = params || {};
    this.state = {
      generation: 0,
      // Availability window for a runtime that has not composed yet.
      runtimeWaitStartedAt: null,
      runtimeWaitRoot: null,
      decision: null,
      decisionKey: null,
      // Key of the decision in progress, so e-mail checks do not restart equivalent work.
      pendingKey: null,
      choice: null,
      // A saved-method payment is under way (authorization, post, 3DS): the row must not change.
      handingOff: false,
      // Classic and Order Pay phases: the attempt that owns finalization, the armed post,
      // and whether the payment was posted.
      authorizingAttempt: null,
      authorized: false,
      posted: false,
      // The saved-method attempt in progress (captureAttempt): any other one is obsolete.
      attempt: null,
      // The Checkout Pro submit is under way: a late eligibility must not swap the row any more.
      paying: false,
    };
    this.emailDebounce = null;
    this.decisionStartedAt = null;
    this.ab = new MPCheckoutProFastPaymentsAb({ win });
    this.hostObserver = null;
    this.hostVisibilityObserver = null;
    this.hostedBlockTitles = new Map();
    // Card form loaders hidden while hosted, with the state the card row had given them.
    this.cardFormLoaderStates = new Map();
    this.orderPayErrorObserver = null;
    this.telemetryLoading = null;
    this.lastLoadingId = '';
    this.showingInitialCheckoutPro = false;
    this.checkoutUpdating = false;
    this.pendingLoads = new Set();
    this.decisionTimer = null;
    this.decisionDeadlineAt = null;
    this.decisionExpired = false;
    this.deferredDecision = null;
    this.selectionGeneration = 0;
    this.onSavedMethodSelected = () => this.invalidateAttempt();
    this.onRuntimeReady = () => {
      if (this.isBasicSelected() && !this.buyerCommitted() && this.state.decision !== null
        && this.state.decision !== MPCheckoutProFastPayments.DECISION_FAST_PAYMENTS) this.startDecision();
    };
    // Same detection as the Custom checkout handler (event-handler.js isOrderPayPage).
    this.orderPay = !!doc.body?.classList?.contains('woocommerce-order-pay') || !!doc.querySelector('form#order_review');
  }

  /** Classic checkout submits `form.checkout`; Order Pay submits `form#order_review` directly. */
  formSelector() {
    return this.orderPay ? MPCheckoutProFastPayments.SELECTORS.orderPayForm : MPCheckoutProFastPayments.SELECTORS.form;
  }

  // ─── Reads ──────────────────────────────────────────────────────────────────────────────────

  element(selector) {
    return this.document.querySelector(selector);
  }

  runtime() {
    return {
      trigger: this.window.mpSuperTokenTriggerHandler,
      authenticator: this.window.mpSuperTokenAuthenticator,
      methods: this.window.mpSuperTokenPaymentMethods,
      custom: this.window.mpCustomCheckoutHandler,
      // The card row's loaders and Order Pay submission live on its event handler, not on the
      // checkout handler (mp-custom-checkout.js publishes both).
      customEvents: this.window.mpCustomCheckoutHandler?.eventHandler ?? this.window.mpEventHandler,
    };
  }

  basicBox() {
    return this.element(MPCheckoutProFastPayments.SELECTORS.basicBox);
  }

  /**
   * The element the runtime renders the saved methods into: the card row's payment box or, without
   * that row, this row's own list (found through its host: the runtime renames its id on reset).
   */
  listBox() {
    return this.element(MPCheckoutProFastPayments.SELECTORS.customBox)
      ?? this.element(MPCheckoutProFastPayments.SELECTORS.ownList);
  }

  isBasicSelected() {
    return !!this.element(MPCheckoutProFastPayments.SELECTORS.basicRadio)?.checked;
  }

  /** The server renders the loader only where the feature may run (see the file header). */
  isEnabledForRow() {
    return !!this.basicBox()?.querySelector(`:scope > .${MPCheckoutProFastPayments.CLASSES.loader}`);
  }

  currentAmount() {
    try {
      if (this.orderPay) {
        const amount = this.element(this.formSelector())?.querySelector('#mp-amount')?.dataset.mpFastPaymentsOrderPayAmount;
        if (amount) return amount;
      }
      return this.runtime().custom?.cardForm?.getAmount?.() ?? null;
    } catch (error) {
      return null;
    }
  }

  buyerEmail() {
    // Order Pay has no e-mail field: the runtime uses the order's billing e-mail, localized by the
    // Custom gateway as `current_user_email` (CustomGateway::getCheckoutEmailIfAvailable()).
    // Same field lookup as the runtime (SuperTokenEmailListener): the first match in the page.
    const email =
      this.element(MPCheckoutProFastPayments.SELECTORS.emailFields)?.value?.trim() ||
      this.window.wc_mercadopago_supertoken_bundle_params?.current_user_email?.trim?.() ||
      '';
    return MPCheckoutProFastPayments.EMAIL_PATTERN.test(email) ? email : null;
  }

  decisionKey() {
    return `${this.buyerEmail() ?? ''}|${this.currentAmount() ?? ''}`;
  }

  hasStoredFastPayments() {
    try {
      return !!this.runtime().methods?.hasStoredPaymentMethods?.();
    } catch (error) {
      return false;
    }
  }

  hasRenderedFastPayments() {
    try {
      return this.hasStoredFastPayments() && !!this.runtime().methods?.paymentMethodsAreRendered?.();
    } catch (error) {
      return false;
    }
  }

  isFetching() {
    return !!this.runtime().trigger?.isFetchingPaymentMethods;
  }

  /** The runtime still holds another buyer's session: its own e-mail listener will reload it. */
  runtimeHasOtherEmail(email) {
    const used = this.runtime().authenticator?.getEmailUsed?.();
    return !!used && used !== email;
  }

  runtimeHasOtherAmount() {
    const authenticator = this.runtime().authenticator;
    const used = authenticator?.getAmountUsed?.();
    if (used === null || used === undefined) return false;
    const amount = authenticator?.formatAmount?.(this.currentAmount()) ?? this.currentAmount();
    return used !== amount;
  }

  loadCurrentFastPayments() {
    const { trigger, authenticator, methods } = this.runtime();
    const current = this.currentAmount();
    const amount = authenticator?.formatAmount?.(current) ?? current;
    const renderedAmount = methods?.getAmount?.();
    // Another eligibility consumer can advance the shared authenticator before the list reloads.
    // Clear only the old presentation: resetting the authenticator would cancel its shared query.
    if (this.hasStoredFastPayments() && renderedAmount !== null && renderedAmount !== undefined
      && renderedAmount !== amount && !this.runtimeHasOtherAmount()) {
      methods.reset?.();
    }
    const pendingLoads = this.pendingLoads;
    const request = { generation: this.state.generation };
    pendingLoads.add(request);
    try {
      const loading = trigger?.loadSuperToken?.(current);
      const finished = () => pendingLoads.delete(request);
      Promise.resolve(loading).then(finished, finished);
      return loading;
    } catch (error) {
      pendingLoads.delete(request);
      throw error;
    }
  }

  isCurrentLoadPending(generation) {
    const pending = Array.from(this.pendingLoads).some((request) => request.generation === generation);
    // Card cleanup can cancel presentation after this row has started awaiting the shared SDK.
    // Re-enter the real loader while that answer is still pending; its coordinator reuses it.
    if (pending && !this.isFetching() && !this.hasStoredFastPayments()) this.loadCurrentFastPayments();
    return pending || this.isFetching();
  }

  activeIsFastPaymentsMethod() {
    const active = this.runtime().methods?.getActivePaymentMethod?.();
    return !!active && active.id !== 'new_card';
  }

  hostBox() {
    return this.element(`.${MPCheckoutProFastPayments.CLASSES.host}`);
  }

  isHosted() {
    return !!this.hostBox();
  }

  canFinalize() {
    const { trigger, authenticator, methods, customEvents } = this.runtime();
    return typeof this.window.mpSuperTokenFinalizeClassic === 'function'
      && !!trigger && !!authenticator && !!methods
      && typeof customEvents?.validateCheckoutThenContinue === 'function';
  }

  submissionError() {
    // The previous decision may outlive the server-rendered section that offered Fast Payments.
    if (!this.isEnabledForRow()) return null;
    if (this.decisionExpired) return null;
    const reloading = this.basicBox()?.classList.contains(MPCheckoutProFastPayments.CLASSES.loading);
    // A known inactive test always keeps today's row, like the control arm: nothing to wait for.
    const waits = !this.isControl() && !this.ab.isKnownInactive();
    if (waits && (reloading || this.state.decision === null || this.state.decisionKey !== this.decisionKey())) return 'loading';
    if (!this.isHosted() || this.state.choice === MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) return null;
    if (this.state.choice !== MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS || !this.activeIsFastPaymentsMethod()) {
      return 'selection';
    }
    return this.canFinalize() ? null : 'unavailable';
  }

  submissionErrorMessage(reason) {
    const defaultMessage = this.window.wc_mercadopago_custom_checkout_params?.error_messages?.default
      || this.params.default_error_message || '';
    if (reason === 'selection') {
      return this.window.wc_mercadopago_supertoken_bundle_params?.select_payment_method_error_text
        || this.runtime().methods?.SELECT_PAYMENT_METHOD_ERROR_TEXT || defaultMessage;
    }
    if (reason === 'loading') {
      return this.params.loading_text || this.basicBox()?.querySelector('.mp-fp-cho-pro-loader__text')?.textContent?.trim() || defaultMessage;
    }
    return defaultMessage;
  }

  /** Every submit this row refuses (Classic, Order Pay and Blocks) is counted with its reason. */
  reportSubmissionBlocked(reason) {
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED', reason);
  }

  showSubmissionError(reason) {
    const message = this.submissionErrorMessage(reason);
    if (!message) return;
    const { methods, customEvents } = this.runtime();
    if (typeof methods?.showSuperTokenError === 'function' && this.isHosted()) {
      methods.showSuperTokenError(message);
    } else {
      customEvents?.displayCheckoutValidationErrors?.([{ message }]);
    }
  }

  prefersReducedMotion() {
    return !!this.window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
  }

  // ─── Small effects ──────────────────────────────────────────────────────────────────────────

  telemetryContext() {
    try {
      const variant = this.ab.variant ?? this.window.mpFastPaymentsGetTelemetryContext?.()?.ab_variant;
      return { checkout_row: 'chopro', ab_variant: variant === 'cho_pro_A' || variant === 'cho_pro_B' ? variant : 'not_available' };
    } catch (error) {
      return { checkout_row: 'chopro', ab_variant: 'not_available' };
    }
  }

  setRuntimeTelemetry(checkoutRow, variant) {
    try {
      this.window.mpFastPaymentsSetTelemetryContext?.({
        checkout_row: checkoutRow,
        ...(variant === 'cho_pro_A' || variant === 'cho_pro_B' ? { ab_variant: variant } : {}),
      });
    } catch (error) {
      // Older runtimes and failed telemetry must leave the checkout usable.
    }
  }

  presentationHost() {
    return this.listBox();
  }

  markPresentation(host, loadedAs, checkoutRow = 'chopro') {
    if (!host) return;
    host.setAttribute(MPCheckoutProFastPayments.PRESENTATION_ATTRIBUTE, loadedAs);
    if (loadedAs === 'pending') return;
    try {
      host.dispatchEvent(new this.window.CustomEvent(MPCheckoutProFastPayments.PRESENTATION_EVENT, {
        bubbles: true,
        detail: Object.freeze({ checkout_row: checkoutRow, loaded_as: loadedAs, loading_id: this.lastLoadingId }),
      }));
    } catch (error) {
      // Observation is optional; the marker also supports late-loaded consumers.
    }
  }

  dispatchLoadingTelemetry(name, cycle, loadedAs) {
    const ready = this.window.melidataReady;
    if (!ready && !this.window.melidata) return;
    const detail = Object.freeze({
      dateNowInMilliseconds: Date.now(), checkout_row: 'chopro', loading_id: cycle.id,
      ...(loadedAs ? { loaded_as: loadedAs } : {}),
    });
    Promise.resolve(ready).then(() => {
      this.document.dispatchEvent(new this.window.CustomEvent(name, { detail }));
    }).catch(() => {});
  }

  beginTelemetryLoading() {
    this.cancelTelemetryLoading();
    this.setRuntimeTelemetry('chopro');
    this.markPresentation(this.presentationHost(), 'pending');
    this.markPresentation(this.basicBox(), 'pending');
    try {
      let id = this.window.crypto?.randomUUID?.();
      if (!id && this.window.crypto?.getRandomValues) {
        const bytes = this.window.crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        id = [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
      }
      if (!id) return;
      this.telemetryLoading = { id };
      this.lastLoadingId = id;
      this.dispatchLoadingTelemetry('mp_super_token_loading_start', this.telemetryLoading);
    } catch (error) {
      // Missing browser randomness only skips this telemetry pair.
    }
  }

  completeTelemetryLoading(loadedAs, host = this.presentationHost(), present = true) {
    if (this.showingInitialCheckoutPro) return;
    const cycle = this.telemetryLoading;
    this.telemetryLoading = null;
    if (cycle) this.dispatchLoadingTelemetry('mp_super_token_loading_end', cycle, loadedAs);
    if (present) {
      this.markPresentation(this.presentationHost(), loadedAs);
      if (host !== this.presentationHost()) this.markPresentation(host, loadedAs);
    }
  }

  /** Abandoned work has no displayed result; its ID must never complete another cycle. */
  cancelTelemetryLoading() {
    this.telemetryLoading = null;
    this.lastLoadingId = '';
  }

  sendMetric(name, value = 'true', context = this.telemetryContext()) {
    try {
      this.window.sendMetric?.(name, value, MPCheckoutProFastPayments.METRIC_TARGET, context);
    } catch (error) {
      // Metrics never break the checkout.
    }
  }

  isHandingOff() {
    return this.state.handingOff;
  }

  /** The saved-method payment is over (failed, cancelled or replaced): the next submit starts fresh. */
  endHandOff() {
    this.state.handingOff = false;
    this.state.authorizingAttempt = null;
    this.state.authorized = false;
    this.state.posted = false;
    this.state.attempt = null;
    this.removeOriginMarker();
  }

  releaseAttemptOverlay({ scope, formOverlay }) {
    if (formOverlay?.parentNode === scope && !scope.classList.contains('processing')) {
      this.$(scope).unblock?.();
    }
  }

  // ─── Saved-method attempt ───────────────────────────────────────────────────────────────────
  //
  // Same consistency checks as the card row (event-handler.js captureSuperTokenContext /
  // completeSuperTokenRequest): an attempt is posted only with the method, fields and proof it was
  // authorized for. The authorizer can resolve without writing a proof (the simplified
  // authentication expired), so an earlier attempt's proof must never reach this post. This is not
  // an authorization control: the payment API stays the authority on the token (see traps.md).

  /** Where the attempt's Super Token fields are posted from (Blocks: the block's host). */
  attemptScope() {
    return this.element(this.formSelector());
  }

  /** A field as the checkout posts it: a form post leaves disabled inputs out (Blocks overrides it). */
  attemptField(scope, field) {
    const inputs = scope?.querySelectorAll?.(`input[name="mercadopago_custom[${field}]"]:not(:disabled)`) ?? [];
    return inputs.length === 1 && typeof inputs[0].value === 'string' ? inputs[0].value.trim() : '';
  }

  captureAttempt() {
    const scope = this.attemptScope();
    const methods = this.runtime().methods;
    return {
      generation: this.selectionGeneration,
      scope,
      methods,
      // Read the live field even if empty: the Blocks props/runtime may still hold the old
      // e-mail. Only a missing field uses the existing fallback (e.g. Order Pay).
      email: this.element(MPCheckoutProFastPayments.SELECTORS.emailFields)?.value?.trim() ?? this.buyerEmail() ?? '',
      methodToken: methods?.getActivePaymentMethod?.()?.token ?? '',
      fields: MPCheckoutProFastPayments.ATTEMPT_FIELDS.map((field) => this.attemptField(scope, field)),
    };
  }

  /** The row would pay with a saved method now. */
  isPayingFastPayments() {
    return this.isBasicSelected()
      && this.state.choice === MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS
      && this.activeIsFastPaymentsMethod();
  }

  /** Still the attempt in progress, with the same method and fields it started with. */
  isCurrentAttempt(attempt) {
    if (!attempt || this.state.attempt !== attempt || !attempt.scope?.isConnected) return false;
    if (!attempt.methodToken || !this.isPayingFastPayments()) return false;
    const current = this.captureAttempt();
    return current.generation === attempt.generation
      && current.scope === attempt.scope
      && current.methods === attempt.methods
      && current.email === attempt.email
      && current.methodToken === attempt.methodToken
      && current.fields.every((value, index) => value === attempt.fields[index])
      && this.attemptField(attempt.scope, 'checkout_type') === 'super_token'
      && !this.runtimeHasOtherEmail(attempt.email) && !this.runtimeHasOtherAmount();
  }

  invalidateAttempt() {
    this.selectionGeneration += 1;
    this.state.attempt = null;
    this.state.authorized = false;
    this.removeOriginMarker();
  }

  /** Starts a new attempt; it must produce its own proof. */
  beginAttempt() {
    const attempt = this.captureAttempt();
    attempt.telemetry = this.telemetryContext();
    this.setRuntimeTelemetry('chopro', attempt.telemetry.ab_variant);
    this.setVariantField(attempt.scope, attempt.telemetry.ab_variant);
    this.state.attempt = attempt;
    this.clearAttemptProof(attempt);
    return attempt;
  }

  setVariantField(scope, variant) {
    if (!scope) return;
    let field = scope.querySelector(`input[name="${MPCheckoutProFastPayments.VARIANT_FIELD}"]`);
    if (!field) {
      field = this.document.createElement('input');
      field.type = 'hidden';
      field.name = MPCheckoutProFastPayments.VARIANT_FIELD;
      scope.appendChild(field);
    }
    field.value = variant;
  }

  clearAttemptProof(attempt) {
    const name = `mercadopago_custom[${MPCheckoutProFastPayments.PROOF_FIELD}]`;
    attempt.scope?.querySelectorAll?.('input').forEach((input) => {
      if (input.name === name) input.value = '';
    });
  }

  /** The attempt is current and carries the proof of its own method, with complete payment data. */
  hasAttemptProof(attempt) {
    if (!this.isCurrentAttempt(attempt)) return false;
    const field = (name) => this.attemptField(attempt.scope, name);
    const [amount, methodId, typeId, installments] = MPCheckoutProFastPayments.ATTEMPT_FIELDS.map(field);
    return field(MPCheckoutProFastPayments.PROOF_FIELD) === attempt.methodToken
      && amount !== '' && methodId !== '' && typeId !== ''
      && (typeId !== 'credit_card' || (installments !== '' && Number.isFinite(Number(installments)) && Number(installments) > 0));
  }

  /**
   * The authenticator handed to the finalizer: an obsolete attempt does not authorize, and the
   * previous proof is cleared right before the SDK call. The authorizer writes the proof after
   * awaiting the SDK, so an earlier attempt still authorizing could write it over this one: wait
   * for it first (card row pattern, event-handler.js authorizeSuperTokenPayment).
   */
  attemptAuthenticator(attempt, authenticator) {
    if (!authenticator) return authenticator;
    return {
      authorizePayment: async (token) => {
        if (token !== attempt.methodToken || !this.isCurrentAttempt(attempt)) return;
        const cls = MPCheckoutProFastPayments;
        const previous = cls.authorization;
        const authorization = (async () => {
          if (previous) await previous.catch(() => undefined);
          if (!this.isCurrentAttempt(attempt)) return;
          this.clearAttemptProof(attempt);
          await authenticator.authorizePayment(token);
        })();
        cls.authorization = authorization;
        try {
          await authorization;
        } finally {
          if (cls.authorization === authorization) cls.authorization = null;
        }
      },
      setSuperTokenValidation: (value) => {
        if (this.isCurrentAttempt(attempt)) authenticator.setSuperTokenValidation(value);
      },
    };
  }

  /**
   * The finalizer's error effects (list reset, last exception, error notice) for this attempt only.
   * The runtime is shared: a late failure of an obsolete attempt must not reset the selection or
   * the security code of the current one.
   */
  attemptErrorHandlers(attempt, trigger, errorHandler) {
    // The reset runs before the exception is reported and can make the attempt look obsolete
    // (card row pattern, event-handler.js finalizeSuperTokenWithRefactoredFlow).
    let handlingCurrentError = false;
    return {
      triggerHandler: {
        resetSuperTokenOnError: (...args) => {
          if (!this.isCurrentAttempt(attempt)) return;
          handlingCurrentError = true;
          trigger?.resetSuperTokenOnError?.(...args);
        },
        setLastException: (...args) => {
          if (handlingCurrentError) trigger?.setLastException?.(...args);
        },
      },
      errorHandler: {
        handleError: (error) => {
          if (this.isCurrentAttempt(attempt)) errorHandler?.handleError?.(error);
        },
      },
    };
  }

  /** Inside the hosted Custom box, so it is posted with that box's Super Token fields. */
  setOriginMarker() {
    const hostBox = this.hostBox();
    if (!hostBox) return;

    let marker = this.originMarker();
    if (!marker) {
      marker = this.document.createElement('input');
      marker.type = 'hidden';
      marker.name = MPCheckoutProFastPayments.ORIGIN_FIELD;
      hostBox.appendChild(marker);
    }
    marker.value = MPCheckoutProFastPayments.ORIGIN;
  }

  originMarker() {
    return this.element(`input[name="${MPCheckoutProFastPayments.ORIGIN_FIELD}"]`);
  }

  removeOriginMarker() {
    this.originMarker()?.remove();
  }

  deselectFastPayments() {
    const methods = this.runtime().methods;
    try {
      methods?.deselectAllPaymentMethods?.();
      methods?.hideAllPaymentMethodDetails?.();
      methods?.unmountActiveSecurityCodeInstance?.();
      methods?.clearActivePaymentMethod?.();
    } catch (error) {
      // The error name only: a message can carry runtime details.
      this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_DESELECT_ERROR', error?.name || 'unknown');
    }
  }

  setNewCardHidden(customBox, hidden) {
    customBox.querySelectorAll(MPCheckoutProFastPayments.SELECTORS.stNewCardAccordion).forEach((accordion) => {
      if (accordion.classList.contains(MPCheckoutProFastPayments.CLASSES.hidden) === hidden) return;
      accordion.classList.toggle(MPCheckoutProFastPayments.CLASSES.hidden, hidden);
      // Inline `!important`: the Super Token list forces the accordion with scoped `!important` rules
      // whose specificity depends on the active variant, so a stylesheet rule cannot reliably win.
      if (hidden) {
        accordion.style.setProperty('display', 'none', 'important');
      } else {
        accordion.style.removeProperty('display');
      }
    });
  }

  setCardFormLoaderHidden(customBox, hidden) {
    const { displayNone } = MPCheckoutProFastPayments.CLASSES;
    customBox.querySelectorAll(MPCheckoutProFastPayments.SELECTORS.cardFormLoader).forEach((loader) => {
      if (hidden) {
        if (!this.cardFormLoaderStates.has(loader)) this.cardFormLoaderStates.set(loader, loader.classList.contains(displayNone));
        loader.classList.add(displayNone);
        return;
      }
      // Give back the card row's own state: a loader it had already hidden stays hidden, or the
      // shared styles would hide the loaded saved-card list again.
      const ownHidden = this.cardFormLoaderStates.has(loader) ? this.cardFormLoaderStates.get(loader) : false;
      loader.classList.toggle(displayNone, ownHidden);
    });
    if (!hidden) this.cardFormLoaderStates.clear();
  }

  /**
   * The row's own loading state. The class drives the layout; the row's loader is also hidden by
   * attribute, so a missing stylesheet never leaves it on screen after a decision.
   */
  setRowLoading(root, loading) {
    if (!root) return;
    root.classList.toggle(MPCheckoutProFastPayments.CLASSES.loading, loading);
    root.querySelectorAll(`:scope > .${MPCheckoutProFastPayments.CLASSES.loader}`).forEach((loader) => {
      loader.hidden = !loading;
    });
  }

  /** Same entry as the card row; two frames so the initial state is painted first. */
  playEntry(customBox, animate, onVisible) {
    const { stInitialState, noTransition } = MPCheckoutProFastPayments.CLASSES;
    const raf = this.window.requestAnimationFrame?.bind(this.window) ?? ((callback) => setTimeout(callback, 16));

    if (animate && !this.prefersReducedMotion()) {
      customBox.classList.add(stInitialState);
      raf(() => raf(() => {
        customBox.classList.remove(stInitialState);
        onVisible?.();
      }));
      return;
    }

    customBox.classList.add(noTransition);
    customBox.classList.remove(stInitialState);
    raf(() => customBox.classList.remove(noTransition));
    onVisible?.();
  }

  otherOption() {
    return this.element(`.${MPCheckoutProFastPayments.CLASSES.other}`);
  }

  setOtherSelected(selected) {
    const option = this.otherOption();
    if (!option) return;

    option.classList.toggle(MPCheckoutProFastPayments.CLASSES.otherSelected, selected);
    const button = option.querySelector('button');
    button?.setAttribute('aria-pressed', String(selected));
    const expand = option.querySelector(`.${MPCheckoutProFastPayments.CLASSES.otherDescriptionWrapper}`);
    if (expand) {
      button?.setAttribute('aria-expanded', String(selected));
      if (selected) button?.setAttribute('aria-describedby', expand.id);
      else button?.removeAttribute('aria-describedby');
      expand.setAttribute('aria-hidden', String(!selected));
      expand.toggleAttribute('inert', !selected);
    }
  }

  /** "Other payment methods": the Checkout Pro redirect, as one more option of the list. */
  selectCheckoutPro() {
    if (this.state.choice !== MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) {
      this.invalidateAttempt();
      this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_OTHER_METHODS_SELECTED');
    }
    this.state.choice = MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO;
    this.deselectFastPayments();
    // A running authorization is not posted once it sees this choice (postAuthorizedPayment).
    if (!this.state.authorizingAttempt) this.endHandOff();
    this.setOtherSelected(true);
  }

  buildOtherOption() {
    const { CLASSES } = MPCheckoutProFastPayments;
    const title = this.params.other_title || '';
    const description = this.params.other_description || '';

    const option = this.document.createElement('section');
    option.className = CLASSES.other;

    const header = this.document.createElement('button');
    header.className = CLASSES.otherHeader;
    header.type = 'button';
    header.setAttribute('aria-label', title);
    header.setAttribute('aria-pressed', 'false');

    // UX icon for this option (icons/icon-other-payment-methods.svg): 32x24 with its own yellow
    // frame and border, the size of the account money thumbnail.
    const icon = this.document.createElement('span');
    icon.className = CLASSES.otherIcon;
    icon.setAttribute('aria-hidden', 'true');
    const iconImage = this.document.createElement('img');
    iconImage.setAttribute('src', this.params.mp_icon || '');
    iconImage.setAttribute('alt', '');
    icon.appendChild(iconImage);

    const content = this.document.createElement('span');
    content.className = CLASSES.otherContent;
    const titleElement = this.document.createElement('span');
    titleElement.className = CLASSES.otherTitle;
    titleElement.textContent = title;
    content.appendChild(titleElement);
    if (description) {
      // Collapsed until the option is selected (prototype: inline expand).
      const expand = this.document.createElement('span');
      expand.className = CLASSES.otherDescriptionWrapper;
      expand.id = 'mp-fp-cho-pro-other-description';
      expand.setAttribute('aria-hidden', 'true');
      expand.setAttribute('inert', '');
      header.setAttribute('aria-expanded', 'false');
      header.setAttribute('aria-controls', expand.id);
      const descriptionElement = this.document.createElement('span');
      descriptionElement.className = CLASSES.otherDescription;
      descriptionElement.textContent = description;
      expand.appendChild(descriptionElement);
      content.appendChild(expand);
    }

    header.append(icon, content);
    option.appendChild(header);

    option.addEventListener('click', () => this.selectCheckoutPro());
    option.addEventListener('keydown', (event) => {
      if (event.code === 'Space' || event.key === 'Enter') {
        event.preventDefault();
        this.selectCheckoutPro();
      }
    });

    return option;
  }

  /**
   * Prototype V1 (UX Grid "Fast Payments en Checkout Pro"): the option is the last row of the
   * "You can also use" block. A buyer with saved cards only has no such block, so one is created
   * with the runtime's own markup and localized title (same look, same copy as the card row).
   */
  ensureOtherBlock(customBox) {
    const { SELECTORS, CLASSES } = MPCheckoutProFastPayments;
    const created = `[${CLASSES.createdBlockAttribute}]`;
    // The runtime's own block wins. A reset empties the list and the host observer can run before
    // the re-render, creating a block that would be left behind empty (just its title).
    const runtimeBlock = customBox.querySelector(`${SELECTORS.stOtherBlock}:not(${created})`);
    if (runtimeBlock) {
      customBox.querySelectorAll(created).forEach((block) => block.remove());
      this.decorateOtherBlockTitle(customBox, runtimeBlock);
      return runtimeBlock;
    }
    const existing = customBox.querySelector(created);
    if (existing) return existing;

    const block = this.document.createElement('section');
    block.className = 'mp-super-token-block mp-super-token-block--other-mp';
    block.setAttribute(CLASSES.createdBlockAttribute, '');
    block.setAttribute('role', 'group');

    const title = this.window.wc_mercadopago_supertoken_bundle_params?.mp_methods_title || '';
    if (title) {
      block.setAttribute('aria-label', title);
      const header = this.document.createElement('header');
      header.className = 'mp-super-token-block__header';
      const titleElement = this.document.createElement('span');
      titleElement.className = 'mp-super-token-block__title';
      titleElement.textContent = title;
      header.appendChild(titleElement);
      block.appendChild(header);
    }

    const blocks = customBox.querySelectorAll(':scope > .mp-super-token-block');
    const anchor = blocks.length ? blocks[blocks.length - 1].nextSibling : customBox.querySelector(`:scope > ${SELECTORS.stPrivacyFooter}`);
    customBox.insertBefore(block, anchor ?? null);
    return block;
  }

  decorateOtherBlockTitle(customBox, block) {
    if (customBox.querySelector('.mp-super-token-block--saved-cards')) return;
    const title = block.querySelector('.mp-super-token-block__header-info .mp-super-token-block__title');
    const copy = this.window.wc_mercadopago_supertoken_bundle_params?.payment_methods_list_text;
    if (!title || !copy || title.textContent === copy) return;
    if (!this.hostedBlockTitles.has(block)) {
      this.hostedBlockTitles.set(block, { title, text: title.textContent, label: block.getAttribute('aria-label') });
    }
    title.textContent = copy;
    block.setAttribute('aria-label', copy);
  }

  placeOtherOption(customBox) {
    const option = customBox.querySelector(`.${MPCheckoutProFastPayments.CLASSES.other}`) ?? this.buildOtherOption();
    const otherBlock = this.ensureOtherBlock(customBox);

    // Idempotent: re-appending an element already in place would retrigger the host observer.
    if (option.parentNode !== otherBlock || otherBlock.lastElementChild !== option) otherBlock.appendChild(option);
  }

  /** "New card" and its divider have no place in this row; the runtime rebuilds them on render. */
  setDividerHidden(customBox, hidden) {
    customBox.querySelectorAll(MPCheckoutProFastPayments.SELECTORS.stDivider).forEach((divider) => {
      if ((divider.style.getPropertyValue('display') === 'none') === hidden) return;
      if (hidden) {
        divider.style.setProperty('display', 'none', 'important');
      } else {
        divider.style.removeProperty('display');
      }
    });
  }

  /** Re-applies the row-specific changes when the runtime re-renders the hosted list. */
  observeHost(customBox) {
    this.stopObservingHost();
    const Observer = this.window.MutationObserver;
    if (!Observer) return;

    this.hostObserver = new Observer(() => {
      if (!customBox.classList.contains(MPCheckoutProFastPayments.CLASSES.host)) return;
      this.placeOtherOption(customBox);
      this.setNewCardHidden(customBox, true);
      this.setDividerHidden(customBox, true);
      if (this.state.choice === MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) this.setOtherSelected(true);
    });
    this.hostObserver.observe(customBox, { childList: true, subtree: true });
  }

  stopObservingHost() {
    this.hostObserver?.disconnect();
    this.hostObserver = null;
  }

  /** Not eligible (or nothing to decide): the row shows its regular Checkout Pro content. */
  decideCheckoutPro(cause) {
    const basicBox = this.basicBox();
    this.unhost();
    this.state.decision = MPCheckoutProFastPayments.DECISION_CHECKOUT_PRO;
    this.state.decisionKey = this.decisionKey();
    this.clearDecisionTimer({ preserveDeadline: cause === 'runtime_unavailable' });
    if (basicBox) {
      this.setRowLoading(basicBox, false);
      basicBox.classList.add(MPCheckoutProFastPayments.CLASSES.decided);
      this.$(basicBox).show();
    }
    // The control arm never shows the list, so it does not count as "not shown".
    if (cause && !this.isControl()) this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', cause);
    this.completeTelemetryLoading('cho_pro', basicBox);
  }

  /** Eligible: the Fast Payments list takes the place of the Checkout Pro box inside the row. */
  decideFastPayments(customBox, basicBox, animate) {
    const row = basicBox.closest('li');
    if (!row) {
      this.decideCheckoutPro('missing_row');
      return;
    }

    const ownHost = customBox.closest(MPCheckoutProFastPayments.SELECTORS.ownHost);
    ownHost?.style.removeProperty('display');
    row.appendChild(ownHost ?? customBox);
    this.showHostedList(customBox, basicBox);
    this.setRowLoading(basicBox, false);
    basicBox.classList.add(MPCheckoutProFastPayments.CLASSES.decided);
    this.decorateHost(customBox, animate);
    this.observeHostVisibility(customBox, basicBox);
  }

  /** The decision's display: the Checkout Pro box hidden, the hosted list shown. */
  showHostedList(customBox, basicBox) {
    // End any running slide first: jumping to its end applies its own display, overwritten here.
    this.$(basicBox).stop(true, true).hide();
    this.$(customBox).stop(true, true);
    customBox.style.setProperty('display', 'flex', 'important');
  }

  /**
   * Inline styles only: they are what this row owns and writes, so a restoration always ends shown
   * and its own mutations never restore again. Inline `!important` already wins over theme rules.
   */
  isHostedListShown(customBox, basicBox) {
    if (this.$(customBox).is(':animated') || this.$(basicBox).is(':animated')) return false;
    return basicBox.style.display === 'none'
      && customBox.style.getPropertyValue('display') === 'flex'
      && customBox.style.getPropertyPriority('display') === 'important';
  }

  /**
   * WooCommerce (checkout.js payment_method_selected) slides the payment boxes on a click on the
   * radio that is already checked: it hides the visible boxes (this list) and shows the box of the
   * checked row (the hidden Checkout Pro box). The method did not change, so it announces nothing
   * and stops the click's propagation. Watch the boxes' display instead of the click: the observer
   * runs right after that handler, before the page is painted.
   */
  observeHostVisibility(customBox, basicBox) {
    this.stopObservingHostVisibility();
    const Observer = this.window.MutationObserver;
    if (!Observer) return;

    this.hostVisibilityObserver = new Observer(() => this.restoreHostedList('reselect'));
    [customBox, basicBox].forEach((node) => {
      this.hostVisibilityObserver.observe(node, { attributes: true, attributeFilter: ['style'] });
    });
  }

  stopObservingHostVisibility() {
    this.hostVisibilityObserver?.disconnect();
    this.hostVisibilityObserver = null;
  }

  /**
   * The row is still selected but another script swapped its boxes: show the list again, as the
   * card row keeps its own list on screen. Idempotent: this method's own writes find the list shown.
   */
  restoreHostedList(cause) {
    const customBox = this.hostBox();
    const basicBox = this.basicBox();
    if (!customBox || !basicBox || !this.isBasicSelected()) return false;
    if (this.isHostedListShown(customBox, basicBox)) return false;

    this.showHostedList(customBox, basicBox);
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED', cause);
    return true;
  }

  /**
   * Row-independent part of showing Fast Payments in the Mercado Pago row, shared with the Blocks
   * checkout (which hosts the list in its own element instead of moving the Custom payment box).
   */
  decorateHost(customBox, animate) {
    this.setRuntimeTelemetry('chopro', this.ab.variant);
    this.placeOtherOption(customBox);
    // The runtime (re)builds the "new card" accordion and its divider on every render.
    this.setNewCardHidden(customBox, true);
    this.setDividerHidden(customBox, true);
    // The card form never loads in this row; its loader would keep the list hidden.
    this.setCardFormLoaderHidden(customBox, true);
    customBox.classList.add(MPCheckoutProFastPayments.CLASSES.host);
    this.playEntry(customBox, animate);
    this.observeHost(customBox);
    this.completeTelemetryLoading('super_token_cho_pro', customBox);

    if (this.state.decision !== MPCheckoutProFastPayments.DECISION_FAST_PAYMENTS) {
      if (this.state.choice !== MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) {
        this.state.choice = this.activeIsFastPaymentsMethod() ? MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS : null;
      }
      const count = this.runtime().methods?.getStoredPaymentMethods?.()?.length ?? 0;
      this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_SHOWN', String(count));
    }
    this.state.decision = MPCheckoutProFastPayments.DECISION_FAST_PAYMENTS;
    this.state.decisionKey = this.decisionKey();
    this.clearDecisionTimer();

    // The buyer had already chosen "Other payment methods" before the section was refreshed.
    if (this.state.choice === MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) this.setOtherSelected(true);
  }

  /**
   * Another row was picked (or Fast Payments is not shown): give the list back to the card row, or
   * hide this row's own list inside its box again.
   */
  unhost() {
    const customBox = this.hostBox();
    const ownHost = customBox?.closest(MPCheckoutProFastPayments.SELECTORS.ownHost);
    if (ownHost) {
      this.undecorateHost(customBox);
      this.$(customBox).stop(true, true);
      customBox.style.setProperty('display', 'none', 'important');
      ownHost.style.setProperty('display', 'none');
      this.basicBox()?.appendChild(ownHost);
      return;
    }

    const customRadio = this.element(MPCheckoutProFastPayments.SELECTORS.customRadio);
    const customRow = customRadio?.closest('li');
    if (!customBox || !customRow) return;

    this.undecorateHost(customBox);
    customRow.appendChild(customBox);

    if (customRadio.checked) {
      // WooCommerce slid the open boxes up when the card row was picked, this one included while
      // it was still hosted: end that animation first, or it hides the list when it completes.
      this.$(customBox).stop(true, true);
      customBox.style.setProperty('display', 'flex', 'important');
    } else {
      customBox.style.removeProperty('display');
      this.$(customBox).stop(true, true).hide();
    }
  }

  /** Reverts decorateHost(): the list goes back to its card-row shape. */
  undecorateHost(customBox) {
    this.stopObservingHost();
    this.stopObservingHostVisibility();
    this.hostedBlockTitles.forEach(({ title, text, label }, block) => {
      title.textContent = text;
      if (label === null) block.removeAttribute('aria-label');
      else block.setAttribute('aria-label', label);
    });
    this.hostedBlockTitles.clear();
    this.otherOption()?.remove();
    customBox.querySelectorAll(`[${MPCheckoutProFastPayments.CLASSES.createdBlockAttribute}]`).forEach((block) => block.remove());
    this.setNewCardHidden(customBox, false);
    this.setDividerHidden(customBox, false);
    this.setCardFormLoaderHidden(customBox, false);
    customBox.classList.remove(MPCheckoutProFastPayments.CLASSES.host, MPCheckoutProFastPayments.CLASSES.stInitialState);
  }

  // ─── Decision ───────────────────────────────────────────────────────────────────────────────

  settle(generation) {
    if (generation !== this.state.generation || !this.isBasicSelected()) return;
    if (this.expireDecisionIfOverdue()) return;

    const customBox = this.listBox();
    const basicBox = this.basicBox();
    if (!customBox || !basicBox) {
      this.decideCheckoutPro('missing_box');
      return;
    }

    // Loaded while the section was being replaced: render the stored methods into the new one.
    if (this.hasStoredFastPayments() && !this.hasRenderedFastPayments()) {
      try {
        this.setRuntimeTelemetry('chopro', this.ab.variant);
        this.loadCurrentFastPayments();
      } catch (error) {
        // Checked below.
      }
    }

    if (this.hasRenderedFastPayments() && !this.runtimeHasOtherEmail(this.buyerEmail()) && !this.runtimeHasOtherAmount()) {
      this.reportEligibility('eligible');
      this.exposeEligible(generation, () => {
        // Re-read: the section may have been replaced while the arm was resolved.
        const box = this.listBox();
        const row = this.basicBox();
        if (box && row && this.isBasicSelected()) this.decideFastPayments(box, row, true);
      });
      return;
    }

    let pending;
    try {
      pending = this.isCurrentLoadPending(generation);
    } catch (error) {
      this.notEligible('load_error');
      return;
    }
    if (pending) {
      setTimeout(() => this.settle(generation), MPCheckoutProFastPayments.TIMING.poll);
      return;
    }

    this.notEligible(this.runtimeHasOtherEmail(this.buyerEmail()) ? 'stale_buyer' : 'not_eligible');
  }

  decide(generation, deadline) {
    if (generation !== this.state.generation || !this.isBasicSelected()) return;
    if (this.expireDecisionIfOverdue()) return;
    if (this.isHandingOff()) {
      this.deferredDecision = { generation, deadline };
      return;
    }
    if (!this.isEnabledForRow()) return;
    if (this.checkoutUpdating) return;

    const email = this.buyerEmail();
    if (!this.listBox() || !email) {
      this.notEligible(email ? 'missing_custom_gateway' : '', 'no_email');
      return;
    }

    const deps = this.runtime();
    // The Super Token runtime composes after the SDK loads; the row keeps loading meanwhile.
    if (!deps.trigger || !deps.methods) {
      if (Date.now() < deadline) {
        setTimeout(() => this.decide(generation, deadline), MPCheckoutProFastPayments.TIMING.poll);
      } else {
        this.notEligible('runtime_unavailable');
      }
      return;
    }

    // Another buyer's session is loaded: the runtime's own e-mail listener reloads it; just wait.
    if (!this.runtimeHasOtherEmail(email)) {
      try {
        this.setRuntimeTelemetry('chopro', this.ab.variant);
        Promise.resolve(this.loadCurrentFastPayments()).catch(() => {
          if (generation === this.state.generation && this.isBasicSelected()) this.notEligible('load_error');
        });
      } catch (error) {
        this.notEligible('load_error');
        return;
      }
    }

    setTimeout(() => this.settle(generation), 0);
  }

  /** Resource availability only; this never limits a running account-methods request. */
  runtimeAvailabilityDeadline(root) {
    if (
      root.classList.contains(MPCheckoutProFastPayments.CLASSES.decided) ||
      this.state.runtimeWaitRoot !== root ||
      this.state.runtimeWaitStartedAt === null
    ) {
      this.state.runtimeWaitStartedAt = Date.now();
      this.state.runtimeWaitRoot = root;
    }
    return this.state.runtimeWaitStartedAt + MPCheckoutProFastPayments.TIMING.runtimeAvailability;
  }

  /** One total wait per unresolved selection, including cart fees and shared SDK work. */
  startDecisionTimer() {
    if (this.decisionTimer !== null) return;
    if (this.decisionDeadlineAt === null) this.decisionDeadlineAt = Date.now() + MPCheckoutProFastPayments.TIMING.decisionTimeout;
    this.decisionTimer = setTimeout(() => this.expireDecision(), Math.max(0, this.decisionDeadlineAt - Date.now()));
  }

  expireDecision() {
    this.clearDecisionTimer();
    if (!this.isBasicSelected()) return;
    // Retire only Pro's presentation. Cards still owns the shared request and its result.
    this.decisionExpired = true;
    this.state.generation += 1;
    this.pendingLoads.clear();
    const { attempt, authorizingAttempt, posted, paying } = this.state;
    this.invalidateAttempt();
    if (authorizingAttempt && !attempt && !posted && !paying) {
      // Refresh already discarded the saved-method attempt. Its SDK call can finish independently.
      this.deferredDecision = null;
      this.endHandOff();
      this.releaseAttemptOverlay(authorizingAttempt);
    }
    this.notEligible('timeout');
  }

  /** Background tabs can deliver a network answer before an overdue timer callback. */
  expireDecisionIfOverdue() {
    if (!this.decisionExpired && this.decisionDeadlineAt !== null && Date.now() >= this.decisionDeadlineAt) this.expireDecision();
    return this.decisionExpired;
  }

  clearDecisionTimer({ preserveDeadline = false } = {}) {
    clearTimeout(this.decisionTimer);
    this.decisionTimer = null;
    if (!preserveDeadline) this.decisionDeadlineAt = null;
  }

  /** Starts a new decision: the Checkout Pro box goes (back) to its loading state. */
  startDecision() {
    const basicBox = this.basicBox();
    if (!basicBox || !this.isBasicSelected() || !this.isEnabledForRow()) return;
    if (this.expireDecisionIfOverdue()) {
      this.decideCheckoutPro('');
      return;
    }

    this.unhost();
    this.deferredDecision = null;
    this.state.generation += 1;
    this.state.decision = null;
    this.state.decisionKey = null;
    this.state.pendingKey = this.decisionKey();
    const generation = this.state.generation;
    const deadline = this.runtimeAvailabilityDeadline(basicBox);
    basicBox.classList.remove(MPCheckoutProFastPayments.CLASSES.decided);
    if (!this.hostBox()) this.$(basicBox).show();

    this.beginDecision(generation, deadline);
  }

  // ─── A/B ────────────────────────────────────────────────────────────────────────────────────

  isControl() {
    return this.ab.variant === MPCheckoutProFastPaymentsAb.CONTROL;
  }

  isTreatment() {
    return this.ab.variant === MPCheckoutProFastPaymentsAb.TREATMENT;
  }

  later(callback) {
    setTimeout(callback, 0);
  }

  /** Which checkout the row is in, for the A/B bundle (assign / reportEligibility context). */
  checkoutContext() {
    return this.orderPay ? 'order_pay' : 'classic';
  }

  /**
   * Loading starts with selection, before the A/B API answers. Only an active experiment may
   * request eligibility; the group is still assigned after that eligibility is confirmed.
   */
  beginDecision(generation, deadline) {
    const root = this.basicBox();
    this.decisionStartedAt = Date.now();
    this.beginTelemetryLoading();

    // A test already known to be off decides today's row now, so a submit right after a buyer
    // change is not refused while an answer that cannot change is read again.
    const knownInactive = this.ab.isKnownInactive();
    this.showingInitialCheckoutPro = true;
    if (!this.isControl() && !knownInactive) {
      this.setRowLoading(root, true);
      this.startDecisionTimer();
    } else {
      this.decideCheckoutPro('');
    }
    this.showingInitialCheckoutPro = false;

    if (knownInactive) {
      if (this.isUnassignedDecisionCurrent(generation)) {
        this.ab.reportResolution({ checkout: this.checkoutContext() });
      }
      return;
    }

    this.ab.isActive().then((active) => {
      if (generation !== this.state.generation) return;
      if (active) {
        // After the Custom handler hides the list / cancels its load for non-card gateways.
        this.later(() => this.decide(generation, deadline));
        return;
      }
      // Bundle missing, failing or test off: today's row, without calling Super Token.
      if (this.buyerCommitted() || !this.isEnabledForRow()) return;
      if (this.expireDecisionIfOverdue()) return;
      this.decideCheckoutPro('');
      if (this.isUnassignedDecisionCurrent(generation)) {
        this.ab.reportResolution({ checkout: this.checkoutContext() });
      }
    });
  }

  /**
   * An eligible buyer: only now is the arm drawn. The same checks run in both arms before the draw,
   * so a late or already-paying buyer leaves the test in both and the arms keep the same audience.
   */
  exposeEligible(generation, showFastPayments) {
    if (this.buyerCommitted()) {
      this.decideCheckoutPro('buyer_committed');
      return;
    }

    this.ab.resolveVariant({ checkout: this.checkoutContext() }).then((variant) => {
      if (generation !== this.state.generation || this.buyerCommitted() || !this.isEnabledForRow()) return;
      if (this.expireDecisionIfOverdue()) return;
      this.setRuntimeTelemetry(undefined, variant);
      if (this.state.pendingKey !== this.decisionKey() || this.runtimeHasOtherEmail(this.buyerEmail()) || this.runtimeHasOtherAmount()) {
        this.startDecision();
        return;
      }
      if (variant === MPCheckoutProFastPaymentsAb.TREATMENT) {
        showFastPayments();
      } else {
        this.decideCheckoutPro('');
        if (variant === null && this.isUnassignedDecisionCurrent(generation)) {
          this.ab.reportResolution({ checkout: this.checkoutContext() });
        }
      }
    });
  }

  /** Nothing to show: today's row, with the eligibility result for the test. */
  notEligible(cause, eligibility = cause) {
    // Both reporting and presentation can synchronously re-enter the checkout lifecycle.
    const generation = this.state.generation;
    const confirmResolution = eligibility === 'not_eligible' && this.isUnassignedDecisionCurrent(generation);
    this.reportEligibility(eligibility);
    this.decideCheckoutPro(cause);
    if (confirmResolution && this.isUnassignedDecisionCurrent(generation)) {
      this.ab.reportResolution({ checkout: this.checkoutContext() });
    }
  }

  /** Presentation listeners can synchronously replace the row or start payment. */
  isUnassignedDecisionCurrent(generation) {
    return generation === this.state.generation && !this.isControl() && !this.isTreatment()
      && !this.buyerCommitted() && this.isEnabledForRow();
  }

  /** The buyer already started paying (or left the row): the row must not change any more. */
  buyerCommitted() {
    if (!this.isBasicSelected() || this.isHandingOff() || this.state.paying) return true;
    return !!this.element(this.formSelector())?.classList?.contains('processing');
  }

  /** Eligibility of this decision for the A/B metrics of the bundle, with its elapsed time. */
  reportEligibility(result) {
    const context = { checkout: this.checkoutContext() };
    if (this.decisionStartedAt !== null) {
      context.decision_time_ms = Date.now() - this.decisionStartedAt;
      this.decisionStartedAt = null;
    }
    this.ab.reportEligibility(result, context);
  }

  /** The section was replaced: re-apply the last decision synchronously (no loading, no flash). */
  reapplyDecision() {
    this.checkoutUpdating = false;
    const basicBox = this.basicBox();
    if (!basicBox || !this.isBasicSelected() || !this.isEnabledForRow()) {
      this.clearDecisionTimer();
      this.state.generation += 1;
      this.cancelTelemetryLoading();
      return;
    }
    if (this.expireDecisionIfOverdue()) {
      this.decideCheckoutPro('');
      return;
    }
    // WooCommerce re-renders the section only once a post is over: a saved-method payment that
    // ended without checkout_error (e.g. its 3DS was closed) is finished, and its marker is gone.
    if (this.state.posted && !this.state.authorizingAttempt) this.endHandOff();

    if (this.state.decision === null || this.state.decisionKey !== this.decisionKey()) {
      this.startDecision();
      return;
    }

    if (this.state.decision === MPCheckoutProFastPayments.DECISION_CHECKOUT_PRO) {
      basicBox.classList.add(MPCheckoutProFastPayments.CLASSES.decided);
      return;
    }

    const customBox = this.listBox();
    const trigger = this.runtime().trigger;
    if (!trigger || !customBox) {
      this.startDecision();
      return;
    }

    // LoadSuperToken renders stored methods synchronously, before its first await.
    try {
      Promise.resolve(this.loadCurrentFastPayments()).catch(() => {});
    } catch (error) {
      // Checked below.
    }

    if (this.hasRenderedFastPayments()) {
      this.decideFastPayments(customBox, basicBox, false);
    } else {
      this.startDecision();
    }
  }

  // ─── Selection & submit ─────────────────────────────────────────────────────────────────────

  /** The runtime selects a saved row on click and on Enter/Space; both are the buyer's choice. */
  onFastPaymentsMethodKeydown(event) {
    if (event.code === 'Space' || event.key === 'Enter') this.onFastPaymentsMethodClicked(event);
  }

  onFastPaymentsMethodClicked(event) {
    const target = event.target;
    if (!target?.closest?.(`.${MPCheckoutProFastPayments.CLASSES.host}`)) return;
    if (target.closest(`.${MPCheckoutProFastPayments.CLASSES.other}`)) return;
    if (!target.closest(MPCheckoutProFastPayments.SELECTORS.stMethod)) return;

    this.state.choice = MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS;
    this.setOtherSelected(false);
  }

  /**
   * Validates the checkout like the card row (MPEventHandler.validateCheckoutThenContinue, which
   * skips Order Pay itself), then authorizes the saved method with the card row's finalizer (same
   * validation, security code, installments and authorizePayment) and posts with this row still
   * selected. WooCommerce keeps this row's discount/commission on the order and the server hands it
   * to the Custom gateway.
   */
  handOffToFastPayments(event) {
    const finalize = this.window.mpSuperTokenFinalizeClassic;
    const { customEvents } = this.runtime();
    if (!this.canFinalize()) {
      this.showSubmissionError('unavailable');
      return false;
    }

    const attempt = this.beginAttempt();
    this.window.mpSuperTokenMetrics?.registerClickOnPlaceOrderButton?.();
    // Invalid fields show their errors and end here, before any authorization; a choice changed
    // during the validation makes the attempt obsolete.
    customEvents.validateCheckoutThenContinue(event ?? { preventDefault: () => {} }, () => {
      if (this.isCurrentAttempt(attempt)) this.authorizeAttempt(attempt, finalize);
    });
    return false;
  }

  authorizeAttempt(attempt, finalize) {
    const { trigger, authenticator, methods, customEvents } = this.runtime();

    this.state.handingOff = true;
    this.state.authorizingAttempt = attempt;
    // This attempt must produce its own proof: never the one of an earlier attempt or card.
    this.clearAttemptProof(attempt);
    const overlaySelector = ':scope > .blockUI.blockOverlay';
    const previousOverlay = attempt.scope.querySelector(overlaySelector);
    this.callCustom(customEvents, 'showCheckoutClassicLoader');
    const overlay = attempt.scope.querySelector(overlaySelector);
    if (overlay !== previousOverlay) attempt.formOverlay = overlay;

    Promise.resolve()
      .then(() => finalize({
        paymentMethods: methods,
        authenticator: this.attemptAuthenticator(attempt, authenticator),
        ...this.attemptErrorHandlers(attempt, trigger, this.window.mpSuperTokenErrorHandler),
        isOrderPayPage: () => this.orderPay,
        markPaymentReady: () => this.markAttemptReady(attempt),
        submitCheckoutForm: () => this.postAuthorizedPayment(attempt),
        submitOrderPayForm: () => this.postAuthorizedPayment(attempt),
        removeLoader: () => {
          if (this.state.attempt === attempt) this.callCustom(customEvents, 'removePaymentLoaders');
        },
      }))
      .catch((error) => {
        if (!this.isCurrentAttempt(attempt)) return;
        this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_FINALIZE_ERROR', error?.name || 'unknown', attempt.telemetry);
        this.showSubmissionError('unavailable');
      })
      .then(() => {
        if (this.state.authorizingAttempt !== attempt) {
          // Another lifecycle event ended the handoff. Clean up only its leftover overlay.
          if (!this.state.authorizingAttempt && !this.state.posted && !this.state.paying) {
            this.releaseAttemptOverlay(attempt);
          }
          return;
        }
        this.state.authorizingAttempt = null;
        if (this.state.posted) return;
        // Validation or authorization failed (the finalizer already showed or reset it), or the
        // buyer changed the choice meanwhile: the buyer may pay again with this row or the redirect.
        this.endHandOff();
        this.callCustom(customEvents, 'removePaymentLoaders');
        // updated_checkout may already have rebuilt the row while the obsolete authorizer was
        // finishing. Resume that decision with its own generation and remaining time, never a post.
        const decision = this.deferredDecision;
        this.deferredDecision = null;
        if (decision) this.decide(decision.generation, decision.deadline);
      });
  }

  /**
   * The finalizer reports success. An obsolete attempt is dropped; a current one without its own
   * proof (e.g. the simplified authentication expired) fails like the card row's incomplete payment.
   */
  markAttemptReady(attempt) {
    if (!this.isCurrentAttempt(attempt)) return;
    if (this.hasAttemptProof(attempt)) {
      this.state.authorized = true;
      return;
    }
    const { authenticator, trigger, customEvents } = this.runtime();
    try {
      authenticator?.setSuperTokenValidation?.(false);
      // As the checkout_error of the server rejection used to do: a new session with the selection
      // kept, so the next submit authenticates again instead of meeting the same expired one.
      trigger?.resetSuperTokenOnError?.(true);
    } catch (error) {
      // The post is already stopped; the buyer may still pay again or use the redirect.
    }
    this.callCustom(customEvents, 'handleIncompletePayment');
  }

  /** The finalizer authorized the saved method: post it, unless the attempt changed since. */
  postAuthorizedPayment(attempt) {
    if (this.state.attempt !== attempt || !this.state.authorized) return;
    if (!this.hasAttemptProof(attempt)) {
      this.state.authorized = false;
      return;
    }

    this.setOriginMarker();
    this.state.posted = true;
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF', this.orderPay ? 'order_pay' : 'classic');

    if (this.orderPay) {
      // The Custom handler's AJAX pay of #order_review (3DS, errors, redirect), with this row checked.
      this.state.authorized = false;
      this.callCustom(this.runtime().customEvents, 'handle3dsPayOrderFormSubmission');
      return;
    }
    // Re-enters onPlaceOrderCheckoutPro(), which lets this authorized post through once.
    this.$(this.formSelector()).trigger('submit');
    // WooCommerce runs the place order handlers synchronously. Still armed: another handler (a
    // captcha or terms plugin) stopped the post before ours, so nothing was sent. End the attempt;
    // the next submit authorizes again instead of reusing this authorization.
    if (this.state.attempt === attempt && this.state.authorized) {
      this.endHandOff();
      this.callCustom(this.runtime().customEvents, 'removePaymentLoaders');
    }
  }

  callCustom(target, method) {
    try {
      target?.[method]?.();
    } catch (error) {
      // The card handler's loaders never break this row's payment.
    }
  }

  onPlaceOrderCheckoutPro(event) {
    // The authorized saved-method post (postAuthorizedPayment): WooCommerce sends it now, only while
    // the attempt still carries its own proof.
    if (this.state.authorized) {
      this.state.authorized = false;
      if (this.hasAttemptProof(this.state.attempt)) return true;
      this.endHandOff();
      this.callCustom(this.runtime().customEvents, 'removePaymentLoaders');
      return false;
    }
    // A second click while the finalizer runs.
    if (this.state.authorizingAttempt) return false;
    // A second click while the card row's validation of this attempt runs: that validation goes on
    // with it (MPEventHandler drops a validation started meanwhile without continuing it).
    if (this.state.attempt && this.runtime().customEvents?.isValidating) return false;
    // Any earlier saved-method attempt is over (e.g. its 3DS was closed): this submit starts fresh.
    this.endHandOff();

    this.runtime().methods?.hideSuperTokenError?.();
    // An integration can change the buyer without input/updated_checkout. Reconcile the host
    // through its existing decision for every non-control state checked by submissionError(),
    // including an inactive/missing experiment. The runtime still owns e-mail/session reloads.
    if (this.isEnabledForRow() && !this.isControl()) this.onBuyerEmailChanged();
    // Last defence for a swap the observer could not see (no MutationObserver, or a swap in the
    // same task as this submit): the buyer sees the list, its message and the chosen method before
    // anything is refused or authorized.
    if (this.isHosted()) this.restoreHostedList('submit');
    const error = this.submissionError();
    if (error) {
      this.reportSubmissionBlocked(error);
      this.showSubmissionError(error);
      return false;
    }

    if (!this.isHosted()) {
      // A Checkout Pro submit: an eligibility that arrives now must not swap the row.
      this.state.paying = true;
      return true;
    }

    if (this.state.choice === MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS && this.activeIsFastPaymentsMethod()) {
      return this.handOffToFastPayments(event);
    }

    // The buyer explicitly chose "Other payment methods".
    this.state.paying = true;
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', this.state.choice || 'implicit');
    return true;
  }

  // ─── Lifecycle ──────────────────────────────────────────────────────────────────────────────

  onPaymentMethodSelected() {
    if (this.isBasicSelected()) {
      if (!this.isHosted()) this.startDecision();
      return;
    }

    this.state.generation += 1;
    this.pendingLoads.clear();
    this.clearDecisionTimer();
    this.decisionExpired = false;
    this.invalidateAttempt();
    this.setRowLoading(this.basicBox(), false);
    this.cancelTelemetryLoading();
    this.endHandOff();
    this.state.paying = false;
    this.state.decision = null;
    this.state.decisionKey = null;
    this.state.pendingKey = null;
    this.state.choice = null;
    this.unhost();
    this.setRuntimeTelemetry('chocustom');
    const customSelected = !!this.element(MPCheckoutProFastPayments.SELECTORS.customRadio)?.checked;
    this.markPresentation(this.presentationHost(), customSelected ? 'super_token' : 'cho_pro', 'chocustom');
  }

  onBuyerEmailChanged() {
    if (!this.isBasicSelected() || this.isHandingOff()) return;
    const key = this.decisionKey();
    if (this.state.decision !== null && this.state.decisionKey === key) return;
    // A decision for this same buyer/amount is already running: reuse it.
    if (this.state.decision === null && this.state.pendingKey === key) return;

    this.state.decision = null;
    this.unhost();
    this.startDecision();
  }

  init() {
    // Classic and Order Pay only: on the Blocks checkout the block bundles its own controller.
    if (!this.element(this.formSelector())) return;
    // The A/B state is read with the page, so the row decides without waiting when it opens; only
    // where the server rendered the row's loader, so the bundle fetches no config elsewhere.
    if (this.isEnabledForRow()) this.ab.isActive();

    const $body = this.$(this.document.body);

    $body.on('payment_method_selected', () => this.onPaymentMethodSelected());
    $body.on('update_checkout', () => {
      // The shared radio-change script also emits this on Order Pay, which has no cart update.
      if (this.orderPay) return;
      this.checkoutUpdating = true;
      this.invalidateAttempt();
      if (this.isBasicSelected()) this.startDecision();
    });
    $body.on('updated_checkout', () => this.reapplyDecision());
    $body.on('checkout_error', () => {
      // A refresh response emits update_checkout first. Only updated_checkout confirms its total.
      this.state.paying = false;
      this.endHandOff();
    });

    // Same triggers as the Super Token e-mail listener: debounced `input`, plus an initial check.
    this.$(this.document).on('input', MPCheckoutProFastPayments.SELECTORS.emailFields, () => {
      clearTimeout(this.emailDebounce);
      this.emailDebounce = setTimeout(() => this.onBuyerEmailChanged(), MPCheckoutProFastPayments.TIMING.emailDebounce);
    });
    setTimeout(() => this.onBuyerEmailChanged(), MPCheckoutProFastPayments.TIMING.emailInitialCheck);
    this.document.addEventListener('click', (event) => this.onFastPaymentsMethodClicked(event), true);
    this.document.addEventListener('keydown', (event) => this.onFastPaymentsMethodKeydown(event), true);
    this.document.addEventListener('mp_super_token_payment_method_selected', this.onSavedMethodSelected);
    this.document.addEventListener('mp_fast_payments_bridge_ready', this.onRuntimeReady);
    this.document.addEventListener('supertoken_loaded', this.onRuntimeReady);

    if (this.orderPay) {
      this.bindOrderPay();
    } else {
      // WooCommerce calls triggerHandler on the form itself (no bubbling), so bind to the form.
      this.$(MPCheckoutProFastPayments.SELECTORS.form).on(
        'checkout_place_order_woo-mercado-pago-basic',
        (event) => this.onPlaceOrderCheckoutPro(event),
      );
    }
    this.startDecision();
  }

  /**
   * Order Pay posts #order_review directly (no checkout_place_order_* / checkout_error events). A
   * saved-method choice stops that post; once authorized, the Custom handler's AJAX pay posts the
   * form with this row checked and prepends `.woocommerce-error` on failure.
   */
  bindOrderPay() {
    const $form = this.$(MPCheckoutProFastPayments.SELECTORS.orderPayForm);
    $form.on('submit', (event) => {
      if (!this.isBasicSelected()) return undefined;
      if (this.onPlaceOrderCheckoutPro(event) !== false) return undefined;

      event.preventDefault();
      event.stopImmediatePropagation();
      // WooCommerce's earlier submitOrder handler already blocked #order_review. Like the card
      // row's deferred cleanup, release a refused submit after all synchronous handlers finish.
      // A current validation/authorization or a newer attempt keeps ownership of its own loader.
      const generation = this.selectionGeneration;
      const attempt = this.state.attempt;
      Promise.resolve().then(() => {
        if (generation !== this.selectionGeneration || attempt !== this.state.attempt) return;
        if (this.state.attempt || this.state.authorizingAttempt || this.state.posted || this.state.paying) return;
        $form.unblock?.();
      });
      return false;
    });

    const form = $form.get(0);
    const Observer = this.window.MutationObserver;
    if (!form || !Observer) return;

    // A failed pay attempt ends the saved-method payment. Only an error added now counts: the
    // previous attempt's error stays in the form until the next response replaces it.
    const errorSelector = MPCheckoutProFastPayments.SELECTORS.orderPayError;
    const isError = (node) => node.nodeType === 1 && (node.matches?.(errorSelector) || !!node.querySelector?.(errorSelector));
    this.orderPayErrorObserver = new Observer((mutations) => {
      if (!this.state.posted) return;
      if (mutations.some((mutation) => Array.from(mutation.addedNodes).some(isError))) this.endHandOff();
    });
    this.orderPayErrorObserver.observe(form, { childList: true });
  }
}

// Bundled by the Blocks checkout (basic.block.js) for the shared row behavior; as an enqueued
// Classic script it starts itself.
if (typeof module !== 'undefined' && module.exports) {
  module.exports = { MPCheckoutProFastPayments, MPCheckoutProFastPaymentsAb };
} else {
  (($) => {
    if (!$) return;

    $(() => {
      new MPCheckoutProFastPayments({
        $,
        win: window,
        doc: document,
        params: window.wc_mercadopago_checkout_pro_fast_payments_params,
      }).init();
    });
  })(window.jQuery);
}
