const fs = require('fs');
const path = require('path');
const { loadFile } = require('../../helpers/load-file');
const { resolveAlias } = require('../../helpers/path-resolver');
const { composeRuntime } = require('@super-token/composition/runtimeComposition');
const { accountMoney, creditCard } = require('../super-token/core/fixtures');
const { MPCheckoutProFastPayments, MPCheckoutProFastPaymentsAb } = require('../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');
const {
  loadJQuery, buildCheckout, replacePaymentSection, createRuntime, createAbBundle, installGlobals, removeGlobals,
  installValidation, PARAMS, SELECTORS, PROOF_SELECTOR,
} = require('./checkout-pro-fast-payments-fixture');

/**
 * A store with Checkout Pro on and the card gateway off: the card row is not on the page,
 * so the saved methods render in the Mercado Pago row's own list. The Super Token runtime, jQuery and
 * WooCommerce's checkout.js are the real ones; only the SDK answers are synthetic.
 */
const $ = loadJQuery();
const PLACE_ORDER = 'checkout_place_order_woo-mercado-pago-basic';
const ORIGIN_SELECTOR = 'input[name="mercadopago_custom[fast_payments_origin]"]';
const NO_CARD = { cardRow: false };
const bundleParams = {
  site_id: 'MLB', intl: 'pt-BR', currency: 'BRL', platform_id: 'fixture', store_language_copy: true,
  current_user_email: '', payment_methods_thumbnails: {},
  input_helper_message: { installments: {}, securityCode: {} },
  input_title: {}, placeholders: {},
  saved_cards_title: 'Saved cards', saved_card_title: 'Saved card', mp_methods_title: 'Other methods',
  payment_methods_list_text: 'Saved methods', account_money_text: 'Account money',
};

const el = (selector) => document.querySelector(selector);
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

// jsdom has no layout: an element is on screen unless it or an ancestor computes to `display: none`.
const isOnScreen = (node) => {
  if (!node?.isConnected) return false;
  for (let current = node; current; current = current.parentElement) {
    if (window.getComputedStyle(current).display === 'none') return false;
  }
  return true;
};
const nativeGetClientRects = Element.prototype.getClientRects;

/**
 * The card form of the SDK (https://sdk.mercadopago.com/js/v2): a missing field fails the mount, which
 * is still reported through onFormMounted, and leaves an instance that throws when it is unmounted.
 */
function createSdkCardForm() {
  return jest.fn(({ form, callbacks }) => {
    const missing = Object.values(form).find((field) => field?.id && !document.getElementById(field.id));
    callbacks.onFormMounted(missing ? new Error(`Could not find HTML element for provided id: ${missing.id}`) : undefined);
    return {
      unmount: () => {
        if (missing) throw new Error('MercadoPago.js - CardForm is not mounted');
        callbacks.onFormUnmounted();
      },
    };
  });
}

