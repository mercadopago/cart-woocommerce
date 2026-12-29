import { MPCheckoutProFastPayments } from '../../checkouts/basic/mp-checkout-pro-fast-payments';

/**
 * Fast Payments inside the Mercado Pago (Checkout Pro) block — Blocks checkout.
 *
 * Same row behavior as the Classic checkout (MPCheckoutProFastPayments): loading first, the Super
 * Token list when the buyer is eligible, "Other payment methods" as the last option, and the
 * regular Checkout Pro content otherwise. Two Blocks specifics:
 *
 * - Blocks mounts only the active method's content, so the card block is not there to be moved:
 *   the list is rendered into this block's own host (#mp-checkout-super-token-root plus the same
 *   hidden fields as the card block), which the Super Token runtime picks as its render target.
 * - There is no form submit to hand off: basic.block.js finalizes the saved-method payment in its
 *   onPaymentSetup with the same finalizer the card block uses, and sends the hidden fields; the
 *   server (BasicGateway::process_payment) delegates that order to the Custom gateway.
 *
 * The block content exists only while the Mercado Pago method is active: mounting starts the
 * decision and unmounting (destroy) ends it.
 */
// Module constants, not static fields: the Blocks sources target ES2020.
const BLOCKS_SELECTORS = {
  email: '#email',
  host: '[data-fp-cho-pro-host]',
  hostInputs: '#mercadopago-utilities input[name]',
  sessionId: '#mpCardSessionId',
};

const BLOCKS_CLASSES = {
  fastPayments: 'mp-fp-cho-pro-blocks--fast-payments',
};

class MPCheckoutProFastPaymentsBlocks extends MPCheckoutProFastPayments {
  constructor({ win, doc, params, root }) {
    super({ $: win.jQuery, win, doc, params });
    this.root = root;
    this.amount = null;
    this.email = '';
    this.active = false;
    // Blocks mounts a method's content before the cart applies its discount/commission, so the
    // cart total first carries the previous row's fees. Until basic.block.js reports the total
    // with this block's fees (onFeesApplied), the decision waits and the runtime is not loaded.
    this.feesApplied = true;
    this.feesFailed = false;
    this.timers = new Set();
    this.onDocumentClick = (event) => this.onFastPaymentsMethodClicked(event);
    this.onDocumentKeydown = (event) => this.onFastPaymentsMethodKeydown(event);
  }

  // ─── Reads (Blocks overrides) ───────────────────────────────────────────────────────────────

  basicBox() {
    return this.root;
  }

  /** The block content is mounted only while the Mercado Pago method is the active one. */
  isBasicSelected() {
    return this.active;
  }

  isEnabledForRow() {
    return this.active;
  }

  currentAmount() {
    return this.amount;
  }

  buyerEmail() {
    const email =
      this.email?.trim?.() ||
      this.element(BLOCKS_SELECTORS.email)?.value?.trim() ||
      this.window.wc_mercadopago_supertoken_bundle_params?.current_user_email?.trim?.() ||
      '';
    return MPCheckoutProFastPayments.EMAIL_PATTERN.test(email) ? email : null;
  }

  /** The list root; the runtime renames its id on reset, so it is found through the host. */
  listRoot() {
    return this.root?.querySelector(BLOCKS_SELECTORS.host)?.firstElementChild ?? null;
  }

  presentationHost() {
    return this.listRoot();
  }

  hostBox() {
    const listRoot = this.listRoot();
    return listRoot?.classList.contains(MPCheckoutProFastPayments.CLASSES.host) ? listRoot : null;
  }

  hasRenderedFastPayments() {
    return super.hasRenderedFastPayments() && !!this.listRoot()?.querySelector(MPCheckoutProFastPayments.SELECTORS.stMethod);
  }

