const fs = require('fs');
const path = require('path');
const { loadFile } = require('../../../../helpers/load-file');
const {
  loadJQuery, buildCheckout, createRuntime, installGlobals, removeGlobals, PARAMS, SELECTORS,
} = require('../../../basic/checkout-pro-fast-payments-fixture');
const { ChoProHostGuard } = require('@super-token/adapters/checkout/ChoProHostGuard');

/**
 * CDN mitigation. The Checkout Pro row controller is pinned to the copy plugins 8.11.0
 * and 8.11.1 ship (fixtures/mp-checkout-pro-fast-payments-8.11.1.js, no own restoration): the
 * current controller restores the list by itself and would hide a broken guard. WooCommerce
 * 10.3.5 checkout.js and jQuery 3.7.1 are the real ones. A click on the selected Mercado Pago radio makes WooCommerce slide the hosted list
 * up and the Checkout Pro box down; the guard must show the list again unless the plugin guards it.
 */
const $ = loadJQuery();
const PLACE_ORDER = 'checkout_place_order_woo-mercado-pago-basic';
const CONTROLLER = path.resolve(__dirname, '../../../basic/fixtures/mp-checkout-pro-fast-payments-8.11.1.js');
const WOOCOMMERCE_FIXTURES = path.resolve(__dirname, '../../../basic/fixtures');
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
const advance = async (ms = 100) => {
  await drain();
  await jest.advanceTimersByTimeAsync(ms);
  await drain();
};

// jsdom has no layout: jQuery's `:visible` (getClientRects) would see every box as hidden and the
// WooCommerce handler would never slide the visible list up. Give connected elements a box unless
// they or an ancestor compute to `display: none`, as a browser does.
const nativeGetClientRects = Element.prototype.getClientRects;
function emulateLayout() {
  Element.prototype.getClientRects = function getClientRects() {
    for (let node = this; node; node = node.parentElement) {
      if (!node.isConnected || window.getComputedStyle(node).display === 'none') return [];
    }
    return [{ width: 1, height: 1 }];
  };
}

