const fs = require('fs');
const path = require('path');
const { loadFile } = require('../../helpers/load-file');
const {
  loadJQuery, buildCheckout, createRuntime, installGlobals, removeGlobals, PARAMS, SELECTORS,
} = require('./checkout-pro-fast-payments-fixture');

/**
 * A click on the Mercado Pago radio that is already checked, handled by WooCommerce's real
 * checkout.js (10.3.5) with the real jQuery. WooCommerce slides the visible boxes up (the hosted list)
 * and the checked row's hidden box down (the Checkout Pro content), without announcing a method change.
 */
const $ = loadJQuery();
const PLACE_ORDER = 'checkout_place_order_woo-mercado-pago-basic';
const SELECT_MESSAGE = 'Select a payment method to complete your purchase.';
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
const advance = async (ms = 100) => {
  await drain();
  await jest.advanceTimersByTimeAsync(ms);
  await drain();
};

// jsdom has no layout, so jQuery's `:visible` (getClientRects) sees every box as hidden and the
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

describe.each(['js', 'min.js'])('Checkout Pro re-click on the selected row (%s)', (extension) => {
  let controller;
  let listeners;
  let runtime;

  beforeAll(() => new Promise((resolve) => $(resolve)));
  beforeEach(() => {
    jest.useFakeTimers();
    emulateLayout();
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
    Element.prototype.getClientRects = nativeGetClientRects;
    removeGlobals();
    delete window.wc_checkout_params;
    document.body.replaceChildren();
    document.body.className = '';
  });

  const el = (selector) => document.querySelector(selector);
  const metricCalls = (name) => window.sendMetric.mock.calls.filter(([metric]) => metric === name);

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

  /** The list is hosted in the Mercado Pago row, after WooCommerce initialized its payment methods. */
  async function startHosted({ orderPay = false } = {}) {
    const form = buildCheckout({ orderPay });
    if (orderPay) {
      document.body.classList.add('woocommerce-order-pay');
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
    }
    installGlobals({ $, runtime });
    // The runtime's error notice, in the hosted list it renders (SuperTokenPaymentMethods.showSuperTokenError).
    runtime.methods.showSuperTokenError = jest.fn();
    await installWooCommerce();
    start();
    await advance();
    expect(el(SELECTORS.host)?.closest('li')).toBe(el(SELECTORS.basicRow));
    expect(isListShown()).toBe(true);
    return form;
  }

  /** What the buyer sees: the hosted list on screen and the Checkout Pro content hidden. */
  function isListShown() {
    const customBox = el(SELECTORS.customBox);
    const basicBox = el(SELECTORS.basicBox);
    return customBox.getClientRects().length > 0 && basicBox.getClientRects().length === 0
      && !$(customBox).is(':animated') && !$(basicBox).is(':animated');
  }

  const clickTargets = {
    radio: () => el(SELECTORS.basicRadio),
    label: () => el(`label[for="${SELECTORS.basicRadio.slice(1)}"]`),
  };

  test.each(Object.keys(clickTargets))(
    'Given the hosted list, When the buyer clicks the %s of the selected Mercado Pago row, Then the list stays on screen and the selection is kept',
    async (target) => {
      await startHosted();

      clickTargets[target]().click();
      // The restoration runs before any timer: the slides of WooCommerce never reach the screen.
      await drain();
      expect(isListShown()).toBe(true);

      await advance(500);
      expect(isListShown()).toBe(true);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
      expect(controller.state.choice).toBeNull();
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toEqual([
        ['MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED', 'reselect', 'mp_checkout_pro_fast_payments', expect.objectContaining({ checkout_row: 'chopro' })],
      ]);
    },
  );

  test('Given the buyer clicked the selected row again without a choice, When placing the order, Then the selection message is shown in the visible list', async () => {
    const form = await startHosted();
    el(SELECTORS.basicRadio).click();
    await advance(500);

    let listShownWithMessage = null;
    runtime.methods.showSuperTokenError.mockImplementation(() => { listShownWithMessage = isListShown(); });
    expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);

    expect(runtime.methods.showSuperTokenError).toHaveBeenCalledWith(SELECT_MESSAGE);
    expect(listShownWithMessage).toBe(true);
    expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED').map(([, value]) => value)).toEqual(['selection']);
  });

  test('Given a saved card was chosen, When the buyer clicks the selected row again and places the order, Then the card is on screen when its payment starts', async () => {
    const form = await startHosted();
    el(SELECTORS.method).click();
    el(SELECTORS.basicRadio).click();
    await advance(500);

    let listShownAtPayment = null;
    runtime.custom.eventHandler.validateCheckoutThenContinue.mockImplementation(() => { listShownAtPayment = isListShown(); });
    expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);

    // Same path as the card row: the checkout validation, then the Super Token finalizer.
    expect(runtime.custom.eventHandler.validateCheckoutThenContinue).toHaveBeenCalledTimes(1);
    expect(listShownAtPayment).toBe(true);
    expect(el(SELECTORS.method).closest(SELECTORS.host)).not.toBeNull();
    expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED')).toHaveLength(0);
  });

  test('Given a browser without MutationObserver, When the buyer clicks the selected row again and places the order, Then the submit shows the list again with the selection message', async () => {
    const nativeObserver = window.MutationObserver;
    delete window.MutationObserver;
    try {
      const form = await startHosted();
      el(SELECTORS.basicRadio).click();
      await advance(500);
      // Without the observer, WooCommerce's slides stay: the list is hidden until the submit.
      expect(isListShown()).toBe(false);

      let listShownWithMessage = null;
      runtime.methods.showSuperTokenError.mockImplementation(() => { listShownWithMessage = isListShown(); });
      expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);

      expect(listShownWithMessage).toBe(true);
      expect(runtime.methods.showSuperTokenError).toHaveBeenCalledWith(SELECT_MESSAGE);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED').map(([, value]) => value)).toEqual(['submit']);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED').map(([, value]) => value)).toEqual(['selection']);
    } finally {
      window.MutationObserver = nativeObserver;
    }
  });

  test('Given the hosted list, When the buyer picks the card row, Then the list moves to the card row without any restoration', async () => {
    await startHosted();

    el(SELECTORS.customRadio).click();
    await advance(500);

    const customBox = el(SELECTORS.customBox);
    expect(customBox.closest('li')).toBe(el(SELECTORS.customRow));
    expect(customBox.classList).not.toContain('mp-fp-cho-pro-host');
    expect(customBox.getClientRects().length).toBeGreaterThan(0);
    expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toHaveLength(0);

    // Back on the card row, a click on its own radio leaves the Checkout Pro row alone.
    el(SELECTORS.customRadio).click();
    await advance(500);
    expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toHaveLength(0);
  });

  test('Given the hosted list on Order Pay, When the buyer clicks the selected Mercado Pago row again, Then the list stays on screen', async () => {
    await startHosted({ orderPay: true });

    el(SELECTORS.basicRadio).click();
    await drain();
    expect(isListShown()).toBe(true);
    await advance(500);
    expect(isListShown()).toBe(true);
    expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED').map(([, value]) => value)).toEqual(['reselect']);
  });
});
