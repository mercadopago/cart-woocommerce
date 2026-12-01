/**
 * Fast Payments inside the Mercado Pago (Checkout Pro) block — Blocks controller
 * (assets/js/blocks/helpers/checkout-pro-fast-payments.helper.js).
 *
 * The block content is built as basic.block.js renders it (loader, Checkout Pro content, host with
 * the Custom hidden fields) and the fake Super Token runtime renders into the host, as the real one
 * does through #mp-checkout-super-token-root.
 */
const {
  PARAMS,
  STORED_METHODS,
  SELECTORS,
  createRuntime,
  createAbBundle,
  installGlobals,
  removeGlobals,
} = require('../../checkouts/basic/checkout-pro-fast-payments-fixture');
const { MPCheckoutProFastPayments, MPCheckoutProFastPaymentsAb } = require('../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');
const {
  MPCheckoutProFastPaymentsBlocks,
  BLOCKS_CLASSES,
} = require('../../../../assets/js/blocks/helpers/checkout-pro-fast-payments.helper');

const METRIC_TARGET = 'mp_checkout_pro_fast_payments';
const DECIDED = 'mp-fp-cho-pro-decided';
const HOST = 'mp-fp-cho-pro-host';
const ST_ROOT = '#mp-checkout-super-token-root';
const EMAIL = 'buyer@example.test';
const AMOUNT = '150.00';

// The A/B bundle answers on promises: drain them around the timers, then run the 0ms timers they
// schedule (1ms steps: a timer added during a tick only runs on a later one).
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
// Promise callbacks must settle between timer callbacks, as they do in the browser.
const advance = async (ms) => {
  await drain();
  await jest.advanceTimersByTimeAsync(ms);
  for (let round = 0; round < 4; round += 1) {
    await drain();
    await jest.advanceTimersByTimeAsync(1);
  }
  await drain();
};
// decide + settle run on 0ms timers, far below the decision budget.
const flush = () => advance(1);

function buildBlockContent() {
  document.body.innerHTML = `
    <input type="email" id="email" value="" />
    <div class="mp-fp-cho-pro-blocks">
      <div class="mp-fp-cho-pro-loader" role="status"></div>
      <div class="mp-fp-cho-pro-blocks__checkout-pro"><div id="mp-checkout-pro-root"></div></div>
      <div class="mp-fp-cho-pro-blocks__host" data-fp-cho-pro-host="">
        <div id="mp-checkout-super-token-root">
          <div id="mercadopago-utilities" style="display:none;">
            <input type="hidden" id="mp-amount" value="150.00" name="mercadopago_custom[amount]" />
            <input type="hidden" id="mp_checkout_type" name="mercadopago_custom[checkout_type]" value="custom" />
            <input type="hidden" id="cardTokenId" name="mercadopago_custom[token]" value="synthetic-pseudotoken" />
            <input type="hidden" id="mpCardSessionId" name="mercadopago_custom[session_id]" />
          </div>
        </div>
      </div>
    </div>`;
  return document.querySelector('.mp-fp-cho-pro-blocks');
}