describe('ChoProHostGuard with the 8.11 Checkout Pro row and WooCommerce checkout.js', () => {
  let controller;
  let guard;
  let listeners;
  let runtime;
  let reportRestored;
  let pluginSignal;

  beforeAll(() => new Promise((resolve) => $(resolve)));
  beforeEach(() => {
    jest.useFakeTimers();
    emulateLayout();
    listeners = jest.spyOn(document, 'addEventListener');
    runtime = createRuntime();
    reportRestored = jest.fn();
    pluginSignal = () => !!window.wc_mercadopago_checkout_pro_fast_payments_params?.host_guard;
  });
  afterEach(() => {
    guard?.stop();
    guard = null;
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
    Element.prototype.getClientRects = nativeGetClientRects;
    removeGlobals();
    delete window.wc_checkout_params;
    document.body.replaceChildren();
    document.body.className = '';
  });

  const el = (selector) => document.querySelector(selector);

  function startGuard() {
    guard = new ChoProHostGuard({
      document,
      MutationObserver: window.MutationObserver,
      jQuery: () => window.jQuery,
      pluginGuardsHost: () => pluginSignal(),
      reportRestored,
    });
    return guard.start();
  }

  /** The list hosted in the Mercado Pago row, the runtime's guard started before the row decided. */
  async function startHosted({ orderPay = false, params = PARAMS } = {}) {
    const form = buildCheckout({ orderPay });
    if (orderPay) {
      document.body.classList.add('woocommerce-order-pay');
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
    }
    installGlobals({ $, runtime, params });
    runtime.methods.showSuperTokenError = jest.fn();
    window.wc_checkout_params = { is_checkout: '0', option_guest_checkout: 'no' };
    for (const name of ['blockui', 'checkout']) {
      window.eval(fs.readFileSync(path.join(WOOCOMMERCE_FIXTURES, `woocommerce-10.3.5-${name}.js`), 'utf8'));
    }
    $.blockUI.defaults.fadeIn = 0;
    $.blockUI.defaults.fadeOut = 0;
    await advance(20);

    const started = startGuard();
    const { MPCheckoutProFastPayments } = loadFile(CONTROLLER, 'module.exports', {
      module: { exports: {} }, setTimeout, clearTimeout, Date,
    });
    controller = new MPCheckoutProFastPayments({ $, win: window, doc: document, params });
    controller.init();
    await advance();
    expect(el(SELECTORS.host)?.closest('li')).toBe(el(SELECTORS.basicRow));
    expect(isListShown()).toBe(true);
    return { form, started };
  }

  function isListShown() {
    const customBox = el(SELECTORS.customBox);
    const basicBox = el(SELECTORS.basicBox);
    return customBox.getClientRects().length > 0 && basicBox.getClientRects().length === 0
      && !$(customBox).is(':animated') && !$(basicBox).is(':animated');
  }

  test.each(['radio', 'label'])(
    'Given an 8.11 plugin hosting the list, When the buyer clicks the %s of the selected Mercado Pago row, Then the list stays on screen',
    async (target) => {
      const { started } = await startHosted();
      expect(started).toBe(true);

      (target === 'radio' ? el(SELECTORS.basicRadio) : el(`label[for="${SELECTORS.basicRadio.slice(1)}"]`)).click();
      await drain();
      expect(isListShown()).toBe(true);
      await advance(500);
      expect(isListShown()).toBe(true);
      expect(reportRestored).toHaveBeenCalledTimes(1);
    },
  );

  test('Given the list was shown again, When the buyer places the order without a choice, Then the 8.11 message reaches the visible list', async () => {
    const { form } = await startHosted();
    el(SELECTORS.basicRadio).click();
    await advance(500);

    let shownWithMessage = null;
    runtime.methods.showSuperTokenError.mockImplementation(() => { shownWithMessage = isListShown(); });
    expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);

    expect(runtime.methods.showSuperTokenError).toHaveBeenCalledWith('Select a payment method to complete your purchase.');
    expect(shownWithMessage).toBe(true);
  });

  test('Given a plugin that publishes host_guard, When the guard starts, Then it does not watch the page', async () => {
    window.wc_mercadopago_checkout_pro_fast_payments_params = { ...PARAMS, host_guard: '1' };
    expect(startGuard()).toBe(false);
  });

  test('Given the plugin publishes host_guard after the guard started, When the boxes are swapped, Then the guard stops without restoring', async () => {
    await startHosted();
    window.wc_mercadopago_checkout_pro_fast_payments_params = { ...PARAMS, host_guard: '1' };

    el(SELECTORS.basicRadio).click();
    await advance(500);

    expect(isListShown()).toBe(false);
    expect(reportRestored).not.toHaveBeenCalled();
  });

  test('Given an 8.11 plugin hosting the list, When the buyer picks the card row and clicks it again, Then the guard leaves both rows alone', async () => {
    await startHosted();

    el(SELECTORS.customRadio).click();
    await advance(500);
    el(SELECTORS.customRadio).click();
    await advance(500);

    expect(el(SELECTORS.customBox).closest('li')).toBe(el(SELECTORS.customRow));
    expect(el(SELECTORS.customBox).getClientRects().length).toBeGreaterThan(0);
    expect(reportRestored).not.toHaveBeenCalled();
  });

  test('Given the Checkout Pro row decided for its regular content, When the buyer clicks the selected row again, Then nothing is restored', async () => {
    await startHosted();
    // A new buyer identity: the 8.11 row unhosts the list before showing its Checkout Pro content.
    runtime.state.stored = false;
    runtime.state.renders = false;
    el('#billing_email').value = 'other@example.test';
    el('#billing_email').dispatchEvent(new Event('input', { bubbles: true }));
    await advance(3500);
    expect(el(SELECTORS.host)).toBeNull();

    el(SELECTORS.basicRadio).click();
    await advance(500);

    expect(el(SELECTORS.basicBox).getClientRects().length).toBeGreaterThan(0);
    expect(reportRestored).not.toHaveBeenCalled();
  });

  test('Given an 8.11 plugin hosting the list on Order Pay, When the buyer clicks the selected Mercado Pago row again, Then the list stays on screen', async () => {
    await startHosted({ orderPay: true });

    el(SELECTORS.basicRadio).click();
    await drain();
    expect(isListShown()).toBe(true);
    await advance(500);
    expect(isListShown()).toBe(true);
    expect(reportRestored).toHaveBeenCalledTimes(1);
  });

  test('Given a page without MutationObserver, When the guard starts, Then it stays inert', () => {
    guard = new ChoProHostGuard({
      document, MutationObserver: undefined, jQuery: () => undefined, pluginGuardsHost: () => false, reportRestored,
    });
    expect(guard.start()).toBe(false);
  });

  test('Given a failing plugin signal, When the boxes change, Then the checkout is not broken', async () => {
    await startHosted();
    pluginSignal = () => { throw new Error('synthetic signal failure'); };

    el(SELECTORS.basicRadio).click();
    await expect(advance(500)).resolves.toBeUndefined();
    expect(reportRestored).not.toHaveBeenCalled();
  });
});