/** The real card form entity of the card row, which the Super Token reset mounts again. */
function createCardForm() {
  const MPCardForm = loadFile(resolveAlias('assets/js/checkouts/custom/entities/card-form.js'), 'MPCardForm', {
    setTimeout, clearTimeout, setInterval, clearInterval,
    wc_mercadopago_custom_checkout_params: { placeholders: {} },
    wc_mercadopago_custom_card_form_params: {},
    MPCardFormErrorCodes: {},
    CheckoutPage: new Proxy({}, { get: () => () => {} }),
  });
  return Object.assign(new MPCardForm(), {
    getAmount: () => '150.00', createLoadSpinner: jest.fn(), removeLoadSpinner: jest.fn(), sendMetric: jest.fn(),
  });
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

describe('Checkout Pro Fast Payments without the card row', () => {
  let controller;
  let listeners;

  beforeAll(() => new Promise((resolve) => $(resolve)));

  beforeEach(() => {
    jest.useFakeTimers();
    MPCheckoutProFastPaymentsAb.activeRequest = null;
    listeners = jest.spyOn(document, 'addEventListener');
    Element.prototype.getClientRects = function getClientRects() {
      return isOnScreen(this) ? [{ width: 1, height: 1 }] : [];
    };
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

  function startController() {
    controller = new MPCheckoutProFastPayments({ $, win: window, doc: document, params: PARAMS });
    controller.init();
  }

  const isListShown = () => isOnScreen(el(SELECTORS.method)) && !isOnScreen(el(SELECTORS.basicBox));
  const isCheckoutProShown = () => isOnScreen(el('.mp-checkout-container')) && !isOnScreen(el(SELECTORS.ownList));

  describe('with the real Super Token runtime', () => {
    let priorGlobals;
    let sdk;
    let complete;
    let amount;
    let events;
    let expiredSessions;

    beforeEach(() => { priorGlobals = new Set(Object.keys(window)); });
    afterEach(() => {
      Object.keys(window).filter((key) => !priorGlobals.has(key) && key.startsWith('mp')).forEach((key) => { delete window[key]; });
    });

    async function start({ orderPay = false, variant = 'cho_pro_B', cardForm: ownCardForm = null, ...checkout } = {}) {
      buildCheckout({ ...NO_CARD, orderPay, ...checkout });
      if (orderPay) document.body.classList.add('woocommerce-order-pay');
      const shell = createRuntime();
      installGlobals({ $, runtime: shell, ab: createAbBundle({ variant }) });
      amount = '150.00';
      expiredSessions = 0;
      const cardForm = ownCardForm ?? Object.assign(shell.custom.cardForm, shell.custom.eventHandler.cardForm, {
        getAmount: () => amount, initCardForm: jest.fn().mockResolvedValue(), formMounted: false, removeBlockOverlay: jest.fn(),
      });
      events = shell.custom.eventHandler;
      events.cardForm = cardForm;
      shell.custom.cardForm = cardForm;
      ['mpSuperTokenTriggerHandler', 'mpSuperTokenPaymentMethods', 'mpSuperTokenAuthenticator'].forEach((name) => { delete window[name]; });
      sdk = {
        authenticator: jest.fn(() => {
          const session = sdk.authenticator.mock.calls.length;
          return Promise.resolve({
            getSimplifiedAuth: () => Promise.resolve(session > expiredSessions),
            getFastPaymentToken: () => Promise.resolve('fixture-fast-payment'),
            authorizePayment: () => Promise.resolve(),
          });
        }),
        cardForm: createSdkCardForm(),
        getAccountPaymentMethods: jest.fn(() => new Promise((resolve) => { complete = resolve; })),
        getSDKInstanceId: () => 'fixture-sdk',
      };
      window.mpSdkInstance = sdk;
      const params = { ...bundleParams, current_user_email: orderPay ? 'buyer@example.test' : '' };
      window.wc_mercadopago_supertoken_bundle_params = params;
      await composeRuntime(params, { current: () => {} }, { sendMetric: jest.fn() });
      $(document.body).on('payment_method_selected', () => shell.custom.eventHandler.handlePaymentMethodSelected());
      await installWooCommerce();
      startController();
      await advance();
    }

    async function answer(data = [accountMoney(), creditCard()]) {
      complete({ data });
      await advance();
    }

    test.each([
      ['Classic', {}], ['Classic with another gateway', { otherGateway: true }],
      ['Order Pay', { orderPay: true }], ['Order Pay with another gateway', { orderPay: true, otherGateway: true }],
    ])('%s: an eligible buyer gets the saved methods in the Mercado Pago row', async (_name, options) => {
      await start(options);
      expect(isOnScreen(el(SELECTORS.ownList))).toBe(false);

      await answer();

      expect(el(SELECTORS.customRow)).toBeNull();
      expect(isListShown()).toBe(true);
      expect(el(SELECTORS.host).closest('li')).toBe(el(SELECTORS.basicRow));
      expect(document.querySelectorAll(SELECTORS.method)).toHaveLength(2);
      expect(isOnScreen(el(SELECTORS.other))).toBe(true);
      expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    });

    test.each([
      ['a buyer without saved methods', {}, []],
      ['the control arm', { variant: 'cho_pro_A' }, undefined],
      ['no arm', { variant: null }, undefined],
    ])('keeps the regular Checkout Pro content, with the own list hidden, for %s', async (_name, options, data) => {
      // A single payment method: WooCommerce shows every `div.payment_box` of the page.
      await start(options);
      await answer(data);

      expect(isCheckoutProShown()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
    });

    test('a click on the selected row keeps the list on screen', async () => {
      await start({ otherGateway: true });
      await answer();

      el(SELECTORS.basicRadio).click();
      await drain();
      expect(isListShown()).toBe(true);
      await advance(500);
      expect(isListShown()).toBe(true);
    });

    test('hides the list for another gateway and shows it again without a new request', async () => {
      await start({ otherGateway: true });
      await answer();

      el('#payment_method_bacs').click();
      await advance(500);
      expect(isOnScreen(el(SELECTORS.ownList))).toBe(false);
      expect(isOnScreen(el('div.payment_box.payment_method_bacs'))).toBe(true);
      expect(el(SELECTORS.ownHost).closest(SELECTORS.basicBox)).not.toBeNull();

      el(SELECTORS.basicRadio).click();
      await advance(500);
      expect(isListShown()).toBe(true);
      expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    });

    test.each([['the same total', '150.00', 1], ['a new total', '300.00', 2]])(
      'shows one list again after WooCommerce replaces the payment section with %s',
      async (_name, newAmount, requests) => {
        await start();
        await answer();

        amount = newAmount;
        replacePaymentSection(NO_CARD);
        $(document.body).trigger('updated_checkout');
        await advance();
        if (requests > 1) await answer();

        expect(isListShown()).toBe(true);
        expect(document.querySelectorAll(SELECTORS.ownHost)).toHaveLength(1);
        expect(document.querySelectorAll(SELECTORS.method)).toHaveLength(2);
        expect(sdk.getAccountPaymentMethods).toHaveBeenCalledTimes(requests);
      },
    );

    test('renders the list again in the same element after an error reset', async () => {
      await start();
      await answer();

      // The reset renames the id of the list, so it is found through its host.
      window.mpSuperTokenPaymentMethods.reset();
      expect(el('#mp-checkout-super-token-root')).toBeNull();
      controller.startDecision();
      await advance();
      await answer();

      expect(isListShown()).toBe(true);
      expect(document.querySelectorAll(SELECTORS.method)).toHaveLength(2);
    });

    // The expired authentication resets the Super Token, which mounts the card form again: here there
    // are no card fields, and the next submit runs the card row's handler of #order_review.
    test.each([
      ['the account money', SELECTORS.method, ['ajax']],
      ['"Other payment methods"', `${SELECTORS.other} button`, ['native']],
    ])('Order Pay: after the authentication expired, %s is sent once', async (_name, choice, expected) => {
      await start({ orderPay: true, cardForm: createCardForm() });
      await answer([accountMoney()]);
      const form = el('#order_review');
      const sent = [];
      events.handle3dsPayOrderFormSubmission.mockImplementation(() => sent.push('ajax'));
      $(form).on('submit', (event) => events.handleOrderReviewSubmit(event));
      $(form).on('submit', (event) => {
        if (!event.isDefaultPrevented()) sent.push('native');
        return false;
      });

      expiredSessions = sdk.authenticator.mock.calls.length;
      el(SELECTORS.method).click();
      $(form).trigger('submit');
      await advance();
      expect(events.handleIncompletePayment).toHaveBeenCalledTimes(1);
      expect(sent).toEqual([]);
      await answer([accountMoney()]);
      await advance(1500);

      el(choice).click();
      $(form).trigger('submit');
      await advance();

      expect(sent).toEqual(expected);
      expect(sdk.cardForm).not.toHaveBeenCalled();
    });
  });

  describe('paying', () => {
    async function start({ orderPay = false } = {}) {
      const form = buildCheckout({ ...NO_CARD, orderPay, otherGateway: true });
      if (orderPay) document.body.classList.add('woocommerce-order-pay');
      const runtime = createRuntime({ target: '#mp-checkout-super-token-root' });
      installGlobals({ $, runtime });
      installValidation();
      if (orderPay) window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
      startController();
      await advance();
      expect(isListShown()).toBe(true);
      return { form, runtime };
    }

    const posted = (form) => Object.fromEntries(new FormData(form));

    test('Classic posts the saved method once, with the fields the server delegates on', async () => {
      const { form, runtime } = await start();
      const submits = [];
      $(form).on('submit', () => {
        if ($(form).triggerHandler(PLACE_ORDER) !== false) submits.push(posted(form));
        return false;
      });
      el(SELECTORS.method).click();

      $(form).trigger('submit');
      await advance();

      expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
      expect(submits).toEqual([expect.objectContaining({
        payment_method: 'woo-mercado-pago-basic',
        'mercadopago_custom[checkout_type]': 'super_token',
        'mercadopago_custom[fast_payments_origin]': 'cho_pro',
        'mercadopago_custom[amount]': '150.00',
        'mercadopago_custom[payment_method_id]': 'synthetic-card-1',
        'mercadopago_custom[authorized_pseudotoken]': 'synthetic-pseudotoken-card-1',
      })]);
    });

    test('Order Pay hands the saved method to the existing AJAX payment once', async () => {
      const { form, runtime } = await start({ orderPay: true });
      el(SELECTORS.method).click();

      $(form).triggerHandler('submit');
      await advance();

      expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).toHaveBeenCalledTimes(1);
      expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-1');
      expect(form.contains(el(ORIGIN_SELECTOR))).toBe(true);
    });

    test('"Other payment methods" keeps the Checkout Pro redirect', async () => {
      const { form, runtime } = await start();
      el(`${SELECTORS.other} button`).click();

      expect($(form).triggerHandler(PLACE_ORDER)).toBe(true);
      expect(el(ORIGIN_SELECTOR)).toBeNull();
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
    });

    test('another gateway leaves no Fast Payments marker in the post', async () => {
      const { form } = await start();
      el(SELECTORS.method).click();
      el('#payment_method_bacs').checked = true;
      $(document.body).trigger('payment_method_selected');

      expect(posted(form)).not.toHaveProperty('mercadopago_custom[fast_payments_origin]');
      expect(isOnScreen(el(SELECTORS.ownList))).toBe(false);
    });
  });
});