describe('Checkout Pro Fast Payments (Blocks checkout)', () => {
  let root;
  let runtime;
  let controller;

  const el = (selector) => document.querySelector(selector);
  const listRoot = () => el(ST_ROOT);
  const metrics = () => window.sendMetric.mock.calls;
  const hasMetric = (name, value) => metrics().some(([n, v, t]) => n === name && (value === undefined || v === value) && t === METRIC_TARGET);

  const create = (runtimeOptions = {}, { withRuntime = true } = {}) => {
    root = buildBlockContent();
    runtime = createRuntime({ target: ST_ROOT, ...runtimeOptions });
    installGlobals({ $: undefined, runtime: withRuntime ? runtime : null });
    window.mpSuperTokenFinalizeBlocks = jest.fn();
    window.mpSuperTokenMetrics = {};
    controller = new MPCheckoutProFastPaymentsBlocks({ win: window, doc: document, params: PARAMS, root });
    return controller;
  };

  const start = async (options = {}) => {
    controller.start({ amount: AMOUNT, email: EMAIL, ...options });
    await flush();
  };

  beforeEach(() => {
    jest.useFakeTimers();
    MPCheckoutProFastPaymentsAb.activeRequest = null;
    MPCheckoutProFastPayments.authorization = null;
  });

  afterEach(() => {
    controller?.destroy();
    controller = null;
    jest.useRealTimers();
    removeGlobals();
    delete window.mpSuperTokenFinalizeBlocks;
    delete window.mpSuperTokenMetrics;
    delete window.MP_DEVICE_SESSION_ID;
    delete window.wc_mercadopago_supertoken_bundle_params;
    document.body.innerHTML = '';
  });

  describe('decision', () => {
    test('unmount abandons a pending loading ID and a new mount completes only its own cycle', async () => {
      const dispatch = jest.spyOn(document, 'dispatchEvent');
      window.melidataReady = Promise.resolve();
      try {
        create();
        await start();
        controller.setAmount('300.00');
        await drain();
        const starts = () => dispatch.mock.calls.map(([event]) => event)
          .filter((event) => event.type === 'mp_super_token_loading_start');
        const ends = () => dispatch.mock.calls.map(([event]) => event)
          .filter((event) => event.type === 'mp_super_token_loading_end');
        const abandoned = starts().at(-1).detail.loading_id;
        controller.destroy();
        await flush();
        expect(ends().filter((event) => event.detail.loading_id === abandoned)).toEqual([]);

        create();
        await start();
        const current = starts().at(-1).detail.loading_id;
        expect(current).not.toBe(abandoned);
        expect(ends().filter((event) => event.detail.loading_id === current))
          .toEqual([expect.objectContaining({ detail: expect.objectContaining({ loaded_as: 'super_token_cho_pro' }) })]);
      } finally {
        dispatch.mockRestore();
        delete window.melidataReady;
      }
    });

    test('an eligible buyer sees the saved methods and "Other payment methods" in the block', async () => {
      create();
      controller.start({ amount: AMOUNT, email: EMAIL });

      // Loading starts before eligibility and assignment.
      expect(root.classList.contains(DECIDED)).toBe(false);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith(AMOUNT);
      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
      expect(listRoot().classList.contains(HOST)).toBe(true);
      expect(listRoot().querySelectorAll(SELECTORS.method)).toHaveLength(STORED_METHODS.length);
      expect(el(`${SELECTORS.otherBlock} ${SELECTORS.other}`)).not.toBeNull();
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_SHOWN', String(STORED_METHODS.length))).toBe(true);
    });

    test('a buyer without saved methods keeps the regular Checkout Pro content', async () => {
      create({ storedMethods: [] });
      await start();

      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
      expect(el(SELECTORS.other)).toBeNull();
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'not_eligible')).toBe(true);
    });

    test('without a valid e-mail the block shows Checkout Pro without asking the runtime', async () => {
      create();
      await start({ email: 'not-an-email' });

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
      expect(metrics()).toHaveLength(0);
    });

    test('the logged-in buyer e-mail is used when the e-mail field is empty', async () => {
      create();
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: EMAIL };
      await start({ email: '' });

      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    });

    test('a missing amount keeps Checkout Pro', async () => {
      create();
      await start({ amount: null });

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    });

    test('a block without the host keeps Checkout Pro', async () => {
      create();
      el('[data-fp-cho-pro-host]').remove();
      await start();

      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'missing_box')).toBe(true);
    });

    test('waits for the runtime and falls back to Checkout Pro when it never composes', async () => {
      create({}, { withRuntime: false });
      await start();
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toBe(false);

      await advance(15100);
      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'runtime_unavailable')).toBe(true);
    });

    test('a runtime that composes late still decides within the budget', async () => {
      create({}, { withRuntime: false });
      await start();
      window.mpSuperTokenTriggerHandler = runtime.trigger;
      window.mpSuperTokenPaymentMethods = runtime.methods;
      window.mpSuperTokenAuthenticator = runtime.authenticator;

      await advance(200);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    });

    test.each([29999, 30000, 31000])('readiness at %i ms after availability recovery cannot renew the total deadline', async (readyAt) => {
      create({}, { withRuntime: false });
      const began = Date.now();
      controller.start({ amount: AMOUNT, email: EMAIL });
      await advance(15100);
      expect(controller.state.decision).toBe('checkout_pro');
      // advance() also drains timers; retain the exact original selection instant.
      await jest.advanceTimersByTimeAsync(readyAt - (Date.now() - began));
      window.mpSuperTokenTriggerHandler = runtime.trigger;
      window.mpSuperTokenPaymentMethods = runtime.methods;
      window.mpSuperTokenAuthenticator = runtime.authenticator;
      runtime.state.renders = false;
      runtime.trigger.loadSuperToken.mockImplementation(() => new Promise(() => {}));
      document.dispatchEvent(new CustomEvent('mp_fast_payments_bridge_ready'));
      await advance(100);

      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
      expect(root.classList.contains('mp-fp-cho-pro-loading')).toBe(false);
      expect(controller.decisionExpired).toBe(true);
      expect(runtime.trigger.loadSuperToken.mock.calls.length).toBe(readyAt < 30000 ? 1 : 0);
    });

    test('readiness before the deadline can finish, and a later total change starts a new decision', async () => {
      create({}, { withRuntime: false });
      await start();
      await advance(20000);
      window.mpSuperTokenTriggerHandler = runtime.trigger;
      window.mpSuperTokenPaymentMethods = runtime.methods;
      window.mpSuperTokenAuthenticator = runtime.authenticator;
      document.dispatchEvent(new CustomEvent('supertoken_loaded'));
      await flush();
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
      await advance(15000);
      controller.setAmount('90.00');
      await flush();
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
      expect(controller.decisionExpired).toBe(false);
    });

    test('a pending SDK request is not replaced by a timeout at six seconds', async () => {
      create({ storedMethods: [] });
      runtime.trigger.isFetchingPaymentMethods = true;
      await start();
      await advance(16000);
      expect(root.classList.contains(DECIDED)).toBe(false);
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toBe(false);
      runtime.trigger.isFetchingPaymentMethods = false;
      await advance(200);
      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'not_eligible')).toBe(true);
    });

    // The runtime starts only when the block opens (Blocks mounts just the active method), so the
    // list can take longer than the Classic row's 3.5s budget: ~3.9s on a mid-range Android.
    test('a list that arrives after the Classic budget (3.9s) is still shown in the block', async () => {
      create();
      runtime.state.renders = false;
      runtime.trigger.isFetchingPaymentMethods = true;
      await start();
      await advance(3900);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);

      runtime.state.stored = true;
      runtime.render();
      runtime.trigger.isFetchingPaymentMethods = false;
      await advance(200);

      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'timeout')).toBe(false);
    });

    // Blocks mounts the block before the cart applies its fees: the first total is the previous
    // row's (e.g. the card commission), and loading the runtime with it showed the list for the
    // wrong amount, then reset it.
    test('waits for the cart to apply this block\'s fees before loading the runtime, then loads it with that total', async () => {
      create();
      await start({ amount: '160.00', feesApplied: false });
      await advance(1500);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();

      controller.onFeesApplied('140.00');
      await advance(200);

      expect(runtime.trigger.loadSuperToken.mock.calls).toEqual([['140.00']]);
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    });

    test('an amount that changes before the fees are applied does not start a decision; the latest one is used', async () => {
      create();
      await start({ amount: '160.00', feesApplied: false });
      controller.setAmount('150.00');
      await advance(500);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();

      controller.onFeesApplied('150.00');
      await advance(200);
      expect(runtime.trigger.loadSuperToken.mock.calls).toEqual([['150.00']]);
    });

    test('a failed fee update keeps conventional Checkout Pro without loading the previous total', async () => {
      create();
      await start({ feesApplied: false });
      controller.onFeesApplied(null);
      await advance(6100);

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'fees_unavailable')).toBe(true);
    });

    test('a fee failure stays conventional after later total and e-mail props without a confirmed fee response', async () => {
      create();
      await start({ feesApplied: false });
      controller.onFeesApplied(null);
      controller.setAmount('90.00');
      controller.setEmail('changed@example.test');
      await advance(3200);
      expect(controller.submissionError()).toBeNull();
      expect(root.classList.contains(DECIDED)).toBe(true);
      expect(root.classList.contains('mp-fp-cho-pro-loading')).toBe(false);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    });

    test('fees applied after the block unmounted do not load the runtime', async () => {
      create();
      await start({ feesApplied: false });
      controller.destroy();
      controller.onFeesApplied('140.00');
      await advance(500);

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    });

    test("another buyer's session is not reloaded by the block: the runtime's listener does it", async () => {
      create({ emailUsed: 'other@example.test' });
      await start();

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      runtime.authenticator.getEmailUsed.mockReturnValue(EMAIL);
      runtime.trigger.loadSuperToken();
      document.dispatchEvent(new Event('supertoken_loaded'));
      await advance(200);

      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    });

    test('a load error keeps Checkout Pro', async () => {
      create();
      runtime.trigger.loadSuperToken.mockImplementation(() => { throw new Error('boom'); });
      await start();

      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'load_error')).toBe(true);
    });

    test('the list root is still found after the runtime renames its id on reset', async () => {
      create();
      await start();
      listRoot().id = 'radio-control-wc-payment-method-options-woo-mercado-pago-custom__content';

      expect(controller.listRoot()).toBe(el('[data-fp-cho-pro-host]').firstElementChild);
      expect(controller.hostBox()).toBe(controller.listRoot());
    });
  });

  describe('buyer and amount changes', () => {
    test('a new amount decides again with that amount', async () => {
      create();
      await start();
      runtime.trigger.loadSuperToken.mockClear();

      controller.setAmount(AMOUNT);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();

      controller.setAmount('180.00');
      // Already in the treatment arm: the loader shows until the new decision.
      expect(root.classList.contains('mp-fp-cho-pro-loading')).toBe(true);
      await flush();
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith('180.00');
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    });

    test('a typed e-mail is checked once, after the Super Token debounce', async () => {
      create({ storedMethods: [] });
      await start({ email: '' });
      runtime.trigger.loadSuperToken.mockClear();

      controller.setEmail('buy');
      controller.setEmail(EMAIL);
      // advance() adds a few 1ms steps for the bundle promises: stop clearly before the 3s debounce.
      await advance(2990);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();

      await advance(20);
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(1);
    });

    test('the same e-mail does not decide again', async () => {
      create();
      await start();
      runtime.trigger.loadSuperToken.mockClear();

      controller.setEmail(EMAIL);
      await advance(3100);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    });

    test('a decision in progress for the same buyer and amount is not restarted', async () => {
      create();
      controller.start({ amount: AMOUNT, email: EMAIL });
      const generation = controller.state.generation;

      controller.refreshDecision();
      expect(controller.state.generation).toBe(generation);
    });
  });

  describe('selection and payment', () => {
    test('an explicit Other choice stays selected after a total refresh', async () => {
      create();
      await start();
      controller.selectCheckoutPro();
      controller.setAmount('90.00');
      await flush();
      expect(controller.state.choice).toBe(MPCheckoutProFastPayments.CHOICE_CHECKOUT_PRO);
      expect(el(`${SELECTORS.other} button`).getAttribute('aria-pressed')).toBe('true');
      expect(controller.shouldPayWithFastPayments()).toBe(false);
    });
    const selectSavedMethod = () => {
      runtime.state.active = STORED_METHODS[0];
      listRoot().querySelector(SELECTORS.method).click();
    };

    test('pays with Fast Payments only after a saved method is chosen', async () => {
      create();
      await start();
      expect(controller.shouldPayWithFastPayments()).toBe(false);

      selectSavedMethod();
      expect(controller.shouldPayWithFastPayments()).toBe(true);
    });

    test('"Other payment methods" goes back to the Checkout Pro redirect', async () => {
      create();
      await start();
      selectSavedMethod();

      el(SELECTORS.other).click();
      expect(controller.shouldPayWithFastPayments()).toBe(false);
      expect(runtime.methods.clearActivePaymentMethod).toHaveBeenCalled();
      expect(el(SELECTORS.other).querySelector('button').getAttribute('aria-pressed')).toBe('true');
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_OTHER_METHODS_SELECTED')).toBe(true);
    });

    test('without the Blocks finalizer a saved choice reports an unavailable payment', async () => {
      create();
      await start();
      selectSavedMethod();
      delete window.mpSuperTokenFinalizeBlocks;

      expect(controller.shouldPayWithFastPayments()).toBe(false);
      expect(controller.submissionError()).toBe('unavailable');
    });

    test('a saved method chosen with the keyboard is paid with Fast Payments', async () => {
      create();
      await start();
      el(SELECTORS.other).click();

      runtime.state.active = STORED_METHODS[0];
      listRoot().querySelector(SELECTORS.method).dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true }));

      expect(controller.shouldPayWithFastPayments()).toBe(true);
      expect(el(SELECTORS.other).querySelector('button').getAttribute('aria-pressed')).toBe('false');
    });

    test('sends the hidden fields the runtime filled, with the device session id, the Super Token type and the origin marker', async () => {
      create();
      await start();
      window.MP_DEVICE_SESSION_ID = 'synthetic-session';

      expect(controller.paymentMethodData()).toEqual({
        'mercadopago_custom[amount]': '150.00',
        // Forced: the server delegates on both, whatever the runtime left in the fields.
        'mercadopago_custom[checkout_type]': 'super_token',
        'mercadopago_custom[fast_payments_origin]': 'cho_pro',
        'mercadopago_custom[fast_payments_ab_variant]': 'cho_pro_B',
        'mercadopago_custom[token]': 'synthetic-pseudotoken',
        'mercadopago_custom[session_id]': 'synthetic-session',
      });
    });

    test('reports the submit outcomes', async () => {
      create();
      await start();

      controller.onCheckoutProSubmitted();
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', 'implicit')).toBe(true);

      controller.onFastPaymentsSubmitted();
      expect(controller.state.handingOff).toBe(true);
      expect(hasMetric('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF', 'blocks')).toBe(true);

      controller.resetSubmission();
      expect(controller.state.handingOff).toBe(false);
    });

    describe('binding to the attempt (PR #1517 review)', () => {
      const PROOF = 'input[name="mercadopago_custom[authorized_pseudotoken]"]';

      // The rest of the Super Token fields of the host (fast-payments-host.php).
      const addSuperTokenFields = () => {
        el('#mercadopago-utilities').insertAdjacentHTML('beforeend', `
          <input type="hidden" name="mercadopago_custom[payment_method_id]" value="" />
          <input type="hidden" name="mercadopago_custom[payment_type_id]" value="" />
          <input type="hidden" name="mercadopago_custom[installments]" value="" />
          <input type="hidden" id="authorized_pseudotoken" name="mercadopago_custom[authorized_pseudotoken]" value="" />`);
      };

      const startWithSavedMethod = async (method = STORED_METHODS[0]) => {
        create();
        addSuperTokenFields();
        await start();
        listRoot().querySelector(`${SELECTORS.method}[data-id="${method.id}"]`).click();
      };

      test('authorizes only this attempt\'s method and accepts only its own proof', async () => {
        await startWithSavedMethod();
        el(PROOF).value = 'synthetic-pseudotoken-card-2';

        const attempt = controller.beginAttempt();
        expect(el(PROOF).value).toBe('');
        const authenticator = controller.attemptAuthenticator(attempt, runtime.authenticator);

        await authenticator.authorizePayment(STORED_METHODS[0].token);
        authenticator.setSuperTokenValidation(true);

        expect(runtime.authenticator.authorizePayment).toHaveBeenCalledWith(STORED_METHODS[0].token);
        expect(runtime.authenticator.setSuperTokenValidation).toHaveBeenCalledWith(true);
        expect(controller.hasAttemptProof(attempt)).toBe(true);
      });

      test('an authorization that ends without a proof (expired simplified authentication) is not accepted', async () => {
        await startWithSavedMethod();
        runtime.state.authorization = 'expired';

        const attempt = controller.beginAttempt();
        await controller.attemptAuthenticator(attempt, runtime.authenticator).authorizePayment(STORED_METHODS[0].token);

        expect(controller.hasAttemptProof(attempt)).toBe(false);
      });

      test('another method chosen before the authorization: the SDK is not called and the attempt is not accepted', async () => {
        await startWithSavedMethod();
        const attempt = controller.beginAttempt();

        listRoot().querySelector(`${SELECTORS.method}[data-id="${STORED_METHODS[1].id}"]`).click();
        await controller.attemptAuthenticator(attempt, runtime.authenticator).authorizePayment(STORED_METHODS[0].token);

        expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
        expect(controller.hasAttemptProof(attempt)).toBe(false);
      });

      test('a token other than the attempt\'s is not authorized', async () => {
        await startWithSavedMethod();
        const attempt = controller.beginAttempt();

        await controller.attemptAuthenticator(attempt, runtime.authenticator).authorizePayment(STORED_METHODS[1].token);

        expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      });

      test('a late completion after a new submit is obsolete', async () => {
        await startWithSavedMethod();
        runtime.state.authorization = 'pending';
        const attempt = controller.beginAttempt();
        const authorized = controller.attemptAuthenticator(attempt, runtime.authenticator).authorizePayment(STORED_METHODS[0].token);

        controller.resetSubmission();
        runtime.state.resolveAuthorization();
        await authorized;

        expect(controller.hasAttemptProof(attempt)).toBe(false);
      });

      test('a credit card attempt without installments is not accepted', async () => {
        await startWithSavedMethod();
        el('input[name="mercadopago_custom[installments]"]').value = '';
        const attempt = controller.beginAttempt();
        await controller.attemptAuthenticator(attempt, runtime.authenticator).authorizePayment(STORED_METHODS[0].token);

        expect(controller.hasAttemptProof(attempt)).toBe(false);
      });

      test('without the runtime authenticator the finalizer keeps reporting it missing', async () => {
        await startWithSavedMethod();

        expect(controller.attemptAuthenticator(controller.beginAttempt(), undefined)).toBeUndefined();
      });
    });

    test('a redirect without the list shown sends no Fast Payments metric', async () => {
      create({ storedMethods: [] });
      await start();
      window.sendMetric.mockClear();

      controller.onCheckoutProSubmitted();
      expect(metrics()).toHaveLength(0);
    });
  });

  describe('unmount', () => {
    test('stops listening and unmounts the security code field', async () => {
      create();
      await start();
      runtime.methods.securityFieldsActiveInstance = {};

      controller.destroy();
      expect(runtime.methods.unmountActiveSecurityCodeInstance).toHaveBeenCalled();

      runtime.state.active = STORED_METHODS[0];
      listRoot().querySelector(SELECTORS.method).click();
      expect(controller.state.choice).toBeNull();
      expect(controller.shouldPayWithFastPayments()).toBe(false);
    });

    test('a pending decision does nothing after unmount', async () => {
      create();
      controller.start({ amount: AMOUNT, email: EMAIL });
      controller.destroy();
      await flush();

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    });
  });
});

