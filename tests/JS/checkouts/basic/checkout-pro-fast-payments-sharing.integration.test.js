const { composeRuntime } = require('@super-token/composition/runtimeComposition');
const { accountMoney, creditCard } = require('../super-token/core/fixtures');
const { MPCheckoutProFastPayments, MPCheckoutProFastPaymentsAb } = require('../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');
const { MPCheckoutProFastPaymentsBlocks } = require('../../../../assets/js/blocks/helpers/checkout-pro-fast-payments.helper');
const {
  loadJQuery, buildCheckout, createRuntime, installGlobals, removeGlobals, PARAMS, SELECTORS,
} = require('./checkout-pro-fast-payments-fixture');

const $ = loadJQuery();
const params = {
  site_id: 'MLB', intl: 'pt-BR', currency: 'BRL', platform_id: 'fixture', store_language_copy: true,
  current_user_email: '', payment_methods_thumbnails: {},
  input_helper_message: { installments: {}, securityCode: {} },
  input_title: {}, placeholders: {},
  saved_cards_title: 'Saved cards', saved_card_title: 'Saved card', mp_methods_title: 'Other methods',
  payment_methods_list_text: 'Saved methods', account_money_text: 'Account money',
};
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
const advance = async (ms = 120) => {
  await drain();
  for (let i = 0; i < ms; i += 20) {
    await jest.advanceTimersByTimeAsync(Math.min(20, ms - i));
    await drain();
  }
};

