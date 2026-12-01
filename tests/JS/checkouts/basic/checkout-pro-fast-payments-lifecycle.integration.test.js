const fs = require('fs');
const path = require('path');
const { loadFile } = require('../../helpers/load-file');
const {
  loadJQuery, buildCheckout, replacePaymentSection, createRuntime, createAbBundle,
  installGlobals, removeGlobals, PARAMS, SELECTORS,
} = require('./checkout-pro-fast-payments-fixture');

const $ = loadJQuery();
const PLACE_ORDER = 'checkout_place_order_woo-mercado-pago-basic';
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
const advance = async (ms = 100) => {
  await drain();
  await jest.advanceTimersByTimeAsync(ms);
  await drain();
};

describe.each(['js', 'min.js'])('Checkout Pro lifecycle (%s)', (extension) => {
  let controller;
  let listeners;
  let runtime;

  beforeAll(() => new Promise((resolve) => $(resolve)));
  beforeEach(() => {
    jest.useFakeTimers();
    listeners = jest.spyOn(document, 'addEventListener');
    runtime = createRuntime();
  });
  afterEach(() => {
    controller?.unhost();
    listeners.mock.calls.forEach(([name, fn, options]) => document.removeEventListener(name, fn, options));
    $('form').unblock?.();
    $(document).off();
    $(document.body).off();
    $(window).off('beforeunload');
    $.timers.splice(0);
    $.fx.stop();
    jest.clearAllTimers();
    jest.useRealTimers();
    jest.restoreAllMocks();
    removeGlobals();
    delete window.wc_checkout_params;
    document.body.replaceChildren();
    document.body.className = '';
  });

  function start() {
    const { MPCheckoutProFastPayments } = loadFile(
      path.join(__dirname, `../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments.${extension}`),
      'module.exports', { module: { exports: {} }, setTimeout, clearTimeout, Date },
    );
    controller = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    controller.init();
  }

  async function installWooCommerce() {
    window.wc_checkout_params = { is_checkout: '0', option_guest_checkout: 'no' };
    for (const name of ['blockui', 'checkout']) {
      window.eval(fs.readFileSync(path.join(__dirname, `fixtures/woocommerce-10.3.5-${name}.js`), 'utf8'));
    }
    $.blockUI.defaults.fadeIn = 0;
    $.blockUI.defaults.fadeOut = 0;
    await advance(20);
  }

  test('Order Pay releases the native WooCommerce block after refusing an unresolved submit', async () => {
    const form = buildCheckout({ orderPay: true });
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
    let active;
    installGlobals({ $, runtime, ab: { ...createAbBundle(), isActive: () => new Promise((resolve) => { active = resolve; }) } });
    await installWooCommerce(); // WooCommerce registers submitOrder before the plugin.
    start();
    await advance(20);

    const event = $.Event('submit');
    $(form).triggerHandler(event);
    expect(event.isDefaultPrevented()).toBe(true);
    active(false);
    await advance();
    expect($(form).data('blockUI.isBlocked')).toBe(0);
    expect(form.querySelector('.blockOverlay')).toBeNull();
    expect(controller.onPlaceOrderCheckoutPro()).toBe(true);
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
  });

  test('a refused second Order Pay submit preserves the block of its pending authorization', async () => {
    const form = buildCheckout({ orderPay: true });
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
    installGlobals({ $, runtime });
    await installWooCommerce();
    start();
    await advance();
    runtime.state.authorization = 'pending';
    document.querySelector(SELECTORS.method).click();
    $(form).triggerHandler('submit');
    await drain();
    $(form).triggerHandler('submit');
    await advance();
    expect($(form).data('blockUI.isBlocked')).toBe(1);
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    runtime.state.resolveAuthorization();
    await drain();
    expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).toHaveBeenCalledTimes(1);
  });

  test.each(['before', 'after'])('resumes the new decision when the cart finishes %s obsolete authorization', async (order) => {
    const form = buildCheckout();
    const posts = jest.fn((event) => event.preventDefault());
    $(form).on('submit', posts);
    installGlobals({ $, runtime });
    start();
    await advance();
    document.querySelector(SELECTORS.method).click();
    runtime.state.authorization = 'pending';
    expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    $(document.body).trigger('update_checkout');
    runtime.custom.cardForm.getAmount.mockReturnValue('90.00');

    const finishCart = async () => {
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await advance();
    };
    if (order === 'before') await finishCart();
    runtime.state.resolveAuthorization();
    await advance();
    if (order === 'after') await finishCart();

    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
    expect(document.querySelector(SELECTORS.basicBox).classList.contains('mp-fp-cho-pro-loading')).toBe(false);
    expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).not.toHaveBeenCalled();
    expect(document.querySelector('input[name="mercadopago_custom[fast_payments_origin]"]')).toBeNull();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    expect(posts).not.toHaveBeenCalled();
  });

  test('an earlier refused Order Pay submit cannot unblock a new authorization in the same turn', async () => {
    const form = buildCheckout({ orderPay: true });
    document.body.classList.add('woocommerce-order-pay');
    window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
    installGlobals({ $, runtime });
    await installWooCommerce();
    start();
    await advance();
    $(form).triggerHandler('submit'); // No selection: schedules overlay cleanup.
    document.querySelector(SELECTORS.method).click();
    runtime.state.authorization = 'pending';
    $(form).triggerHandler('submit'); // The new attempt owns the overlay before that cleanup runs.
    await drain();
    expect($(form).data('blockUI.isBlocked')).toBe(1);
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    runtime.state.resolveAuthorization();
    await drain();
  });

  test.each(['saved method', 'other consumer'])('expiry only releases the block owned by its obsolete authorization (%s)', async (owner) => {
    const form = buildCheckout();
    const placeOrder = document.createElement('button');
    placeOrder.type = 'submit';
    form.appendChild(placeOrder);

    const checkoutUrl = '/__woo/checkout';
    const ajax = jest.spyOn($, 'ajax').mockImplementation(() => ({ abort: jest.fn() }));
    const posts = () => ajax.mock.calls.map(([request]) => request).filter(({ url }) => url === checkoutUrl);
    const { eventHandler } = runtime.custom;
    delete eventHandler.showCheckoutClassicLoader;
    delete eventHandler.hideCheckoutClassicLoader;
    eventHandler.removePaymentLoaders.mockImplementation(() => eventHandler.hideCheckoutClassicLoader());

    installGlobals({ $, runtime });
    await installWooCommerce();
    Object.assign(window.wc_checkout_params, { checkout_url: checkoutUrl, wc_ajax_url: '/__woo/%%endpoint%%' });
    start();
    await advance();
    document.querySelector(SELECTORS.method).click();
    runtime.state.authorization = 'pending';
    placeOrder.click();
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    const authorizationOverlay = form.querySelector('.blockOverlay');
    expect(authorizationOverlay).not.toBeNull();
    expect(posts()).toHaveLength(0);

    $(document.body).trigger('update_checkout');
    runtime.custom.cardForm.getAmount.mockReturnValue('90.00');
    replacePaymentSection();
    $(document.body).trigger('updated_checkout');
    if (owner === 'other consumer') $(form).block({ message: null });
    const overlayBeforeExpiry = form.querySelector('.blockOverlay');
    expect(overlayBeforeExpiry).not.toBeNull();
    if (owner === 'other consumer') expect(overlayBeforeExpiry).not.toBe(authorizationOverlay);

    await advance(30100);
    if (owner === 'other consumer') {
      expect(form.querySelector('.blockOverlay')).toBe(overlayBeforeExpiry);
      $(form).unblock();
    }
    expect(form.querySelector('.blockOverlay')).toBeNull();
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(posts()).toHaveLength(0);

    placeOrder.click();
    expect(posts()).toHaveLength(1);
    expect(posts()[0]).toMatchObject({ type: 'POST' });
    const data = new URLSearchParams(posts()[0].data);
    expect(data.get('payment_method')).toBe('woo-mercado-pago-basic');
    expect(data.has('mercadopago_custom[fast_payments_origin]')).toBe(false);
    const conventionalOverlay = form.querySelector('.blockOverlay');
    expect(conventionalOverlay).not.toBeNull();
    expect(form.classList.contains('processing')).toBe(true);

    runtime.state.resolveAuthorization();
    await advance();
    expect(form.querySelector('.blockOverlay')).toBe(conventionalOverlay);
    expect(form.classList.contains('processing')).toBe(true);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
    expect(posts()).toHaveLength(1);
  });

  test('settling an authorization retired by checkout_error releases its leftover overlay', async () => {
    const form = buildCheckout();
    delete runtime.custom.eventHandler.showCheckoutClassicLoader;
    installGlobals({ $, runtime });
    await installWooCommerce();
    start();
    await advance();
    document.querySelector(SELECTORS.method).click();
    runtime.state.authorization = 'pending';
    expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);
    await drain();
    expect(form.querySelector('.blockOverlay')).not.toBeNull();

    $(document.body).trigger('checkout_error');
    runtime.state.resolveAuthorization();
    await advance();
    expect(form.querySelector('.blockOverlay')).toBeNull();
  });

  test('checkout_error cannot expose old methods before a requested cart refresh completes', async () => {
    buildCheckout();
    installGlobals({ $, runtime });
    start();
    await advance();
    const calls = runtime.trigger.loadSuperToken.mock.calls.length;
    // WooCommerce checkout.js: refresh=true emits update_checkout before checkout_error.
    $(document.body).trigger('update_checkout');
    $(document.body).trigger('checkout_error');
    await advance();
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(controller.submissionError()).toBe('loading');
    expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(calls);
    runtime.custom.cardForm.getAmount.mockReturnValue('90.00');
    replacePaymentSection();
    $(document.body).trigger('updated_checkout');
    await advance();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
    expect(runtime.trigger.loadSuperToken).toHaveBeenLastCalledWith('90.00');
  });

  test.each([29999, 30000, 31000])('runtime readiness at %i ms cannot renew the original deadline', async (readyAt) => {
    buildCheckout();
    installGlobals({ $, runtime: null });
    start();
    const began = Date.now();
    await advance(15100);
    expect(controller.state.decision).toBe('checkout_pro');
    await advance(readyAt - (Date.now() - began));
    installGlobals({ $, runtime });
    // Hold the actual boundary promise open so eligibility cannot finish before the deadline.
    runtime.state.renders = false;
    runtime.trigger.loadSuperToken.mockImplementation(() => new Promise(() => {}));
    document.dispatchEvent(new CustomEvent('mp_fast_payments_bridge_ready'));
    await advance(100);
    expect(document.querySelector(SELECTORS.host)).toBeNull();
    expect(controller.submissionError()).toBeNull();
    expect(controller.decisionExpired).toBe(true);
    expect(runtime.trigger.loadSuperToken.mock.calls.length).toBe(readyAt < 30000 ? 1 : 0);
  });

  test('runtime readiness before the deadline can show methods, and a later new total has a fresh decision', async () => {
    buildCheckout();
    installGlobals({ $, runtime: null });
    start();
    await advance(20000);
    installGlobals({ $, runtime });
    document.dispatchEvent(new CustomEvent('supertoken_loaded'));
    await advance();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
    await advance(15000);
    runtime.custom.cardForm.getAmount.mockReturnValue('90.00');
    $(document.body).trigger('update_checkout');
    replacePaymentSection();
    $(document.body).trigger('updated_checkout');
    await advance();
    expect(document.querySelector(SELECTORS.host)).not.toBeNull();
    expect(controller.decisionExpired).toBe(false);
  });
});