describe('Checkout Pro Fast Payments A/B (Blocks checkout)', () => {
  const LOADING = 'mp-fp-cho-pro-loading';
  let root;
  let runtime;
  let controller;
  let ab;

  const metric = (name) => window.sendMetric.mock.calls.filter(([n]) => n === name);

  function setup({ abOptions = {}, runtimeOptions = {}, withBundle = true, mount = true } = {}) {
    root = buildBlockContent();
    runtime = createRuntime({ target: '#mp-checkout-super-token-root', ...runtimeOptions });
    ab = withBundle ? createAbBundle(abOptions) : null;
    installGlobals({ $: undefined, runtime, ab });
    window.mpSuperTokenFinalizeBlocks = jest.fn();
    window.mpSuperTokenMetrics = {};
    controller = new MPCheckoutProFastPaymentsBlocks({ win: window, doc: document, params: PARAMS, root });
    if (mount) controller.start({ amount: AMOUNT, email: EMAIL });
  }

  beforeEach(() => {
    jest.useFakeTimers();
    MPCheckoutProFastPaymentsAb.activeRequest = null;
    MPCheckoutProFastPayments.authorization = null;
  });

  afterEach(() => {
    controller?.destroy();
    controller = null;
    jest.useRealTimers();
    removeGlobals();
    delete window.mpSuperTokenFinalizeBlocks;
    document.body.innerHTML = '';
  });

  test('loading is immediate before eligibility and the draw', () => {
    setup();

    expect(root.classList.contains(DECIDED)).toBe(false);
    expect(root.classList.contains(LOADING)).toBe(true);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    expect(ab.assign).not.toHaveBeenCalled();
    expect(ab.reportResolution).not.toHaveBeenCalled();
  });

  test('control arm: the Checkout Pro stays, the arm is asked only after eligibility', async () => {
    setup({ abOptions: { variant: 'cho_pro_A' } });
    await flush();

    expect(root.classList.contains(LOADING)).toBe(false);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith(AMOUNT);
    expect(ab.assign).toHaveBeenCalledWith({ checkout: 'blocks' });
    expect(ab.reportEligibility).toHaveBeenCalledWith('eligible', { checkout: 'blocks', decision_time_ms: expect.any(Number) });
    // The control arm does not count as shown or not shown.
    expect(metric('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toEqual([]);
    expect(metric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toEqual([]);
    expect(controller.shouldPayWithFastPayments()).toBe(false);
    expect(ab.reportResolution).not.toHaveBeenCalled();
  });

  test('treatment arm: the saved methods replace the Checkout Pro when the decision arrives, without loading', async () => {
    setup({ abOptions: { variant: 'cho_pro_B' } });
    await flush();

    expect(root.classList.contains(LOADING)).toBe(false);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    expect(metric('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(1);
    expect(ab.reportResolution).not.toHaveBeenCalled();
  });

  test('not eligible: out of the test, with no draw and no change', async () => {
    setup({ runtimeOptions: { storedMethods: [] } });
    await flush();

    expect(root.classList.contains(DECIDED)).toBe(true);
    expect(root.classList.contains(LOADING)).toBe(false);
    expect(ab.assign).not.toHaveBeenCalled();
    expect(ab.reportEligibility).toHaveBeenCalledWith('not_eligible', expect.objectContaining({ checkout: 'blocks' }));
    expect(metric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(1);
  });

  test('a buyer who already started paying is left out of the test in both arms', async () => {
    setup();
    controller.onCheckoutProSubmitted();
    await flush();

    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    expect(ab.assign).not.toHaveBeenCalled();
    expect(metric('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toEqual([['MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'buyer_committed', 'mp_checkout_pro_fast_payments', { checkout_row: 'chopro', ab_variant: 'not_available' }]]);
  });

  test('a buyer already in the treatment arm sees the loading when the amount changes', async () => {
    setup();
    await flush();
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);

    controller.setAmount('300.00');
    expect(root.classList.contains(LOADING)).toBe(true);

    await flush();
    expect(root.classList.contains(LOADING)).toBe(false);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(true);
    expect(ab.assign).toHaveBeenCalledTimes(1);
  });

  test('test off: today\'s row and no Super Token call', async () => {
    setup({ abOptions: { active: false } });
    await flush();

    expect(root.classList.contains(DECIDED)).toBe(true);
    expect(root.classList.contains(LOADING)).toBe(false);
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    expect(ab.assign).not.toHaveBeenCalled();
  });

  test('test off and the stylesheet missing: the decision hides the loader by attribute, so only the conventional content stays', async () => {
    setup({ abOptions: { active: false } });
    await flush();

    expect(root.classList.contains(DECIDED)).toBe(true);
    expect(root.classList.contains(LOADING)).toBe(false);
    expect(root.querySelector('.mp-fp-cho-pro-loader').hidden).toBe(true);
  });

  test('test off and already known: an amount change keeps today\'s row without loading and the submit passes at once', async () => {
    setup({ abOptions: { active: false } });
    await flush();
    expect(root.classList.contains(DECIDED)).toBe(true);

    controller.setAmount('300.00');
    expect(root.classList.contains(LOADING)).toBe(false);
    expect(root.classList.contains(DECIDED)).toBe(true);
    expect(controller.submissionError()).toBeNull();
    expect(ab.isActive).toHaveBeenCalledTimes(1);
    expect(ab.assign).not.toHaveBeenCalled();
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
  });

  test('no bundle: today\'s row and no Super Token call after the wait', async () => {
    setup({ withBundle: false });
    await advance(MPCheckoutProFastPaymentsAb.TIMEOUT_MS);

    expect(root.classList.contains(DECIDED)).toBe(true);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
  });

  test('preload without a mounted block confirms nothing; mounting and remounting reuse one active request', async () => {
    setup({ abOptions: { active: false }, mount: false });
    await new MPCheckoutProFastPaymentsAb({ win: window }).isActive();
    expect(ab.reportResolution).not.toHaveBeenCalled();

    const presented = [];
    ab.reportResolution.mockImplementation(() => presented.push(root.classList.contains(DECIDED)));
    controller.start({ amount: AMOUNT, email: EMAIL });
    await flush();
    expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'blocks' }]]);
    expect(presented).toEqual([true]);

    controller.destroy();
    root = buildBlockContent();
    controller = new MPCheckoutProFastPaymentsBlocks({ win: window, doc: document, params: PARAMS, root });
    controller.start({ amount: AMOUNT, email: EMAIL });
    await flush();
    expect(ab.isActive).toHaveBeenCalledTimes(1);
    expect(ab.reportResolution).toHaveBeenCalledTimes(2);
    expect(ab.assign).not.toHaveBeenCalled();
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    // The bundle owns page/context/result deduplication; each applied decision confirms its context.
  });

  test('an eligible buyer with no arm confirms only the applied Checkout Pro fallback', async () => {
    setup({ abOptions: { variant: null } });
    expect(ab.reportResolution).not.toHaveBeenCalled();
    const presented = [];
    ab.reportResolution.mockImplementation(() => presented.push([
      root.classList.contains(DECIDED), root.classList.contains(BLOCKS_CLASSES.fastPayments),
    ]));
    await flush();

    expect(ab.assign).toHaveBeenCalledWith({ checkout: 'blocks' });
    expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'blocks' }]]);
    expect(presented).toEqual([[true, false]]);
  });

  test.each([
    ['inactive', 'destroy'], ['inactive', 'submit'],
    ['null arm', 'destroy'], ['null arm', 'submit'],
  ])('a synchronous %s presentation that triggers %s confirms nothing', async (result, action) => {
    setup({ abOptions: { active: result !== 'inactive', variant: null }, mount: false });
    let interrupted = false;
    const interrupt = (event) => {
      if (interrupted || event.target !== root) return;
      interrupted = true;
      if (action === 'destroy') controller.destroy();
      else controller.onCheckoutProSubmitted();
    };
    document.addEventListener('mp:fast-payments:presentation', interrupt);
    try {
      controller.start({ amount: AMOUNT, email: EMAIL });
      await flush();

      expect(interrupted).toBe(true);
      expect(ab.assign).toHaveBeenCalledTimes(result === 'inactive' ? 0 : 1);
      expect(ab.reportResolution).not.toHaveBeenCalled();
    } finally {
      document.removeEventListener('mp:fast-payments:presentation', interrupt);
    }
  });

  test.each(['inactive', 'null arm'])('a late %s answer after unmount confirms nothing', async (result) => {
    setup();
    let answer;
    ab[result === 'inactive' ? 'isActive' : 'assign'].mockReturnValue(new Promise((resolve) => { answer = resolve; }));
    await flush();
    controller.destroy();
    answer(result === 'inactive' ? false : null);
    await flush();

    expect(ab.reportResolution).not.toHaveBeenCalled();
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
  });

  test.each(['inactive', 'null arm'])('a late %s answer after submit confirms nothing', async (result) => {
    setup();
    let answer;
    ab[result === 'inactive' ? 'isActive' : 'assign'].mockReturnValue(new Promise((resolve) => { answer = resolve; }));
    await flush();
    controller.onCheckoutProSubmitted();
    answer(result === 'inactive' ? false : null);
    await flush();

    expect(ab.reportResolution).not.toHaveBeenCalled();
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
  });

  test('an amount change obsoletes the previous assignment callback and only the current decision confirms', async () => {
    setup();
    let answer;
    ab.assign.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
    await flush();
    controller.setAmount('300.00');
    await flush();
    answer(null);
    await flush();

    expect(controller.state.decisionKey).toContain('300.00');
    expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'blocks' }]]);
  });

  test('literal not_eligible confirms after eligibility and applied presentation, with repeat/remount owned by the bundle', async () => {
    setup({ runtimeOptions: { storedMethods: [] }, mount: false });
    const events = [];
    const record = (event) => { if (event.target === root) events.push('applied'); };
    document.addEventListener('mp:fast-payments:presentation', record);
    try {
      ab.reportEligibility.mockImplementation((result) => events.push(result));
      ab.reportResolution.mockImplementation(() => events.push('confirmed'));
      controller.start({ amount: AMOUNT, email: EMAIL });
      await flush();
      expect(events).toEqual(['not_eligible', 'applied', 'confirmed']);
      expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'blocks' }]]);
      expect(ab.assign).not.toHaveBeenCalled();
      controller.refreshDecision();
      await flush();
      expect(ab.reportResolution).toHaveBeenCalledTimes(1);

      controller.destroy();
      root = buildBlockContent();
      controller = new MPCheckoutProFastPaymentsBlocks({ win: window, doc: document, params: PARAMS, root });
      controller.start({ amount: AMOUNT, email: EMAIL });
      await flush();
      expect(ab.reportResolution).toHaveBeenCalledTimes(2);
      expect(ab.isActive).toHaveBeenCalledTimes(1);
    } finally {
      document.removeEventListener('mp:fast-payments:presentation', record);
    }
  });

  test.each([
    ['cho_pro_A', 'amount'], ['cho_pro_B', 'amount'],
    ['cho_pro_A', 'email'], ['cho_pro_B', 'email'],
  ])('a real %s assignment survives later %s ineligibility without confirming no-group', async (variant, changedInput) => {
    const available = [...STORED_METHODS];
    setup({ abOptions: { variant }, runtimeOptions: { storedMethods: available } });
    await flush();
    expect(controller.ab.variant).toBe(variant);
    expect(ab.assign).toHaveBeenCalledTimes(1);

    available.length = 0;
    if (changedInput === 'amount') controller.setAmount('300.00');
    else controller.setEmail('next-buyer@example.test');
    await advance(changedInput === 'email' ? MPCheckoutProFastPayments.TIMING.emailDebounce : 1);

    expect(ab.reportEligibility).toHaveBeenLastCalledWith('not_eligible', expect.objectContaining({ checkout: 'blocks' }));
    expect(controller.ab.variant).toBe(variant);
    expect(controller.telemetryContext().ab_variant).toBe(variant);
    expect(controller.state.decision).toBe(MPCheckoutProFastPayments.DECISION_CHECKOUT_PRO);
    expect(root.classList.contains(BLOCKS_CLASSES.fastPayments)).toBe(false);
    expect(ab.assign).toHaveBeenCalledTimes(1);
    expect(ab.reportResolution).not.toHaveBeenCalled();
  });

  test.each([
    ['eligibility', 'cho_pro_A'], ['eligibility', 'cho_pro_B'],
    ['presentation', 'cho_pro_A'], ['presentation', 'cho_pro_B'],
  ])('external %s callback re-entering assignment state as %s suppresses no-group confirmation', async (stage, variant) => {
    setup({ runtimeOptions: { storedMethods: [] }, mount: false });
    // State re-entry only: real asynchronous assign/resolveVariant is covered by the sequence above.
    const supplyKnownState = () => { controller.ab.variant = variant; };
    const onPresentation = (event) => { if (event.target === root) supplyKnownState(); };
    if (stage === 'eligibility') ab.reportEligibility.mockImplementationOnce(supplyKnownState);
    else document.addEventListener('mp:fast-payments:presentation', onPresentation);
    try {
      controller.start({ amount: AMOUNT, email: EMAIL });
      await flush();
      expect(controller.ab.variant).toBe(variant);
      expect(ab.assign).not.toHaveBeenCalled();
      expect(ab.reportResolution).not.toHaveBeenCalled();
      expect(controller.state.decision).toBe(MPCheckoutProFastPayments.DECISION_CHECKOUT_PRO);
    } finally {
      document.removeEventListener('mp:fast-payments:presentation', onPresentation);
    }
  });

  test.each(['destroy', 'submit', 'generation'])('not_eligible reporting that re-enters %s confirms only a current decision', async (action) => {
    setup({ runtimeOptions: { storedMethods: [] }, mount: false });
    ab.reportEligibility.mockImplementationOnce(() => {
      if (action === 'destroy') controller.destroy();
      if (action === 'submit') controller.onCheckoutProSubmitted();
      if (action === 'generation') controller.setAmount('300.00');
    });
    controller.start({ amount: AMOUNT, email: EMAIL });
    await flush();

    if (action === 'generation') {
      expect(ab.reportEligibility).toHaveBeenCalledTimes(2);
      expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'blocks' }]]);
    } else {
      expect(ab.reportResolution).not.toHaveBeenCalled();
    }
    expect(ab.assign).not.toHaveBeenCalled();
  });

  test('a submit already in flight cannot become confirmable because eligibility reporting resets submission', async () => {
    setup({ runtimeOptions: { storedMethods: [] }, mount: false });
    runtime.methods.hasStoredPaymentMethods.mockImplementationOnce(() => {
      controller.onCheckoutProSubmitted();
      return false;
    });
    ab.reportEligibility.mockImplementationOnce(() => controller.resetSubmission());
    controller.start({ amount: AMOUNT, email: EMAIL });
    await flush();

    expect(ab.reportEligibility).toHaveBeenCalledWith('not_eligible', expect.any(Object));
    expect(ab.reportResolution).not.toHaveBeenCalled();
  });

  test('presentation unmounting the block leaves a not_eligible confirmation silent', async () => {
    setup({ runtimeOptions: { storedMethods: [] }, mount: false });
    const unmount = (event) => { if (event.target === root) controller.destroy(); };
    document.addEventListener('mp:fast-payments:presentation', unmount);
    try {
      controller.start({ amount: AMOUNT, email: EMAIL });
      await flush();
      expect(ab.reportResolution).not.toHaveBeenCalled();
    } finally {
      document.removeEventListener('mp:fast-payments:presentation', unmount);
    }
  });
});