describe('Checkout Pro and cards over the actual shared Super Token runtime', () => {
  let controller;
  let sdk;
  let complete;
  let card;
  let listeners;
  let priorGlobals;
  let amount;
  let block;

  beforeAll(() => new Promise((resolve) => $(resolve)));

  beforeEach(async () => {
    jest.useFakeTimers();
    MPCheckoutProFastPaymentsAb.activeRequest = null;
    priorGlobals = new Set(Object.keys(window));
    listeners = jest.spyOn(document, 'addEventListener');
    buildCheckout({ basicChecked: false });
    const ids = { checkout_type: 'mp_checkout_type', amount: 'mp-amount', payment_method_id: 'paymentMethodId', payment_type_id: 'paymentTypeId', installments: 'cardInstallments' };
    Object.entries(ids).forEach(([field, id]) => { document.querySelector(`[name="mercadopago_custom[${field}]"]`).id = id; });
    const token = document.createElement('input');
    token.type = 'hidden';
    token.id = 'cardTokenId';
    token.name = 'mercadopago_custom[token]';
    document.querySelector(SELECTORS.customBox).appendChild(token);
    const shell = createRuntime();
    installGlobals({ $, runtime: shell });
    amount = '150.00';
    card = shell.custom.eventHandler;
    Object.assign(card.cardForm, {
      getAmount: () => amount, initCardForm: jest.fn().mockResolvedValue(), formMounted: false,
    });
    shell.custom.cardForm = card.cardForm;
    delete window.mpSuperTokenTriggerHandler;
    delete window.mpSuperTokenPaymentMethods;
    delete window.mpSuperTokenAuthenticator;
    sdk = {
      authenticator: jest.fn().mockResolvedValue({
        getSimplifiedAuth: () => Promise.resolve(true),
        getFastPaymentToken: () => Promise.resolve('fixture-fast-payment'),
      }),
      getAccountPaymentMethods: jest.fn(() => new Promise((resolve) => { complete = resolve; })),
      getSDKInstanceId: () => 'fixture-sdk',
    };
    window.mpSdkInstance = sdk;
    window.wc_mercadopago_supertoken_bundle_params = params;
    await composeRuntime(params, { current: () => {} }, { sendMetric: jest.fn() });
    expect(window.mpSuperTokenTriggerHandler).toBeDefined();
    controller = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    controller.init();
  });

  afterEach(() => {
    block?.destroy();
    block = null;
    controller?.unhost();
    listeners.mock.calls.forEach(([name, fn, options]) => document.removeEventListener(name, fn, options));
    $(document).off();
    $(document.body).off();
    $.timers.splice(0);
    $.fx.stop();
    jest.clearAllTimers();
    jest.useRealTimers();
    jest.restoreAllMocks();
    removeGlobals();
    Object.keys(window).filter((key) => !priorGlobals.has(key) && key.startsWith('mp')).forEach((key) => { delete window[key]; });
    document.body.replaceChildren();
    document.body.className = '';
  });

  function selectBasic() {
    document.querySelector(SELECTORS.basicRadio).checked = true;
    card.handlePaymentMethodSelected();
    $(document.body).trigger('payment_method_selected');
  }

  async function selectCards() {
    document.querySelector(SELECTORS.customRadio).checked = true;
    $(document.body).trigger('payment_method_selected');
    const loading = card.handleUpdatedCheckout();
    await drain();
    return { loading };
  }

  async function resolveMethods() {
    complete({ data: [accountMoney(), creditCard()] });
    await advance();
    expect(window.mpSuperTokenPaymentMethods.hasStoredPaymentMethods()).toBe(true);
  }

  test.each(['pending', 'ready'])('cards to Checkout Pro reuses a %s SDK query for the same buyer and total', async (stage) => {
    const { loading } = await selectCards();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    if (stage === 'ready') await resolveMethods();
    selectBasic();
    await advance();
    if (stage === 'pending') await resolveMethods();
    await loading;
    await advance();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    expect(sdk.authenticator.mock.calls[0][0]).toBe('150.00');
  });

  test.each(['pending', 'ready'])('Checkout Pro to cards reuses a %s SDK query for the same buyer and total', async (stage) => {
    selectBasic();
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    if (stage === 'ready') await resolveMethods();
    const { loading } = await selectCards();
    if (stage === 'pending') await resolveMethods();
    await loading;
    expect(window.mpSuperTokenPaymentMethods.paymentMethodsAreRendered()).toBe(true);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test('a shared runtime request taking more than fifteen seconds still completes the selected Checkout Pro row', async () => {
    selectBasic();
    await advance(16000);
    expect(document.querySelector(SELECTORS.basicBox).classList).toContain('mp-fp-cho-pro-loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    await resolveMethods();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  test('Checkout Pro waits for the actual checkout update before querying its different total', async () => {
    const { loading } = await selectCards();
    await resolveMethods();
    await loading;
    selectBasic();
    $(document.body).trigger('update_checkout');
    await advance();
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    amount = '90.00';
    $(document.body).trigger('updated_checkout');
    await advance();
    expect(sdk.authenticator.mock.calls.map(([value]) => value)).toEqual(['150.00', '90.00']);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    await resolveMethods();
    expect(window.mpSuperTokenAuthenticator.getAmountUsed()).toBe('90.00');
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  test('returning to Checkout Pro after card fees keeps loading until its new SDK query finishes', async () => {
    selectBasic();
    await advance();
    await resolveMethods();
    amount = '194.97';
    const { loading } = await selectCards();
    await resolveMethods();
    await loading;
    selectBasic();
    $(document.body).trigger('update_checkout');
    amount = '150.00';
    $(document.body).trigger('updated_checkout');
    await advance();
    expect(sdk.authenticator.mock.calls.map(([value]) => value)).toEqual(['150.00', '194.97', '150.00']);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(document.querySelector(SELECTORS.basicBox).classList).toContain('mp-fp-cho-pro-loading');
    await advance(7500);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(document.querySelector(SELECTORS.basicBox).classList).toContain('mp-fp-cho-pro-loading');
    await resolveMethods();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  test('a shared eligibility consumer cannot make an old rendered list current before the new query resolves', async () => {
    const { loading } = await selectCards();
    await resolveMethods();
    await loading;
    const pendingEligibility = window.mpSuperTokenAuthenticator.getSmartTransferPaymentMethods('90.00', 'buyer@example.test');
    await advance();
    expect(sdk.authenticator).toHaveBeenCalledTimes(2);
    amount = '90.00';
    selectBasic();
    await advance();
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    await resolveMethods();
    await pendingEligibility;
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    expect(window.mpSuperTokenPaymentMethods.getAmount()).toBe('90.00');
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  test('an actual e-mail input change starts the new identity and ignores the older SDK answer', async () => {
    selectBasic();
    await advance();
    const older = complete;
    const email = document.getElementById('billing_email');
    email.value = 'changed@example.test';
    email.dispatchEvent(new Event('input', { bubbles: true }));
    await advance(3300);
    expect(sdk.authenticator).toHaveBeenCalledTimes(2);
    expect(sdk.authenticator.mock.calls[1].slice(0, 2)).toEqual(['150.00', 'changed@example.test']);
    older({ data: [accountMoney()] });
    await advance();
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    await resolveMethods();
    expect(window.mpSuperTokenAuthenticator.getEmailUsed()).toBe('changed@example.test');
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  test('a failed SDK query can be retried by reopening Checkout Pro', async () => {
    sdk.getAccountPaymentMethods.mockRejectedValueOnce(new Error('fixture SDK failure'));
    selectBasic();
    await advance();
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    selectBasic();
    await advance();
    await resolveMethods();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
  });

  function mountBlocks({ feesApplied = true } = {}) {
    const root = document.createElement('div');
    root.className = 'mp-fp-cho-pro-blocks';
    const host = document.createElement('div');
    host.setAttribute('data-fp-cho-pro-host', '');
    host.appendChild(document.querySelector(SELECTORS.customBox));
    root.appendChild(host);
    document.body.appendChild(root);
    block = new MPCheckoutProFastPaymentsBlocks({ win: window, doc: document, params: PARAMS, root });
    block.start({ amount, email: 'buyer@example.test', feesApplied });
    return root;
  }

  async function reachDecisionAge(startedAt, age) {
    await jest.advanceTimersByTimeAsync(age - (Date.now() - startedAt));
    await drain();
  }

  // The shared account-methods cap (30 s from enqueue) ends the SDK wait at the
  // same deadline as the Pro presentation; a late SDK answer is discarded and never reopens the row.
  test.each(['classic', 'order_pay', 'blocks'])('%s releases Pro at thirty seconds together with the shared account-methods cap and ignores a late result', async (mode) => {
    if (mode === 'order_pay') {
      $(document.body).off();
      jest.clearAllTimers();
      const form = document.querySelector('form');
      form.id = 'order_review';
      form.classList.remove('checkout');
      document.getElementById('billing_email').remove();
      document.body.classList.add('woocommerce-order-pay');
      window.wc_mercadopago_supertoken_bundle_params = { ...params, current_user_email: 'buyer@example.test' };
      delete window.mpSuperTokenTriggerHandler;
      await composeRuntime(window.wc_mercadopago_supertoken_bundle_params, { current: () => {} }, { sendMetric: jest.fn() });
      controller = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
      controller.init();
    }
    const startedAt = Date.now();
    const root = mode === 'blocks' ? mountBlocks() : document.querySelector(SELECTORS.basicBox);
    if (mode !== 'blocks') selectBasic();
    const current = mode === 'blocks' ? block : controller;
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    await reachDecisionAge(startedAt, 29999);
    expect(root.classList).toContain('mp-fp-cho-pro-loading');
    expect(current.submissionError()).toBe('loading');
    await reachDecisionAge(startedAt, 30000);
    expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    expect(current.hostBox()).toBeNull();
    expect(current.submissionError()).toBeNull();
    expect(window.mpSuperTokenTriggerHandler.isFetchingPaymentMethods).toBe(false);
    complete({ data: [accountMoney(), creditCard()] });
    await advance();
    expect(window.mpSuperTokenPaymentMethods.hasStoredPaymentMethods()).toBe(false);
    document.dispatchEvent(new Event('supertoken_loaded'));
    current.startDecision();
    await advance();
    expect(current.hostBox()).toBeNull();
    expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    expect(current.submissionError()).toBeNull();
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    if (mode !== 'blocks') expect(current.onPlaceOrderCheckoutPro()).toBe(true);
  });

  test('Classic cart rechecks and a late fee update cannot renew or reopen the thirty-second selection', async () => {
    const startedAt = Date.now();
    selectBasic();
    $(document.body).trigger('update_checkout');
    await reachDecisionAge(startedAt, 20000);
    $(document.body).trigger('update_checkout');
    await reachDecisionAge(startedAt, 29999);
    expect(controller.submissionError()).toBe('loading');
    await reachDecisionAge(startedAt, 30000);
    expect(controller.onPlaceOrderCheckoutPro()).toBe(true);
    amount = '90.00';
    $(document.body).trigger('updated_checkout');
    await advance();
    expect(controller.submissionError()).toBeNull();
    expect(controller.hostBox()).toBeNull();
    expect(sdk.getAccountPaymentMethods).not.toHaveBeenCalled();
  });

  test.each(['classic', 'blocks'])('a late experiment answer in %s cannot beat a suspended thirty-second timer', async (mode) => {
    let finishAssignment;
    window.mpChoProFastPaymentsAb.assign.mockImplementation(() => new Promise(resolve => { finishAssignment = resolve; }));
    const startedAt = Date.now();
    const root = mode === 'blocks' ? mountBlocks() : document.querySelector(SELECTORS.basicBox);
    if (mode !== 'blocks') selectBasic();
    await advance();
    await resolveMethods();
    expect(finishAssignment).toEqual(expect.any(Function));
    // A background tab can resume network microtasks before an overdue timer callback runs.
    jest.setSystemTime(startedAt + 30001);
    finishAssignment('cho_pro_B');
    await drain();
    const current = mode === 'blocks' ? block : controller;
    expect(current.hostBox()).toBeNull();
    expect(current.submissionError()).toBeNull();
    expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test('Blocks includes pending fees in its thirty-second budget and ignores their late response', async () => {
    const startedAt = Date.now();
    const root = mountBlocks({ feesApplied: false });
    await reachDecisionAge(startedAt, 30000);
    block.onFeesApplied('90.00');
    block.setAmount('80.00');
    block.setEmail('changed@example.test');
    await advance(3300);
    expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    expect(block.submissionError()).toBeNull();
    expect(block.shouldPayWithFastPayments()).toBe(false);
    expect(sdk.getAccountPaymentMethods).not.toHaveBeenCalled();
  });

  test('a Blocks fee response at twenty-five seconds leaves only five seconds for the real SDK query', async () => {
    const startedAt = Date.now();
    const root = mountBlocks({ feesApplied: false });
    await reachDecisionAge(startedAt, 25000);
    block.onFeesApplied('90.00');
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    await reachDecisionAge(startedAt, 29999);
    expect(root.classList).toContain('mp-fp-cho-pro-loading');
    await reachDecisionAge(startedAt, 30000);
    expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    await resolveMethods();
    expect(block.hostBox()).toBeNull();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  // The shared cap abandoned the first query at thirty seconds, so the next selection queries again.
  test('after expiry, selecting cards and Pro again starts a new SDK query with a new thirty-second window', async () => {
    const startedAt = Date.now();
    selectBasic();
    await advance();
    await reachDecisionAge(startedAt, 30000);
    expect(controller.onPlaceOrderCheckoutPro()).toBe(true);
    const { loading } = await selectCards();
    selectBasic();
    await advance();
    expect(controller.submissionError()).toBe('loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    await resolveMethods();
    await loading;
    expect(controller.hostBox()).not.toBeNull();
    await advance(31000);
    expect(controller.hostBox()).not.toBeNull();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
  });

  test('an unmounted Blocks timeout cannot expire the replacement block or cancel its shared SDK query', async () => {
    const startedAt = Date.now();
    const oldRoot = mountBlocks();
    await advance(10000);
    block.destroy();
    oldRoot.remove();
    buildCheckout({ basicChecked: false });
    const newRoot = mountBlocks();
    // Resolve inside the shared thirty-second cap; the old block's timer still fires later.
    await reachDecisionAge(startedAt, 20000);
    expect(newRoot.classList).toContain('mp-fp-cho-pro-loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    await resolveMethods();
    await reachDecisionAge(startedAt, 30001);
    expect(block.hostBox()).not.toBeNull();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test.each(['pending', 'ready'])('cards to Blocks reuses the %s SDK query after cancelling only presentation', async (stage) => {
    const { loading } = await selectCards();
    if (stage === 'ready') await resolveMethods();
    document.querySelector(SELECTORS.basicRadio).checked = true;
    card.handlePaymentMethodSelected();
    const root = mountBlocks();
    await advance();
    if (stage === 'pending') await resolveMethods();
    await loading;
    expect(root.querySelector(SELECTORS.host)).not.toBeNull();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test.each(['pending', 'ready'])('Blocks to cards reuses the %s SDK query after unmount', async (stage) => {
    const root = mountBlocks();
    await advance();
    if (stage === 'ready') await resolveMethods();
    block.destroy();
    root.remove();
    buildCheckout({ basicChecked: false });
    const { loading } = await selectCards();
    if (stage === 'pending') await resolveMethods();
    await loading;
    expect(window.mpSuperTokenPaymentMethods.paymentMethodsAreRendered()).toBe(true);
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test('Blocks does not query the previous total before its fee response', async () => {
    const { loading } = await selectCards();
    await resolveMethods();
    await loading;
    mountBlocks({ feesApplied: false });
    block.setAmount('90.00');
    await advance(7000);
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    block.onFeesApplied('90.00');
    await advance();
    expect(sdk.authenticator.mock.calls.map(([value]) => value)).toEqual(['150.00', '90.00']);
    await resolveMethods();
    expect(block.hostBox()).not.toBeNull();
  });

  test('Blocks waits for shared eligibility that advanced ahead of the rendered card amount', async () => {
    const { loading } = await selectCards();
    await resolveMethods();
    await loading;
    const pendingEligibility = window.mpSuperTokenAuthenticator.getSmartTransferPaymentMethods('90.00', 'buyer@example.test');
    await advance();
    amount = '90.00';
    const root = mountBlocks();
    await advance();
    expect(block.hostBox()).toBeNull();
    expect(root.classList).toContain('mp-fp-cho-pro-loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    await resolveMethods();
    await pendingEligibility;
    await advance();
    expect(block.hostBox()).not.toBeNull();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    expect(window.mpSuperTokenPaymentMethods.getAmount()).toBe('90.00');
  });

  test.each(['success', 'failure'])('late card cleanup in Blocks waits for the shared SDK %s without a second query', async (result) => {
    jest.clearAllTimers();
    $(document.body).off();
    let rejectMethods;
    if (result === 'failure') sdk.getAccountPaymentMethods.mockImplementation(() => new Promise((resolve, reject) => { rejectMethods = reject; }));
    document.querySelector(SELECTORS.basicRadio).checked = true;
    const root = mountBlocks();
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    expect(card.getSuperTokenDeps().superTokenTriggerHandler).toBe(window.mpSuperTokenTriggerHandler);
    card.handlePaymentMethodSelected();
    expect(window.mpSuperTokenTriggerHandler.isFetchingPaymentMethods).toBe(false);
    await advance(7500);
    expect(root.classList).toContain('mp-fp-cho-pro-loading');
    if (result === 'success') {
      await resolveMethods();
      expect(block.hostBox()).not.toBeNull();
    } else {
      rejectMethods(new Error('fixture SDK failure'));
      await advance();
      expect(block.hostBox()).toBeNull();
      expect(root.classList).not.toContain('mp-fp-cho-pro-loading');
    }
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
  });

  test('Order Pay uses its order e-mail and loads without a cart-update event', async () => {
    jest.clearAllTimers();
    $(document.body).off();
    jest.clearAllTimers();
    const form = document.querySelector('form');
    form.id = 'order_review';
    form.querySelector('#mp-amount').dataset.mpFastPaymentsOrderPayAmount = '17.08';
    form.classList.remove('checkout');
    document.getElementById('billing_email').remove();
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { ...params, current_user_email: 'buyer@example.test' };
    delete window.mpSuperTokenTriggerHandler;
    await composeRuntime(window.wc_mercadopago_supertoken_bundle_params, { current: () => {} }, { sendMetric: jest.fn() });
    const orderPay = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    document.querySelector(SELECTORS.basicRadio).checked = true;
    orderPay.startDecision();
    await advance();
    expect(sdk.authenticator.mock.calls[0].slice(0, 2)).toEqual(['17.08', 'buyer@example.test']);
    await resolveMethods();
    expect(orderPay.hostBox()).not.toBeNull();
    orderPay.unhost();
  });

  test('Order Pay ignores the cart-update event also emitted by the shared radio change script', async () => {
    $(document.body).off();
    jest.clearAllTimers();
    const form = document.querySelector('form');
    form.id = 'order_review';
    form.classList.remove('checkout');
    document.getElementById('billing_email').remove();
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { ...params, current_user_email: 'buyer@example.test' };
    delete window.mpSuperTokenTriggerHandler;
    await composeRuntime(window.wc_mercadopago_supertoken_bundle_params, { current: () => {} }, { sendMetric: jest.fn() });
    const orderPay = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    document.querySelector(SELECTORS.basicRadio).checked = true;
    orderPay.init();
    $(document.body).trigger('update_checkout');
    await advance();
    expect(sdk.authenticator).toHaveBeenCalledTimes(1);
    await resolveMethods();
    expect(orderPay.hostBox()).not.toBeNull();
    orderPay.unhost();
  });

  test.each(['success', 'failure'])('late card cleanup on Order Pay waits for the actual shared SDK %s', async (result) => {
    let rejectMethods;
    if (result === 'failure') sdk.getAccountPaymentMethods.mockImplementation(() => new Promise((resolve, reject) => { rejectMethods = reject; }));
    $(document.body).off();
    jest.clearAllTimers();
    const form = document.querySelector('form');
    form.id = 'order_review';
    form.classList.remove('checkout');
    document.getElementById('billing_email').remove();
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { ...params, current_user_email: 'buyer@example.test' };
    delete window.mpSuperTokenTriggerHandler;
    await composeRuntime(window.wc_mercadopago_supertoken_bundle_params, { current: () => {} }, { sendMetric: jest.fn() });
    const orderPay = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    document.querySelector(SELECTORS.basicRadio).checked = true;
    orderPay.init();
    await advance();
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    card.setSuperTokenDependencies({
      triggerHandler: window.mpSuperTokenTriggerHandler,
      authenticator: window.mpSuperTokenAuthenticator,
      paymentMethods: window.mpSuperTokenPaymentMethods,
      metrics: window.mpSuperTokenMetrics,
      errorHandler: window.mpSuperTokenErrorHandler,
    });
    expect(card.getSuperTokenDeps().superTokenTriggerHandler).toBe(window.mpSuperTokenTriggerHandler);
    expect(window.mpSuperTokenTriggerHandler.isFetchingPaymentMethods).toBe(true);
    card.handlePaymentMethodSelected();
    expect(window.mpSuperTokenTriggerHandler.isFetchingPaymentMethods).toBe(false);
    await advance(7500);
    expect(document.querySelector(SELECTORS.basicBox).classList).toContain('mp-fp-cho-pro-loading');
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    if (result === 'success') {
      await resolveMethods();
      expect(orderPay.hostBox()).not.toBeNull();
    } else {
      rejectMethods(new Error('fixture SDK failure'));
      await advance();
      expect(orderPay.hostBox()).toBeNull();
      expect(document.querySelector(SELECTORS.basicBox).classList).not.toContain('mp-fp-cho-pro-loading');
    }
    expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    orderPay.unhost();
  });

  async function selectMoney() {
    selectBasic();
    await advance();
    await resolveMethods();
    const methods = window.mpSuperTokenPaymentMethods;
    const [money, savedCard] = methods.getStoredPaymentMethods();
    methods.getPaymentMethodElementFromDOM(money).click();
    await drain();
    expect(methods.getActivePaymentMethod().id).toBe(money.id);
    return { methods, money, savedCard };
  }

  test('real saved-method selection events keep the old attempt obsolete after A to B to A', async () => {
    const { methods, money, savedCard } = await selectMoney();
    const attempt = controller.beginAttempt();
    expect(controller.isCurrentAttempt(attempt)).toBe(true);
    methods.getPaymentMethodElementFromDOM(savedCard).click();
    await drain();
    methods.getPaymentMethodElementFromDOM(money).click();
    await drain();
    expect(controller.isCurrentAttempt(attempt)).toBe(false);
    expect(controller.isCurrentAttempt(controller.beginAttempt())).toBe(true);
  });

  test('a changed checkout type cannot complete a saved-method attempt', async () => {
    await selectMoney();
    const attempt = controller.beginAttempt();
    document.getElementById('mp_checkout_type').value = 'custom';
    expect(controller.isCurrentAttempt(attempt)).toBe(false);
    expect(controller.hasAttemptProof(attempt)).toBe(false);
  });

  test.each(['', '0', '-1', 'NaN', 'Infinity'])('invalid credit installments %p cannot satisfy the attempt proof', async (installments) => {
    const { money } = await selectMoney();
    document.getElementById('paymentTypeId').value = 'credit_card';
    document.getElementById('cardInstallments').value = installments;
    const attempt = controller.beginAttempt();
    document.getElementById('authorized_pseudotoken').value = money.token;
    expect(controller.hasAttemptProof(attempt)).toBe(false);
  });
});