  /** Paying with a saved method: shown, chosen, and still selected in the runtime. */
  shouldPayWithFastPayments() {
    return (
      this.state.decision === MPCheckoutProFastPayments.DECISION_FAST_PAYMENTS &&
      this.state.choice === MPCheckoutProFastPayments.CHOICE_FAST_PAYMENTS &&
      this.activeIsFastPaymentsMethod() && this.canFinalize()
    );
  }

  canFinalize() {
    const { trigger, authenticator, methods } = this.runtime();
    return typeof this.window.mpSuperTokenFinalizeBlocks === 'function'
      && !!trigger && !!authenticator && !!methods && !!this.window.mpSuperTokenMetrics;
  }

  /** A saved-method attempt is posted from the block's host fields (paymentMethodData). */
  attemptScope() {
    return this.root;
  }

  /**
   * A host field as paymentMethodData() sends it. Unlike a form post, it includes inputs disabled by
   * an ancestor: WooCommerce disables the payment step's fieldset while onPaymentSetup runs.
   */
  attemptField(scope, field) {
    const inputs = scope?.querySelectorAll?.(`${BLOCKS_SELECTORS.hostInputs}[name="mercadopago_custom[${field}]"]`) ?? [];
    if (field === 'amount') return inputs.length === 1 ? this.amount ?? '' : '';
    return inputs.length === 1 && typeof inputs[0].value === 'string' ? inputs[0].value.trim() : '';
  }

  isPayingFastPayments() {
    return this.active && this.shouldPayWithFastPayments();
  }

  /**
   * The hidden fields the runtime filled for the selected method, as Blocks payment data. Sent only
   * for a saved-method payment, so the checkout type and the origin marker the server delegates on
   * are set explicitly.
   */
  paymentMethodData() {
    const sessionId = this.root?.querySelector(BLOCKS_SELECTORS.sessionId);
    if (sessionId && this.window.MP_DEVICE_SESSION_ID) sessionId.value = this.window.MP_DEVICE_SESSION_ID;

    const data = {};
    this.root?.querySelectorAll(BLOCKS_SELECTORS.hostInputs).forEach((input) => {
      data[input.name] = input.value;
    });
    data['mercadopago_custom[amount]'] = this.attemptField(this.root, 'amount');
    data['mercadopago_custom[checkout_type]'] = 'super_token';
    data[MPCheckoutProFastPayments.ORIGIN_FIELD] = MPCheckoutProFastPayments.ORIGIN;
    data[MPCheckoutProFastPayments.VARIANT_FIELD] = this.state.attempt?.telemetry?.ab_variant ?? this.telemetryContext().ab_variant;
    return data;
  }

  // ─── Timers ─────────────────────────────────────────────────────────────────────────────────

  schedule(callback, delay) {
    const timer = setTimeout(() => {
      this.timers.delete(timer);
      callback();
    }, delay);
    this.timers.add(timer);
  }

  clearTimers() {
    this.timers.forEach((timer) => clearTimeout(timer));
    this.timers.clear();
    clearTimeout(this.emailDebounce);
  }

  // ─── Decision (Blocks) ──────────────────────────────────────────────────────────────────────

  decideCheckoutPro(cause) {
    const hosted = this.hostBox();
    if (hosted) this.undecorateHost(hosted);

    this.state.decision = MPCheckoutProFastPayments.DECISION_CHECKOUT_PRO;
    this.state.decisionKey = this.decisionKey();
    this.clearDecisionTimer({ preserveDeadline: cause === 'runtime_unavailable' });
    this.state.choice = null;
    this.root?.classList.remove(BLOCKS_CLASSES.fastPayments);
    this.setRowLoading(this.root, false);
    this.root?.classList.add(MPCheckoutProFastPayments.CLASSES.decided);
    // The control arm never shows the list, so it does not count as "not shown".
    if (cause && !this.isControl()) this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', cause);
    this.completeTelemetryLoading('cho_pro', this.root);
  }

  decideFastPayments(animate) {
    const listRoot = this.listRoot();
    if (!listRoot) {
      this.decideCheckoutPro('missing_box');
      return;
    }

    this.setRowLoading(this.root, false);
    this.root.classList.add(MPCheckoutProFastPayments.CLASSES.decided, BLOCKS_CLASSES.fastPayments);
    this.decorateHost(listRoot, animate);
  }

  settle(generation) {
    if (generation !== this.state.generation || !this.active) return;
    if (this.expireDecisionIfOverdue()) return;

    const email = this.buyerEmail();
    if (this.hasRenderedFastPayments() && !this.runtimeHasOtherEmail(email) && !this.runtimeHasOtherAmount()) {
      this.reportEligibility('eligible');
      this.exposeEligible(generation, () => {
        if (this.active) this.decideFastPayments(true);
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
      this.schedule(() => this.settle(generation), MPCheckoutProFastPayments.TIMING.poll);
      return;
    }

    this.notEligible(this.runtimeHasOtherEmail(email) ? 'stale_buyer' : 'not_eligible');
  }

  decide(generation, deadline) {
    if (generation !== this.state.generation || !this.active) return;
    if (this.expireDecisionIfOverdue()) return;

    if (!this.feesApplied) {
      return;
    }

    const email = this.buyerEmail();
    if (!email || this.amount === null) {
      this.notEligible('', email ? 'no_amount' : 'no_email');
      return;
    }
    if (!this.listRoot()) {
      this.notEligible('missing_box');
      return;
    }

    const deps = this.runtime();
    // The Super Token runtime composes after the SDK loads; the block keeps loading meanwhile.
    if (!deps.trigger || !deps.methods) {
      if (Date.now() < deadline) {
        this.schedule(() => this.decide(generation, deadline), MPCheckoutProFastPayments.TIMING.poll);
      } else {
        this.notEligible('runtime_unavailable');
      }
      return;
    }

    // Renders the stored methods into this block's host, or fetches them for this buyer and amount.
    // Another buyer's session is loaded: the runtime's own e-mail listener reloads it; just wait.
    if (!this.runtimeHasOtherEmail(email)) {
      try {
        this.setRuntimeTelemetry('chopro', this.ab.variant);
        Promise.resolve(this.loadCurrentFastPayments()).catch(() => {
          if (generation === this.state.generation && this.active) this.notEligible('load_error');
        });
      } catch (error) {
        this.notEligible('load_error');
        return;
      }
    }

    this.schedule(() => this.settle(generation), 0);
  }

  startDecision() {
    if (!this.active) return;
    if (this.expireDecisionIfOverdue() || this.feesFailed) {
      this.decideCheckoutPro('');
      return;
    }

    const hosted = this.hostBox();
    if (hosted) this.undecorateHost(hosted);

    this.state.generation += 1;
    this.state.decision = null;
    this.state.decisionKey = null;
    if (this.state.choice !== MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO) this.state.choice = null;
    this.state.pendingKey = this.decisionKey();
    const deadline = this.runtimeAvailabilityDeadline(this.root);
    this.root?.classList.remove(MPCheckoutProFastPayments.CLASSES.decided, BLOCKS_CLASSES.fastPayments);

    this.beginDecision(this.state.generation, deadline);
  }

  later(callback) {
    this.schedule(callback, 0);
  }

  checkoutContext() {
    return 'blocks';
  }

  /** A new buyer or amount: decide again unless this same decision is done or in progress. */
  refreshDecision() {
    if (!this.active) return;
    const key = this.decisionKey();
    if (this.state.decision !== null && this.state.decisionKey === key) return;
    if (this.state.decision === null && this.state.pendingKey === key) return;
    this.startDecision();
  }

  // ─── Inputs from the block ──────────────────────────────────────────────────────────────────

  setAmount(amount) {
    if (amount === this.amount) return;
    this.amount = amount;
    // Still the previous row's total: the decision in progress picks the final one up.
    if (!this.feesApplied) {
      if (this.feesFailed) this.refreshDecision();
      return;
    }
    this.refreshDecision();
  }

  /**
   * Only a confirmed total releases the fee barrier. Failure keeps the conventional checkout;
   * the previous row's total must never become an authorized Fast Payments amount.
   */
  onFeesApplied(amount) {
    if (!this.active || this.expireDecisionIfOverdue()) return;
    if (amount === null || amount === undefined || !Number.isFinite(Number(amount))) {
      this.feesFailed = true;
      this.state.generation += 1;
      this.notEligible('fees_unavailable');
      return;
    }
    this.feesFailed = false;
    this.amount = amount;
    if (this.feesApplied) {
      this.refreshDecision();
      return;
    }
    this.feesApplied = true;
    this.startDecision();
  }

  /** Same debounce as the Super Token e-mail listener, so a typed e-mail is checked once. */
  setEmail(email) {
    if (email === this.email) return;
    this.email = email || '';
    if (this.feesFailed) {
      this.refreshDecision();
      return;
    }
    clearTimeout(this.emailDebounce);
    this.emailDebounce = setTimeout(() => this.refreshDecision(), MPCheckoutProFastPayments.TIMING.emailDebounce);
  }

  // ─── Submit outcomes ────────────────────────────────────────────────────────────────────────

  onFastPaymentsSubmitted() {
    this.state.handingOff = true;
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF', 'blocks');
  }

  /** The block is not mounted, or a submit is under way: the row must not change any more. */
  buyerCommitted() {
    return !this.active || this.state.handingOff || this.state.paying;
  }

  onCheckoutProSubmitted() {
    // A Checkout Pro submit: an eligibility that arrives now must not swap the block.
    this.state.paying = true;
    if (!this.hostBox()) return;
    this.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', this.state.choice || 'implicit');
  }

  /** A new submit, a failed checkout or a failed 3DS challenge: no payment in flight. */
  resetSubmission() {
    this.state.handingOff = false;
    this.state.paying = false;
    // A late completion of the previous submit's authorization is obsolete.
    this.state.attempt = null;
  }

  // ─── Lifecycle ──────────────────────────────────────────────────────────────────────────────

  start({ amount, email, feesApplied = true }) {
    this.active = true;
    this.decisionExpired = false;
    this.amount = amount ?? null;
    this.feesApplied = feesApplied;
    this.feesFailed = false;
    this.email = email || '';
    this.document.addEventListener('click', this.onDocumentClick, true);
    this.document.addEventListener('keydown', this.onDocumentKeydown, true);
    this.document.addEventListener('mp_super_token_payment_method_selected', this.onSavedMethodSelected);
    this.document.addEventListener('mp_fast_payments_bridge_ready', this.onRuntimeReady);
    this.document.addEventListener('supertoken_loaded', this.onRuntimeReady);
    this.startDecision();
  }

  destroy() {
    this.cancelTelemetryLoading();
    this.markPresentation(this.listRoot(), 'cho_pro');
    this.setRuntimeTelemetry('chocustom');
    this.active = false;
    this.clearDecisionTimer();
    this.pendingLoads.clear();
    this.state.generation += 1;
    this.state.attempt = null;
    this.clearTimers();
    this.stopObservingHost();
    this.document.removeEventListener('click', this.onDocumentClick, true);
    this.document.removeEventListener('keydown', this.onDocumentKeydown, true);
    this.document.removeEventListener('mp_super_token_payment_method_selected', this.onSavedMethodSelected);
    this.document.removeEventListener('mp_fast_payments_bridge_ready', this.onRuntimeReady);
    this.document.removeEventListener('supertoken_loaded', this.onRuntimeReady);

    // Same cleanup as the card block: a mounted security code field must not outlive its row.
    const methods = this.runtime().methods;
    try {
      if (methods?.securityFieldsActiveInstance) methods.unmountActiveSecurityCodeInstance?.();
    } catch (error) {
      // The block is going away; nothing else to restore.
    }
  }
}

export { MPCheckoutProFastPaymentsBlocks, BLOCKS_CLASSES, BLOCKS_SELECTORS };
