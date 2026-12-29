const { resolveAlias } = require('../../../helpers/path-resolver');
const { loadFile } = require('../../../helpers/load-file');
// Static require so Jest's module graph links this suite to the source file.
// The class is not exported (it is executed via loadFile below), but this edge
// is what lets `jest --findRelatedTests` / diff-coverage attribute coverage here.
require('assets/js/checkouts/custom/entities/event-handler.js');
const eventHandlerPath = resolveAlias('assets/js/checkouts/custom/entities/event-handler.js');
require('assets/js/checkouts/custom/entities/mobile-checkout-classic-observer.js');
const observerPath = resolveAlias('assets/js/checkouts/custom/entities/mobile-checkout-classic-observer.js');

// No-op stub: MPEventHandler constructor uses MobileCheckoutClassicObserver as a default
// parameter. Tests instantiate the handler directly without going through bindEvents,
// so the observer never runs — a no-op class is sufficient to satisfy the reference.
class MobileCheckoutClassicObserverStub { constructor() {} }

function mountPaymentForm(checkoutType = 'custom', orderPay = false) {
  document.body.replaceChildren();
  document.body.className = '';
  const form = document.createElement('form');
  form.id = orderPay ? 'order_review' : 'checkout';
  form.className = orderPay ? '' : 'checkout';
  const values = {
    checkout_type: checkoutType,
    token: '',
    amount: '10.00',
    payment_method_id: 'visa',
    installments: '1',
    ...(checkoutType === 'super_token'
      ? { authorized_pseudotoken: 'fixture-authorized-proof', payment_type_id: 'credit_card' } : {}),
  };
  const ids = {
    checkout_type: 'mp_checkout_type', token: 'cardTokenId', amount: 'mp-amount',
    payment_method_id: 'paymentMethodId', installments: 'cardInstallments',
  };
  Object.entries(values).forEach(([field, value]) => {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = `mercadopago_custom[${field}]`;
    input.id = ids[field];
    input.value = value;
    form.append(input);
  });
  const radio = document.createElement('input');
  radio.type = 'radio';
  radio.name = 'payment_method';
  radio.id = 'payment_method_woo-mercado-pago-custom';
  radio.value = 'woo-mercado-pago-custom';
  radio.checked = true;
  form.append(radio);
  document.body.append(form);
  return form;
}

// jQuery is an external DOM/transport boundary. Read actual successful controls;
// payment readiness, gates and callbacks remain real production methods.
function checkoutJQuery(selector) {
  const elements = typeof selector === 'string'
    ? Array.from(document.querySelectorAll(selector)) : (selector ? [selector] : []);
  return Object.assign(elements, {
    val: (value) => {
      if (value !== undefined) elements.forEach((element) => { element.value = value; });
      return elements[0]?.value;
    },
    find: (query) => checkoutJQuery(elements[0]?.querySelector(query)),
    serializeArray: () => elements.flatMap((element) => element?.tagName === 'FORM'
      ? Array.from(new window.FormData(element), ([name, value]) => ({ name, value })) : []),
    serialize: () => elements[0]?.tagName === 'FORM'
      ? new URLSearchParams(new window.FormData(elements[0])).toString() : '',
    on: jest.fn(), ready: jest.fn(), submit: jest.fn(), block: jest.fn(), unblock: jest.fn(),
    prepend: (node) => elements[0]?.prepend(node),
    remove: () => {
      elements.forEach((element) => element?.remove());
      return elements;
    },
    trigger: (eventName) => {
      elements.forEach((element) => element.dispatchEvent(new window.Event(eventName, { bubbles: true, cancelable: true })));
      return elements;
    },
  });
}

describe('MPEventHandler - mobile recovery with Fast Payments', () => {
  let handler;
  let metrics;
  let listeners;
  let triggerHandler;
  let documentListeners;
  let addEventListenerSpy;

  beforeEach(() => {
    jest.useFakeTimers();
    mountPaymentForm('super_token');
    const cvv = document.createElement('iframe');
    cvv.id = 'saved-card-cvv';
    document.getElementById('checkout').append(cvv);
    metrics = jest.fn();
    listeners = new Map();
    documentListeners = [];
    const addEventListener = document.addEventListener.bind(document);
    addEventListenerSpy = jest.spyOn(document, 'addEventListener').mockImplementation((event, callback, options) => {
      documentListeners.push([event, callback, options]);
      addEventListener(event, callback, options);
    });
    const jquery = (selector) => {
      const boundary = checkoutJQuery(selector);
      boundary.ready = (callback) => callback();
      boundary.on = (event, callback) => {
        const target = boundary[0];
        if (!listeners.has(target)) listeners.set(target, new Map());
        const events = listeners.get(target);
        if (!events.has(event)) events.set(event, new Set());
        events.get(event).add(callback);
      };
      boundary.off = (event, callback) => listeners.get(boundary[0])?.get(event)?.delete(callback);
      return boundary;
    };
    const context = {
      jQuery: jquery, sendMetric: metrics,
      setTimeout: global.setTimeout, clearTimeout: global.clearTimeout,
      navigator: { userAgent: 'Chrome Android 14' },
      wc_mercadopago_custom_event_handler_params: { is_mobile: true },
    };
    const Observer = loadFile(observerPath, 'MobileCheckoutClassicObserver', context);
    const Handler = loadFile(eventHandlerPath, 'MPEventHandler', {
      ...context, MobileCheckoutClassicObserver: Observer,
    });
    const cardForm = {
      formMounted: false, amount: '10.00',
      getAmount: () => document.getElementById('mp-amount').value,
      initCardForm: jest.fn().mockImplementation(() => {
        cardForm.formMounted = true;
        return Promise.resolve();
      }),
      form: { unmount: jest.fn(() => { cardForm.formMounted = false; }) },
      createLoadSpinner: jest.fn(), removeLoadSpinner: jest.fn(),
    };
    handler = new Handler(cardForm, { set3dsStatusValidationListener: jest.fn() });
    triggerHandler = { loadSuperToken: jest.fn().mockResolvedValue() };
    handler.mpSuperTokenTriggerHandler = triggerHandler;
    handler.mpSuperTokenAuthenticator = {};
    jest.spyOn(handler, 'createToken');
    jest.spyOn(handler, 'handleWithSuperTokenSubmit');
    handler.bindEvents();
  });

  afterEach(() => {
    expect(handler.createToken).not.toHaveBeenCalled();
    expect(handler.handleWithSuperTokenSubmit).not.toHaveBeenCalled();
    handler._mobileObserver.destroy();
    documentListeners.forEach(([event, callback, options]) => document.removeEventListener(event, callback, options));
    addEventListenerSpy.mockRestore();
    jest.clearAllTimers();
    jest.useRealTimers();
    document.body.replaceChildren();
  });

  it('reports skipped recovery once without changing Fast Payments fields at the deadline', async () => {
    await jest.advanceTimersByTimeAsync(20000);

    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
    expect(triggerHandler.loadSuperToken).not.toHaveBeenCalled();
    expect(document.getElementById('mp_checkout_type').value).toBe('super_token');
    expect(document.getElementById('cardInstallments').value).toBe('1');
    expect(metrics).toHaveBeenCalledWith(
      '1', 'no-wc-form/mode:super_token', 'mp_custom_checkout_mobile_recovery_skipped'
    );
    expect(metrics.mock.calls.map((call) => call[2])).toEqual([
      'mp_custom_checkout_mobile_started', 'mp_custom_checkout_mobile_recovery_skipped',
    ]);
  });

  it('sends the guard count through the real emitter with store URI and URL', async () => {
    const beacon = jest.fn().mockReturnValue(true);
    const sendMetric = loadFile(resolveAlias('assets/js/checkouts/mp-checkout-metrics.js'), 'sendMetric', {
      navigator: { sendBeacon: beacon },
      wc_mercadopago_checkout_metrics_params: {
        plugin_version: '8.10.0', platform_version: '10.0.0',
        location: '/checkout', theme: 'storefront', site_id: 'MLB', currency: 'BRL', cust_id: 'fixture-customer',
      },
      window: {
        location: { origin: 'https://shop.example.test', pathname: '/checkout-blocks/' },
        sessionStorage: { getItem: () => null },
      },
    });
    metrics.mockImplementation(sendMetric);

    await jest.advanceTimersByTimeAsync(20000);

    expect(beacon).toHaveBeenCalledTimes(1);
    const [url, body] = beacon.mock.calls[0];
    expect(url).toBe('https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/big/mp_custom_checkout_mobile_recovery_skipped');
    const payload = JSON.parse(body);
    expect(payload.value).toBe('1');
    expect(payload.message).toBe('no-wc-form/mode:super_token');
    expect(payload.platform.uri).toBe('https://shop.example.test/checkout_storefront_MLB_BRL');
    expect(payload.platform.url).toBe('https://shop.example.test/checkout-blocks/');
    expect(payload.details.environment).toBe('prod');
    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
  });

  it('recovers the conventional form when Custom is active at the deadline', async () => {
    document.getElementById('mp_checkout_type').value = 'custom';

    await jest.advanceTimersByTimeAsync(10000);

    expect(handler.cardForm.initCardForm).toHaveBeenCalledTimes(1);
    expect(metrics).toHaveBeenCalledWith('android_14', 'no-wc-form/mounted:yes', 'mp_custom_checkout_mobile_recovered');
  });

  it('does not recover while Fast Payments is preparing its CVV', async () => {
    document.getElementById('saved-card-cvv').remove();

    await jest.advanceTimersByTimeAsync(10000);

    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(metrics.mock.calls.map((call) => call[2])).toEqual([
      'mp_custom_checkout_mobile_started', 'mp_custom_checkout_mobile_recovery_skipped',
    ]);
  });

  it.each(['updated_checkout', 'cfw_pre_updated_checkout', 'payment_method_selected'])(
    'does not report skipped recovery when %s cancels the timer', async (event) => {
      const target = event === 'updated_checkout' ? document : document.body;
      listeners.get(target).get(event).forEach((callback) => callback());

      await jest.advanceTimersByTimeAsync(20000);

      expect(metrics.mock.calls.map((call) => call[2])).toEqual(['mp_custom_checkout_mobile_started']);
      expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
      expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
    }
  );

  it('does not report skipped recovery for a mounted form or after destroy', async () => {
    handler.cardForm.formMounted = true;
    await jest.advanceTimersByTimeAsync(10000);
    expect(metrics.mock.calls.map((call) => call[2])).toEqual(['mp_custom_checkout_mobile_started']);

    handler.cardForm.formMounted = false;
    handler._mobileObserver._scheduleInitFailureDetector();
    handler._mobileObserver.destroy();
    await jest.advanceTimersByTimeAsync(10000);
    expect(metrics.mock.calls.map((call) => call[2])).toEqual(['mp_custom_checkout_mobile_started']);
  });

  it('refreshes the Fast Payments amount without mounting or unmounting Custom fields', async () => {
    document.getElementById('mp-amount').value = '20.00';

    listeners.get(document).get('updated_checkout').forEach((callback) => callback());
    await jest.advanceTimersByTimeAsync(500);

    expect(triggerHandler.loadSuperToken).toHaveBeenCalledWith('20.00');
    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
    expect(handler.cardForm.removeLoadSpinner).toHaveBeenCalledTimes(1);
  });

  it('does not unmount or remount conventional fields for Fast Payments even with a stale mounted flag', async () => {
    handler.cardForm.formMounted = true;
    document.getElementById('mp-amount').value = '20.00';

    await handler.handleUpdatedCheckout();

    expect(triggerHandler.loadSuperToken).toHaveBeenCalledWith('20.00');
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
  });

  it('mounts Custom after returning to a new card and recovers detached fields on later updates', async () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    const containers = ['cardNumber', 'expirationDate', 'securityCode'].map((field) => {
      const element = document.createElement('div');
      element.id = `form-checkout__${field}-container`;
      document.getElementById('checkout').append(element);
      return element;
    });

    await handler.handleUpdatedCheckout();
    expect(handler.cardForm.initCardForm).toHaveBeenCalledTimes(1);
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();

    await handler.handleUpdatedCheckout();
    expect(handler.cardForm.form.unmount).toHaveBeenCalledTimes(1);
    expect(handler.cardForm.initCardForm).toHaveBeenCalledTimes(2);

    containers.forEach((container) => container.append(document.createElement('iframe')));
    await handler.handleUpdatedCheckout();
    expect(handler.cardForm.initCardForm).toHaveBeenCalledTimes(2);
  });

  it('rechecks the mode when Fast Payments becomes active between the timer and its update callback', async () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    jest.advanceTimersByTime(10000);
    document.getElementById('mp_checkout_type').value = 'super_token';

    await jest.advanceTimersByTimeAsync(500);

    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(triggerHandler.loadSuperToken).toHaveBeenCalledTimes(1);
    expect(metrics.mock.calls.map((call) => call[2])).not.toContain('mp_custom_checkout_mobile_recovered');
  });

  it('rechecks field ownership after starting a Fast Payments refresh', async () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    triggerHandler.loadSuperToken.mockImplementation(() => {
      document.getElementById('mp_checkout_type').value = 'super_token';
      return Promise.resolve();
    });

    await handler.handleUpdatedCheckout();

    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(handler.cardForm.form.unmount).not.toHaveBeenCalled();
  });

  it('ignores recovery when another gateway is selected and removes listeners on destroy', async () => {
    document.getElementById('payment_method_woo-mercado-pago-custom').checked = false;
    await jest.advanceTimersByTimeAsync(10000);
    expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    expect(triggerHandler.loadSuperToken).not.toHaveBeenCalled();

    expect(metrics.mock.calls.map((call) => call[2])).toEqual(['mp_custom_checkout_mobile_started']);

    handler._mobileObserver.destroy();
    expect(listeners.get(document).get('updated_checkout').size).toBe(0);
    expect(listeners.get(document.body).get('cfw_pre_updated_checkout').size).toBe(0);
  });
});

describe('MPEventHandler - validateCheckoutThenContinue', () => {
  let handler;
  let MPEventHandler;

  beforeAll(() => {
    global.wc_mercadopago_custom_event_handler_params = {
      is_mobile: false,
    };

    global.jQuery = jest.fn(checkoutJQuery);

    global.MPSuperTokenErrorCodes = {
      SELECT_PAYMENT_METHOD_ERROR: 'SELECT_PAYMENT_METHOD_ERROR',
      SELECT_PAYMENT_METHOD_NOT_VALID: 'SELECT_PAYMENT_METHOD_NOT_VALID',
      AUTHORIZE_PAYMENT_METHOD_ERROR: 'AUTHORIZE_PAYMENT_METHOD_ERROR',
      AUTHORIZE_PAYMENT_METHOD_USER_CANCELLED: 'AUTHORIZE_PAYMENT_METHOD_USER_CANCELLED',
      UPDATE_SECURITY_CODE_ERROR: 'UPDATE_SECURITY_CODE_ERROR',
      SUPER_TOKEN_PAYMENT_METHODS_NOT_FOUND: 'SUPER_TOKEN_PAYMENT_METHODS_NOT_FOUND',
      SUPER_TOKEN_AUTHENTICATOR_NOT_FOUND: 'SUPER_TOKEN_AUTHENTICATOR_NOT_FOUND',
    };
    global.sendMetric = jest.fn();

    MPEventHandler = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: global.jQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
      setTimeout: global.setTimeout,
      clearTimeout: global.clearTimeout,
      AbortController: global.AbortController,
      sendMetric: global.sendMetric,
    });
  });

  beforeEach(() => {
    document.body.innerHTML = '';
    document.body.className = '';
    global.sendMetric.mockClear();

    const cardForm = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
    };

    const threeDSHandler = {
      set3dsStatusValidationListener: jest.fn(),
    };

    handler = new MPEventHandler(cardForm, threeDSHandler);
  });

  // =========================================================================
  // validateCheckoutThenContinue — server-side pre-validation (wc_ajax_mp_validate_checkout)
  // Replaces the legacy CSS check: no fallback, trust the endpoint 100%.
  // =========================================================================
  describe('validateCheckoutThenContinue()', () => {
    let onValid;
    const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

    beforeEach(() => {
      onValid = jest.fn();
      window.wc_mercadopago_checkout_update_params = {
        validationEndpoint: 'https://store.test/?wc-ajax=mp_validate_checkout',
      };
      handler.getCheckoutForm = jest.fn().mockReturnValue({
        serialize: () => 'billing_postcode=12345',
        serializeArray: () => [{ name: 'billing_postcode', value: '12345' }],
        length: 1,
        prepend: jest.fn(),
      });
      handler.isOrderPayPage = jest.fn().mockReturnValue(false);
      handler.showCheckoutClassicLoader = jest.fn();
      handler.hideCheckoutClassicLoader = jest.fn();
    });

    afterEach(() => {
      delete global.fetch;
      delete window.wc_mercadopago_checkout_update_params;
      delete window.mpResolveCheckoutValidation;
    });

    describe('single-use captcha (PR #1517 review)', () => {
      const { loadJQuery } = require('../../basic/checkout-pro-fast-payments-fixture');

      function mountCheckoutWithCaptcha() {
        const form = document.createElement('form');
        form.className = 'checkout';
        [
          ['billing_first_name', 'synthetic buyer'],
          ['billing_note', 'line 1\nline 2 & more'],
          ['g-recaptcha-response', 'synthetic-recaptcha'],
          ['h-captcha-response', 'synthetic-hcaptcha'],
          ['cf-turnstile-response', 'synthetic-turnstile'],
          ['billing_postcode', '01310-100'],
        ].forEach(([name, value]) => {
          const input = document.createElement(name === 'billing_note' ? 'textarea' : 'input');
          input.name = name;
          input.value = value;
          form.append(input);
        });
        document.body.replaceChildren(form);
        return form;
      }

      it('Given a checkout form with captcha tokens, When it is serialized for the pre-validation, Then the tokens are left out and every other field is encoded as jQuery 3 .serialize() does', () => {
        const form = mountCheckoutWithCaptcha();
        const realJQuery = loadJQuery();
        handler.getCheckoutForm = () => realJQuery(form);

        const body = handler.serializeCheckoutForValidation();

        expect(body).not.toMatch(/recaptcha|hcaptcha|turnstile/);
        form.querySelectorAll('[name$="-response"]').forEach((captcha) => captcha.remove());
        expect(body).toBe(realJQuery(form).serialize());
        expect(body).toBe('billing_first_name=synthetic%20buyer&billing_note=line%201%0D%0Aline%202%20%26%20more&billing_postcode=01310-100');
      });

      it('Given a checkout form with a captcha, When the pre-validation request is sent, Then its body has no captcha token', async () => {
        const form = mountCheckoutWithCaptcha();
        const realJQuery = loadJQuery();
        handler.getCheckoutForm = () => realJQuery(form);
        window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'PROCEED' });
        global.fetch = jest.fn().mockResolvedValue({ json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }) });

        handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
        await flush();

        expect(global.fetch.mock.calls[0][1].body).not.toMatch(/-response=/);
        expect(global.fetch.mock.calls[0][1].body).toContain('billing_postcode=01310-100');
        expect(onValid).toHaveBeenCalledTimes(1);
      });

      it('Given captcha tokens are left out of the pre-validation, When the body is built, Then the runtime metric reports each field name and never a token', () => {
        const form = mountCheckoutWithCaptcha();
        const realJQuery = loadJQuery();
        handler.getCheckoutForm = () => realJQuery(form);
        const metrics = { captchaFieldToggledOnPreValidation: jest.fn() };
        handler.setSuperTokenDependencies({
          triggerHandler: {}, authenticator: {}, paymentMethods: {}, metrics, errorHandler: {},
        });

        handler.serializeCheckoutForValidation();

        expect(metrics.captchaFieldToggledOnPreValidation.mock.calls).toEqual([
          ['disabled', 'g-recaptcha-response'],
          ['disabled', 'h-captcha-response'],
          ['disabled', 'cf-turnstile-response'],
        ]);
        expect(JSON.stringify(metrics.captchaFieldToggledOnPreValidation.mock.calls)).not.toMatch(/synthetic-/);
      });

      it('Given the metric fails or the runtime is absent, When the body is built, Then the captcha is still left out', () => {
        const form = mountCheckoutWithCaptcha();
        const realJQuery = loadJQuery();
        handler.getCheckoutForm = () => realJQuery(form);
        handler.setSuperTokenDependencies({
          triggerHandler: {}, authenticator: {}, paymentMethods: {}, errorHandler: {},
          metrics: { captchaFieldToggledOnPreValidation: jest.fn(() => { throw new Error('synthetic metric failure'); }) },
        });

        expect(handler.serializeCheckoutForValidation()).not.toMatch(/-response=/);
        handler.mpSuperTokenMetrics = null;
        expect(handler.serializeCheckoutForValidation()).not.toMatch(/-response=/);
      });

      it('Given the page jQuery, When the handler marks it, Then the runtime captcha spy is told to stay out, and an installed spy is left as is', () => {
        const previous = window.jQuery;
        const serialize = function serialize() {};
        window.jQuery = { fn: { serialize } };
        MPEventHandler.markCaptchaSerializeHandled();
        expect(serialize.__mpRecaptchaSpy).toBe(true);

        const installedSpy = function patchedSerialize() {};
        installedSpy.__mpRecaptchaSpy = true;
        window.jQuery = { fn: { serialize: installedSpy } };
        MPEventHandler.markCaptchaSerializeHandled();
        expect(window.jQuery.fn.serialize).toBe(installedSpy);

        delete window.jQuery;
        expect(() => MPEventHandler.markCaptchaSerializeHandled()).not.toThrow();
        window.jQuery = previous;
      });
    });

    it('Given the resolver returns PROCEED, When the form validation resolves, Then should fetch once, call onValid and preventDefault', async () => {
      window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'PROCEED' });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }),
      });
      const event = { preventDefault: jest.fn() };

      handler.validateCheckoutThenContinue(event, onValid);
      await flush();

      expect(global.fetch).toHaveBeenCalledTimes(1);
      expect(event.preventDefault).toHaveBeenCalledTimes(1);
      expect(onValid).toHaveBeenCalledTimes(1);
      // Regression guard: the validation overlay must be cleared before handing off to the
      // continuation, otherwise createToken's card-field failures leave the form stuck loading.
      expect(handler.hideCheckoutClassicLoader).toHaveBeenCalledTimes(1);
      // PROCEED is not a fail open — the plugin emits no metric (PASSED lives on the CDN resolver).
      expect(global.sendMetric).not.toHaveBeenCalled();
      expect(handler.isValidating).toBe(false);
    });

    it('after checkout_error without validation in-flight, the next validateCheckoutThenContinue() should still call onValid()', async () => {
      // Regression guard for the stuck-button scenario: checkout_error fires after server
      // refuses payment (no fetch in-flight), leaving _validationCancelled=true. The next
      // attempt must reset the flag so onValid() is not permanently suppressed.
      window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'PROCEED' });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }),
      });

      handler._validationAbortController = null;
      handler.handleCheckoutError();
      expect(handler._validationCancelled).toBe(true);

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).toHaveBeenCalledTimes(1);
    });

    it('when _validationCancelled is set before the buffered response resolves, then should not call onValid()', async () => {
      // Covers the race where abort() is called after the response is fully buffered:
      // no AbortError is thrown, so the .catch() guard never fires — the .then() guard
      // must catch this case to prevent ghost state.
      window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'PROCEED' });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }),
      });
      const event = { preventDefault: jest.fn() };

      handler.validateCheckoutThenContinue(event, onValid);
      // Simulate handleCheckoutError() firing before the microtask queue drains
      handler._validationCancelled = true;
      await flush();

      expect(onValid).not.toHaveBeenCalled();
    });

    it('Given the resolver returns BLOCK, When the form validation resolves, Then should show the errors and NOT continue tokenization', async () => {
      const errors = [{ field: 'billing_postcode', code: 'postcode', message: 'Postcode is required' }];
      window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'BLOCK', errors });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: false, errors } }),
      });
      handler.displayCheckoutValidationErrors = jest.fn();

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).not.toHaveBeenCalled();
      expect(handler.displayCheckoutValidationErrors).toHaveBeenCalledWith(errors);
      expect(handler.hideCheckoutClassicLoader).toHaveBeenCalledTimes(1);
      expect(handler.isValidating).toBe(false);
    });

    it('Given the route fetch fails (network), When the buyer pays, Then should fail open carrying the cause and not block', async () => {
      global.fetch = jest.fn().mockRejectedValue(new Error('Failed to fetch'));
      handler.displayCheckoutValidationErrors = jest.fn();

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).toHaveBeenCalledTimes(1);
      expect(handler.displayCheckoutValidationErrors).not.toHaveBeenCalled();
      expect(handler.hideCheckoutClassicLoader).toHaveBeenCalledTimes(1);
      expect(handler.isValidating).toBe(false);
      // Migrated: value = reason, message = cause, target (Datadog event) = FAIL_OPEN metric.
      expect(global.sendMetric).toHaveBeenCalledWith(
        'NETWORK',
        'Failed to fetch',
        'MP_CHECKOUT_AJAX_VALIDATION_FAIL_OPEN'
      );
    });

    it('Given the resolver returns FAIL_OPEN with a cause, When validation resolves, Then should fail open propagating reason and cause', async () => {
      window.mpResolveCheckoutValidation = jest.fn().mockReturnValue({ action: 'FAIL_OPEN', reason: 'SERVER_ERROR', detail: 'unexpected_error' });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: false, data: { error: 'unexpected_error' } }),
      });

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).toHaveBeenCalledTimes(1);
      expect(global.sendMetric).toHaveBeenCalledWith(
        'SERVER_ERROR',
        'unexpected_error',
        'MP_CHECKOUT_AJAX_VALIDATION_FAIL_OPEN'
      );
      expect(handler.isValidating).toBe(false);
    });

    it('Given the CDN resolver is absent, When validation resolves, Then should fail open with CDN_UNAVAILABLE and not block', async () => {
      delete window.mpResolveCheckoutValidation;
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: false, errors: [{ field: 'billing_city', message: 'x' }] } }),
      });
      handler.displayCheckoutValidationErrors = jest.fn();

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).toHaveBeenCalledTimes(1);
      expect(handler.displayCheckoutValidationErrors).not.toHaveBeenCalled();
      expect(global.sendMetric).toHaveBeenCalledWith(
        'CDN_UNAVAILABLE',
        'validate_checkout_then_continue',
        'MP_CHECKOUT_AJAX_VALIDATION_FAIL_OPEN'
      );
      expect(handler.isValidating).toBe(false);
    });

    it('Given the CDN resolver throws, When validation resolves, Then should fail open with CDN_ERROR carrying the cause', async () => {
      window.mpResolveCheckoutValidation = jest.fn(() => { throw new Error('resolver boom'); });
      global.fetch = jest.fn().mockResolvedValue({
        json: () => Promise.resolve({ success: true, data: { valid: false, errors: [] } }),
      });

      handler.validateCheckoutThenContinue({ preventDefault: jest.fn() }, onValid);
      await flush();

      expect(onValid).toHaveBeenCalledTimes(1);
      expect(global.sendMetric).toHaveBeenCalledWith(
        'CDN_ERROR',
        'resolver boom',
        'MP_CHECKOUT_AJAX_VALIDATION_FAIL_OPEN'
      );
      expect(handler.isValidating).toBe(false);
    });

    it('when a validation is already in progress, then a second call should be ignored (single fetch)', async () => {
      // Pending fetch keeps the lock held across the second call.
      global.fetch = jest.fn().mockReturnValue(new Promise(() => {}));
      const event = { preventDefault: jest.fn() };

      handler.validateCheckoutThenContinue(event, onValid);
      handler.validateCheckoutThenContinue(event, onValid);

      expect(global.fetch).toHaveBeenCalledTimes(1);
      expect(handler.isValidating).toBe(true);
    });

    it('Given the endpoint URL is missing, When the buyer pays, Then should fail open without blocking and emit the fail-open metric', () => {
      window.wc_mercadopago_checkout_update_params = {};
      global.fetch = jest.fn();
      const event = { preventDefault: jest.fn() };

      handler.validateCheckoutThenContinue(event, onValid);

      expect(global.fetch).not.toHaveBeenCalled();
      expect(event.preventDefault).not.toHaveBeenCalled();
      expect(onValid).toHaveBeenCalledTimes(1);
      expect(global.sendMetric).toHaveBeenCalledWith(
        'ENDPOINT_MISSING',
        'validate_checkout_then_continue',
        'MP_CHECKOUT_AJAX_VALIDATION_FAIL_OPEN'
      );
    });

    it('when on the order-pay page, then should skip pre-validation, not fetch and call onValid directly', () => {
      // order-pay posts #order_review (woocommerce-pay-nonce), which this endpoint cannot
      // validate; pre-validating would fail open with 'server_error' on every order-pay payment.
      handler.isOrderPayPage = jest.fn().mockReturnValue(true);
      global.fetch = jest.fn();
      const event = { preventDefault: jest.fn() };

      handler.validateCheckoutThenContinue(event, onValid);

      expect(global.fetch).not.toHaveBeenCalled();
      expect(event.preventDefault).not.toHaveBeenCalled();
      expect(onValid).toHaveBeenCalledTimes(1);
      // Not a fail open — it is a deliberate skip, so no fail-open metric is emitted.
      expect(global.sendMetric).not.toHaveBeenCalled();
      expect(handler.isValidating).toBe(false);
    });

    // ---- error rendering + loader visibility ----------------------------
    describe('error rendering and loaders', () => {
      beforeEach(() => {
        // jsdom does not implement scrollIntoView
        Element.prototype.scrollIntoView = jest.fn();
      });

      it('renders the errors as a list inside the WooCommerce notice group', () => {
        document.body.innerHTML = '<div class="woocommerce-NoticeGroup-checkout"></div>';

        handler.displayCheckoutValidationErrors([
          { field: 'billing_postcode', code: 'postcode', message: 'Postcode is required' },
          { field: 'billing_email', code: 'email', message: 'Invalid email' },
        ]);

        const list = document.querySelector('.woocommerce-NoticeGroup-checkout ul.woocommerce-error');
        expect(list).not.toBeNull();
        const items = list.querySelectorAll('li');
        expect(items).toHaveLength(2);
        expect(items[0].textContent).toBe('Postcode is required');
        expect(list.getAttribute('role')).toBe('alert');
      });

      it('prepends the error list to the checkout form when there is no notice group', () => {
        const prepend = jest.fn();
        handler.getCheckoutForm = jest.fn().mockReturnValue({ length: 1, prepend });

        handler.displayCheckoutValidationErrors([{ field: 'x', code: 'x', message: 'Some error' }]);

        expect(prepend).toHaveBeenCalledTimes(1);
        const list = prepend.mock.calls[0][0];
        expect(list.className).toBe('woocommerce-error');
        expect(list.querySelectorAll('li')).toHaveLength(1);
      });

      it('does nothing when there are no error messages', () => {
        document.body.innerHTML = '<div class="woocommerce-NoticeGroup-checkout"></div>';

        handler.displayCheckoutValidationErrors([{ field: 'x', code: 'x' }]); // no message

        expect(document.querySelector('.woocommerce-error')).toBeNull();
      });

      it('uses the card-form spinner on the Order Pay page', () => {
        handler.isOrderPayPage = jest.fn().mockReturnValue(true);
        handler.cardForm.createLoadSpinner = jest.fn();
        handler.cardForm.removeLoadSpinner = jest.fn();

        handler.showValidationLoader();
        handler.hideValidationLoader();

        expect(handler.cardForm.createLoadSpinner).toHaveBeenCalledTimes(1);
        expect(handler.cardForm.removeLoadSpinner).toHaveBeenCalledTimes(1);
      });
    });
  });

  // =========================================================================
  // handlePaymentMethodSelected
  // =========================================================================
  describe('handlePaymentMethodSelected()', () => {
    let superTokenTriggerHandler;
    let superTokenPaymentMethods;

    beforeEach(() => {
      superTokenPaymentMethods = {
        getPaymentMethodsListElement: jest.fn().mockReturnValue(null),
        reset: jest.fn(),
      };
      superTokenTriggerHandler = {
        isSuperTokenPaymentMethodsLoaded: jest.fn().mockReturnValue(false),
        isFetchingPaymentMethods: false,
        loadSuperToken: jest.fn().mockResolvedValue(),
        cancelLoad: jest.fn(),
      };
      handler.getSuperTokenDeps = jest.fn().mockReturnValue({
        superTokenTriggerHandler,
        superTokenPaymentMethods,
      });
      handler.isCheckoutCustomPaymentMethodSelected = jest.fn().mockReturnValue(false);
      handler.cardForm.getAmount = jest.fn().mockReturnValue('100.00');
      handler.cardForm.amount = '100.00';
    });

    it('Given Super Token is mid-fetch (isFetchingPaymentMethods=true), When non-custom method selected, Then should call cancelLoad()', () => {
      superTokenTriggerHandler.isFetchingPaymentMethods = true;

      handler.handlePaymentMethodSelected();

      expect(superTokenTriggerHandler.cancelLoad).toHaveBeenCalledTimes(1);
    });

    it('Given Super Token already loaded (isSuperTokenPaymentMethodsLoaded=true), When non-custom method selected, Then should hide list and NOT call cancelLoad()', () => {
      superTokenTriggerHandler.isSuperTokenPaymentMethodsLoaded.mockReturnValue(true);
      const listElement = { style: { setProperty: jest.fn() } };
      superTokenPaymentMethods.getPaymentMethodsListElement.mockReturnValue(listElement);

      handler.handlePaymentMethodSelected();

      expect(listElement.style.setProperty).toHaveBeenCalledWith('display', 'none', 'important');
      expect(superTokenTriggerHandler.cancelLoad).not.toHaveBeenCalled();
    });

    it('Given Super Token not present (getSuperTokenDeps returns undefined), When non-custom method selected, Then should not throw', () => {
      handler.getSuperTokenDeps = jest.fn().mockReturnValue({
        superTokenTriggerHandler: undefined,
        superTokenPaymentMethods: undefined,
      });

      expect(() => handler.handlePaymentMethodSelected()).not.toThrow();
    });

    it('Given WooCommerce fires updated_checkout (Super Token starts loading) and user quickly switches to Pix, When handlePaymentMethodSelected() fires, Then should interrupt Super Token load and list must not be present in DOM', () => {
      // Step 1: WooCommerce fires updated_checkout → handleUpdatedCheckout triggers loadSuperToken
      handler.isCheckoutCustomPaymentMethodSelected.mockReturnValue(true);
      handler.handleUpdatedCheckout();
      // loadSuperToken is in-flight (as it would be in the real implementation after the call)
      superTokenTriggerHandler.isFetchingPaymentMethods = true;

      // Step 2: user quickly switches to Pix before Super Token finishes loading
      handler.isCheckoutCustomPaymentMethodSelected.mockReturnValue(false);
      handler.handlePaymentMethodSelected();

      expect(superTokenTriggerHandler.loadSuperToken).toHaveBeenCalledTimes(1);
      expect(superTokenTriggerHandler.cancelLoad).toHaveBeenCalledTimes(1);
      expect(document.querySelector('.mp-super-token-payment-methods-list')).toBeNull();
    });
  });

  // =========================================================================
  // handleUpdatedCheckout() — Order Pay page ownership (PPSP-1592)
  // =========================================================================
  describe('handleUpdatedCheckout() — Order Pay page', () => {
    beforeEach(() => {
      handler.cardForm.getAmount = jest.fn().mockReturnValue('100.00');
      handler.cardForm.amount = '100.00';
      handler.getSuperTokenDeps = jest.fn().mockReturnValue({ superTokenTriggerHandler: null });
      handler.isCheckoutCustomPaymentMethodSelected = jest.fn().mockReturnValue(true);
    });

    it('Given Order Pay page, When handleUpdatedCheckout fires, Then it skips the mount path (owned by the dedicated Order Pay flow)', async () => {
      handler.isOrderPayPage = jest.fn().mockReturnValue(true);

      await handler.handleUpdatedCheckout();

      expect(handler.cardForm.createLoadSpinner).not.toHaveBeenCalled();
      expect(handler.cardForm.initCardForm).not.toHaveBeenCalled();
    });

    it('Given a regular (non Order Pay) checkout with custom selected, When handleUpdatedCheckout fires, Then it runs the mount path', async () => {
      handler.isOrderPayPage = jest.fn().mockReturnValue(false);

      await handler.handleUpdatedCheckout();

      expect(handler.cardForm.createLoadSpinner).toHaveBeenCalledTimes(1);
      expect(handler.cardForm.initCardForm).toHaveBeenCalledTimes(1);
    });
  });

  // =========================================================================
  // handleCheckoutError()
  // =========================================================================
  describe('handleCheckoutError()', () => {
    let mockSuperTokenTriggerHandler;

    beforeEach(() => {
      mockSuperTokenTriggerHandler = {
        resetSuperTokenOnError: jest.fn(),
      };

      handler.getSuperTokenDeps = jest.fn().mockReturnValue({
        superTokenTriggerHandler: mockSuperTokenTriggerHandler,
      });
    });

    it('when called, then should reset hasToken and mercado_pago_submit flags', () => {
      handler.hasToken = true;
      handler.mercado_pago_submit = true;

      handler.handleCheckoutError();

      expect(handler.hasToken).toBe(false);
      expect(handler.mercado_pago_submit).toBe(false);
    });

    it('when called mid-validation, then should release the isValidating lock', () => {
      // Guards against a stuck buy button: if checkout_error fires while a validation fetch is
      // still pending, the lock must be released so the buyer can retry.
      handler.isValidating = true;

      handler.handleCheckoutError();

      expect(handler.isValidating).toBe(false);
    });

    it('when called with Super Token active, then should call resetSuperTokenOnError with preserveSelection=true', () => {
      handler.handleCheckoutError();

      expect(mockSuperTokenTriggerHandler.resetSuperTokenOnError).toHaveBeenCalledWith(true);
    });

    it('when superTokenTriggerHandler is undefined, then should not throw', () => {
      handler.getSuperTokenDeps = jest.fn().mockReturnValue({
        superTokenTriggerHandler: undefined,
      });

      expect(() => handler.handleCheckoutError()).not.toThrow();
    });

    it('when called mid-validation with an in-flight fetch, then should abort it to prevent ghost state', () => {
      const mockAbort = jest.fn();
      handler._validationAbortController = { abort: mockAbort };

      handler.handleCheckoutError();

      expect(mockAbort).toHaveBeenCalledTimes(1);
      expect(handler._validationAbortController).toBeNull();
    });

    it('when called mid-validation, then should set _validationCancelled so the catch handler suppresses onValid()', () => {
      handler._validationAbortController = { abort: jest.fn() };
      handler._validationCancelled = false;

      handler.handleCheckoutError();

      expect(handler._validationCancelled).toBe(true);
    });

    it('when called with no in-flight fetch, then should not throw', () => {
      handler._validationAbortController = null;

      expect(() => handler.handleCheckoutError()).not.toThrow();
    });
  });

  describe('setPayerIdentificationInfo() — normalize document number for payload (classic checkout)', () => {
    // Sets up the visible field (#form-checkout__identificationNumber) and the hidden
    // (#payerDocNumber), runs the sync and returns the value that would go to the payload.
    function syncDocNumber(visibleValue, docType = 'CNPJ') {
      document.body.innerHTML =
        `<input id="form-checkout__identificationType" value="${docType}" />` +
        '<input id="payerDocType" type="hidden" />' +
        '<input id="form-checkout__identificationNumber" />' +
        '<input id="payerDocNumber" type="hidden" />';
      document.querySelector('#form-checkout__identificationNumber').value = visibleValue;
      handler.setPayerIdentificationInfo();
      return document.querySelector('#payerDocNumber').value;
    }

    // The submitted value must be raw (no mask) and uppercase.
    // Normalization applies to ALL document types (aligns classic to Blocks).
    const cases = [
      { visible: '12.ABC.345/01DE-35', type: 'CNPJ', expected: '12ABC34501DE35', desc: 'uppercase masked alphanumeric CNPJ → raw' },
      { visible: '12.abc.345/01de-35', type: 'CNPJ', expected: '12ABC34501DE35', desc: 'lowercase masked alphanumeric CNPJ → raw uppercase' },
      { visible: '12abc3450-1de35', type: 'CNPJ', expected: '12ABC34501DE35', desc: 'malformed CNPJ (spurious hyphen) → raw uppercase' },
      { visible: '11.222.333/0001-81', type: 'CNPJ', expected: '11222333000181', desc: 'legacy numeric CNPJ → raw (no regression)' },
      { visible: '123.456.789-01', type: 'CPF', expected: '12345678901', desc: 'masked CPF → raw (normalization applies to all doc types)' },
      { visible: '12.345.678-K', type: 'RUT', expected: '12345678K', desc: 'RUT with K check digit → K preserved, mask stripped' },
    ];

    test.each(cases)('#payerDocNumber receives "$expected" from "$visible" — $desc', ({ visible, type, expected }) => {
      expect(syncDocNumber(visible, type)).toBe(expected);
    });
  });

  describe('normalizeDocumentNumber()', () => {
    test('strips the mask and uppercases the document number (masked CPF → raw)', () => {
      expect(handler.normalizeDocumentNumber('123.456.789-01')).toBe('12345678901');
    });
  });
});

// =============================================================================
// T05 — Instrumentação do createCardToken via callSdkWithMetrics (mp_api_error)
// =============================================================================
describe('MPEventHandler - createToken (T05 mp_api_error instrumentation)', () => {
  let MPEventHandlerForT05;
  let handler;
  let cardFormMock;
  let sendMetricMock;
  const sdkMetricsPath = resolveAlias('assets/js/checkouts/mp-sdk-metrics.js');

  beforeAll(() => {
    sendMetricMock = jest.fn();

    // Carrega o callSdkWithMetrics real, com window.sendMetric mocado
    const callSdkWithMetrics = loadFile(sdkMetricsPath, 'callSdkWithMetrics', {
      window: { sendMetric: sendMetricMock },
    });

    // Source do event-handler.js usa window.callSdkWithMetrics — populamos no global.window
    global.window.callSdkWithMetrics = callSdkWithMetrics;

    // jQuery e demais globais já foram setados pelo describe anterior;
    // aqui re-carregamos MPEventHandler com window.callSdkWithMetrics disponível via global.
    MPEventHandlerForT05 = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: global.jQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
    });
  });

  beforeEach(() => {
    mountPaymentForm();
    delete global.CheckoutPage; // evita short-circuit do installmentsWasSelected
    sendMetricMock.mockClear();

    cardFormMock = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
      scrollToCardForm: jest.fn(),
      removeBlockOverlay: jest.fn(),
      form: {
        createCardToken: jest.fn(),
      },
    };

    handler = new MPEventHandlerForT05(cardFormMock, {
      set3dsStatusValidationListener: jest.fn(),
    });
  });

  test('TC-EH-T05-01: SDK rejeita com erro estruturado → sendMetric com mp_api_error e details corretos', async () => {
    const sdkError = {
      message: 'invalid_parameter',
      status: 400,
      cause: [{ code: 'E301', description: 'Invalid card number' }],
    };
    cardFormMock.form.createCardToken.mockRejectedValue(sdkError);

    handler.createToken();

    // Aguarda a cadeia de promises liquidar (rejeição → wrapper.catch → sendMetric → re-throw → outer catch)
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(sendMetricMock).toHaveBeenCalledWith(
      '400',
      'invalid_parameter',
      'mp_api_error',
      { api_route: 'createCardToken' }
    );
  });

  test('TC-EH-T05-02: SDK rejeita com string ("Failed to fetch", cenário offline) → sendMetric com value="0"', async () => {
    cardFormMock.form.createCardToken.mockRejectedValue('Failed to fetch');

    handler.createToken();

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(sendMetricMock).toHaveBeenCalledWith(
      '0',
      'Failed to fetch',
      'mp_api_error',
      { api_route: 'createCardToken' }
    );
  });

  test('TC-EH-T05-03: UI recovery existente continua sendo chamada após falha do SDK', async () => {
    cardFormMock.form.createCardToken.mockRejectedValue({ message: 'err' });

    handler.createToken();

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(cardFormMock.scrollToCardForm).toHaveBeenCalled();
    expect(cardFormMock.removeLoadSpinner).toHaveBeenCalled();
  });
});

// =============================================================================
// Observabilidade do token vazio — createCardToken resolve sem token
// =============================================================================
describe('MPEventHandler - createToken (empty token observability)', () => {
  let MPEventHandlerLocal;
  let handler;
  let cardFormMock;
  let checkoutPageMock;
  const sdkMetricsPath = resolveAlias('assets/js/checkouts/mp-sdk-metrics.js');

  beforeAll(() => {
    const callSdkWithMetrics = loadFile(sdkMetricsPath, 'callSdkWithMetrics', {
      window: { sendMetric: jest.fn() },
    });
    global.window.callSdkWithMetrics = callSdkWithMetrics;

    // A emissão da métrica passa pelo CheckoutPage.emitGateBlockedMetric (fonte única);
    // a emissão real de sendMetric é testada em mp-custom-page.test.js. Aqui só verificamos a delegação.
    checkoutPageMock = {
      runPreSubmitGates: jest.fn(),
      emitGateBlockedMetric: jest.fn(),
    };

    MPEventHandlerLocal = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: global.jQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
      CheckoutPage: checkoutPageMock,
    });
  });

  beforeEach(() => {
    mountPaymentForm();
    checkoutPageMock.runPreSubmitGates = jest.fn().mockReturnValue({ passed: true });
    checkoutPageMock.emitGateBlockedMetric = jest.fn();

    cardFormMock = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
      scrollToCardForm: jest.fn(),
      removeBlockOverlay: jest.fn(),
      form: {
        createCardToken: jest.fn(),
      },
    };

    handler = new MPEventHandlerLocal(cardFormMock, {
      set3dsStatusValidationListener: jest.fn(),
    });
  });

  test('Given createCardToken resolves without a token, When createToken runs, Then delegates the empty_token metric to CheckoutPage and still recovers the UI', async () => {
    cardFormMock.form.createCardToken.mockResolvedValue({}); // resolve sem token

    handler.createToken();

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(checkoutPageMock.emitGateBlockedMetric).toHaveBeenCalledWith(
      'CARD',
      'mp_custom_card_validation',
      'empty_token'
    );
    expect(cardFormMock.scrollToCardForm).toHaveBeenCalled();
    expect(cardFormMock.removeLoadSpinner).toHaveBeenCalled();
    expect(cardFormMock.removeBlockOverlay).toHaveBeenCalled();
  });

  test('Given createCardToken resolves with a valid token, When createToken runs, Then does not emit the empty_token metric', async () => {
    cardFormMock.form.createCardToken.mockResolvedValue({ token: 'abc123' });

    handler.createToken();

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(checkoutPageMock.emitGateBlockedMetric).not.toHaveBeenCalled();
  });
});

describe('MPEventHandler - handleWithSuperTokenSubmit', () => {
  const { resolveAlias } = require('../../../helpers/path-resolver');
  const { loadFile } = require('../../../helpers/load-file');
  const eventHandlerPath = resolveAlias('assets/js/checkouts/custom/entities/event-handler.js');

  let handler;
  let MPEventHandler;
  let cardForm;

  beforeAll(() => {
    global.wc_mercadopago_custom_event_handler_params = { is_mobile: false };

    global.jQuery = jest.fn(checkoutJQuery);

    global.MPSuperTokenErrorCodes = {
      SELECT_PAYMENT_METHOD_NOT_VALID: 'SELECT_PAYMENT_METHOD_NOT_VALID',
      SELECT_PAYMENT_METHOD_ERROR: 'SELECT_PAYMENT_METHOD_ERROR',
      SUPER_TOKEN_PAYMENT_METHODS_NOT_FOUND: 'SUPER_TOKEN_PAYMENT_METHODS_NOT_FOUND',
      SUPER_TOKEN_AUTHENTICATOR_NOT_FOUND: 'SUPER_TOKEN_AUTHENTICATOR_NOT_FOUND',
    };

    MPEventHandler = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: global.jQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
    });
  });

  beforeEach(() => {
    mountPaymentForm('super_token');

    cardForm = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
      removeBlockOverlay: jest.fn(),
    };

    handler = new MPEventHandler(cardForm, { set3dsStatusValidationListener: jest.fn() });
  });

  // =========================================================================
  // validateInstallmentSelection — installment not selected
  // =========================================================================
  describe('given a super token method with a valid payment method but no installment selected', () => {
    it('when validateInstallmentSelection returns false, should call removeLoadSpinner and return early without authorizing payment', async () => {
      const mockEvent = { preventDefault: jest.fn() };

      const superTokenPaymentMethods = {
        getActivePaymentMethod: jest.fn().mockReturnValue({ token: 'token-abc' }),
        isSelectedPaymentMethodValid: jest.fn().mockReturnValue(true),
        validateInstallmentSelection: jest.fn().mockReturnValue(false),
      };

      const superTokenAuthenticator = {
        authorizePayment: jest.fn(),
        setSuperTokenValidation: jest.fn(),
      };

      handler.setSuperTokenDependencies({
        triggerHandler: {},
        authenticator: superTokenAuthenticator,
        paymentMethods: superTokenPaymentMethods,
        metrics: { registerClickOnPlaceOrderButton: jest.fn() },
        errorHandler: {},
      });

      await handler.handleWithSuperTokenSubmit(mockEvent, {});

      expect(superTokenPaymentMethods.validateInstallmentSelection).toHaveBeenCalledTimes(1);
      expect(cardForm.removeLoadSpinner).toHaveBeenCalledTimes(1);
      expect(superTokenAuthenticator.authorizePayment).not.toHaveBeenCalled();
    });
  });

  // =========================================================================
  // validateInstallmentSelection throws — generic catch cleanup
  // =========================================================================
  describe('given validateInstallmentSelection throws an unexpected error', () => {
    it('when the error propagates to the generic catch, should call resetSuperTokenOnError as non-recoverable and not authorize payment', async () => {
      const mockEvent = { preventDefault: jest.fn() };
      const domError = new Error('unexpected DOM error');

      const superTokenPaymentMethods = {
        getActivePaymentMethod: jest.fn().mockReturnValue({ token: 'token-abc' }),
        isSelectedPaymentMethodValid: jest.fn().mockReturnValue(true),
        validateInstallmentSelection: jest.fn().mockImplementation(() => { throw domError; }),
      };

      const superTokenTriggerHandler = {
        resetSuperTokenOnError: jest.fn(),
        setLastException: jest.fn(),
      };

      const superTokenAuthenticator = {
        authorizePayment: jest.fn(),
        setSuperTokenValidation: jest.fn(),
      };

      handler.setSuperTokenDependencies({
        triggerHandler: superTokenTriggerHandler,
        authenticator: superTokenAuthenticator,
        paymentMethods: superTokenPaymentMethods,
        metrics: { registerClickOnPlaceOrderButton: jest.fn() },
        errorHandler: {},
      });

      await handler.handleWithSuperTokenSubmit(mockEvent, {});

      expect(superTokenTriggerHandler.resetSuperTokenOnError).toHaveBeenCalledWith(false);
      expect(superTokenTriggerHandler.setLastException).toHaveBeenCalledWith(domError);
      expect(superTokenAuthenticator.authorizePayment).not.toHaveBeenCalled();
    });
  });

  // =========================================================================
  // Refactored bundle present — delegate to the unified finalization
  // =========================================================================
  describe('given the refactored finalization bundle is present', () => {
    afterEach(() => {
      delete window.mpSuperTokenFinalizeClassic;
      delete window.mpSuperTokenMetrics;
    });

    it('when window.mpSuperTokenFinalizeClassic exists, should delegate to it with the checkout callbacks and skip the legacy inline flow', async () => {
      const mockEvent = { preventDefault: jest.fn() };
      const finalizeClassic = jest.fn().mockResolvedValue(undefined);
      window.mpSuperTokenFinalizeClassic = finalizeClassic;

      const superTokenPaymentMethods = {
        getActivePaymentMethod: jest.fn(),
        isSelectedPaymentMethodValid: jest.fn(),
        validateInstallmentSelection: jest.fn(),
      };
      handler.setSuperTokenDependencies({
        triggerHandler: {},
        authenticator: {},
        paymentMethods: superTokenPaymentMethods,
        metrics: { registerClickOnPlaceOrderButton: jest.fn() },
        errorHandler: {},
      });

      await handler.handleWithSuperTokenSubmit(mockEvent, {});

      expect(finalizeClassic).toHaveBeenCalledTimes(1);
      const deps = finalizeClassic.mock.calls[0][0];
      expect(deps.paymentMethods).toBe(superTokenPaymentMethods);
      expect(typeof deps.isOrderPayPage).toBe('function');
      expect(typeof deps.submitCheckoutForm).toBe('function');
      expect(typeof deps.submitOrderPayForm).toBe('function');
      expect(typeof deps.markPaymentReady).toBe('function');
      expect(typeof deps.removeLoader).toBe('function');
      // Context capture reads the selection; legacy validation/authorization must not run.
      expect(superTokenPaymentMethods.validateInstallmentSelection).not.toHaveBeenCalled();
    });

    it('when mpSuperTokenFinalizeClassic rejects unexpectedly, should remove the loader and report a metric instead of freezing the checkout', async () => {
      const mockEvent = { preventDefault: jest.fn() };
      window.mpSuperTokenFinalizeClassic = jest.fn().mockRejectedValue(new Error('boom'));
      window.mpSuperTokenMetrics = { sendMetric: jest.fn() };
      handler.hideCheckoutClassicLoader = jest.fn();
      handler.setSuperTokenDependencies({
        triggerHandler: {},
        authenticator: {},
        paymentMethods: {},
        metrics: { registerClickOnPlaceOrderButton: jest.fn(), sendMetric: window.mpSuperTokenMetrics.sendMetric },
        errorHandler: {},
      });

      // The safety-net catch swallows the rejection so the promise resolves (checkout not frozen).
      await expect(handler.handleWithSuperTokenSubmit(mockEvent, {})).resolves.toBeUndefined();

      expect(handler.cardForm.removeLoadSpinner).toHaveBeenCalled();
      expect(handler.hideCheckoutClassicLoader).toHaveBeenCalled();
      expect(window.mpSuperTokenMetrics.sendMetric).toHaveBeenCalledWith(
        'super_token_finalize_unexpected_error',
        'unexpected_error',
        expect.any(String),
      );
    });
  });

  describe('given an authorized Super Token payment on the standard checkout', () => {
    const { ClassicCheckout } = require('@super-token/adapters/checkout/ClassicCheckout');
    const { FinalizeSuperTokenPayment } = require('@super-token/useCases/FinalizeSuperTokenPayment');
    const AUTHORIZED_TOKEN = 'fixture-authorized-proof';

    let form;
    let submittedForms;
    let deps;

    const buildSuperTokenDependencies = () => ({
      triggerHandler: { resetSuperTokenOnError: jest.fn(), setLastException: jest.fn() },
      authenticator: {
        // The CDN authenticator's contract: a successful authorization writes the proof into the form.
        authorizePayment: jest.fn(async (token) => {
          form.querySelector('[name="mercadopago_custom[authorized_pseudotoken]"]').value = token;
        }),
        setSuperTokenValidation: jest.fn(),
      },
      paymentMethods: {
        getActivePaymentMethod: jest.fn(() => ({ token: AUTHORIZED_TOKEN })),
        isSelectedPaymentMethodValid: jest.fn(() => true),
        validateInstallmentSelection: jest.fn(() => true),
        updateSecurityCode: jest.fn().mockResolvedValue(undefined),
        unmountCardForm: jest.fn(),
      },
      metrics: { registerClickOnPlaceOrderButton: jest.fn(), sendMetric: jest.fn() },
      errorHandler: { handleError: jest.fn() },
    });

    const finalizationFlows = {
      legacy: () => {
        delete window.mpSuperTokenFinalizeClassic;
      },
      refactored: () => {
        window.mpSuperTokenFinalizeClassic = (input) =>
          new ClassicCheckout({ finalize: new FinalizeSuperTokenPayment(), ...input }).finalize();
      },
    };

    beforeEach(() => {
      form = document.querySelector('form.checkout');
      submittedForms = [];
      form.addEventListener('submit', (event) => submittedForms.push(event.target));
      deps = buildSuperTokenDependencies();
      handler.setSuperTokenDependencies(deps);
    });

    afterEach(() => {
      delete window.mpSuperTokenFinalizeClassic;
    });

    describe.each(Object.keys(finalizationFlows))('in the %s finalization flow', (flow) => {
      beforeEach(() => finalizationFlows[flow]());

      it.each([
        ['missing', undefined],
        ['without $checkout_form', {}],
      ])('Given wc_checkout_form is %s, When the authorization succeeds, Then it submits the checkout form captured for the request', async (_description, wcCheckoutForm) => {
        await handler.handleWithSuperTokenSubmit({ preventDefault: jest.fn() }, wcCheckoutForm);

        expect(submittedForms).toEqual([form]);
        expect(deps.triggerHandler.resetSuperTokenOnError).not.toHaveBeenCalled();
        expect(deps.metrics.sendMetric).not.toHaveBeenCalled();
      });

      it('Given WooCommerce passes wc_checkout_form, When the authorization succeeds, Then it submits through the received $checkout_form', async () => {
        const checkoutForm = checkoutJQuery(form);
        const trigger = jest.spyOn(checkoutForm, 'trigger');

        await handler.handleWithSuperTokenSubmit({ preventDefault: jest.fn() }, { $checkout_form: checkoutForm });

        expect(trigger).toHaveBeenCalledWith('submit');
        expect(submittedForms).toEqual([form]);
      });
    });
  });
});

// =============================================================================
// createToken delega os gates pré-submit ao CheckoutPage.runPreSubmitGates (PSW-3963).
// A lógica dos gates (cartão/parcelas/documento — ordem, reason e métrica) é testada
// em mp-custom-page.test.js. Aqui verificamos apenas a delegação e o respeito ao
// veredito { passed }.
// =============================================================================
describe('MPEventHandler - createToken (pre-submit gate delegation)', () => {
  let MPEventHandlerForGate;
  let handler;
  let cardFormMock;
  let checkoutPageMock;

  beforeAll(() => {
    checkoutPageMock = {
      runPreSubmitGates: jest.fn(),
      emitGateBlockedMetric: jest.fn(),
    };

    MPEventHandlerForGate = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: global.jQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
      setTimeout: global.setTimeout,
      clearTimeout: global.clearTimeout,
      CheckoutPage: checkoutPageMock,
    });
  });

  beforeEach(() => {
    mountPaymentForm();
    checkoutPageMock.runPreSubmitGates = jest.fn();
    checkoutPageMock.emitGateBlockedMetric = jest.fn();

    cardFormMock = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
      scrollToCardForm: jest.fn(),
      removeBlockOverlay: jest.fn(),
      form: {
        createCardToken: jest.fn().mockResolvedValue({ token: 'tok_test_123' }),
      },
    };

    handler = new MPEventHandlerForGate(cardFormMock, {
      set3dsStatusValidationListener: jest.fn(),
    });
  });

  test('Given a gate blocks (passed:false), When createToken runs, Then runPreSubmitGates is called with the cardForm, createCardToken is not called, and it returns false', () => {
    checkoutPageMock.runPreSubmitGates.mockReturnValue({ passed: false, gate: 'installments', reason: 'not_selected' });

    const result = handler.createToken();

    expect(checkoutPageMock.runPreSubmitGates).toHaveBeenCalledWith(cardFormMock);
    expect(cardFormMock.form.createCardToken).not.toHaveBeenCalled();
    expect(result).toBe(false);
  });

  test('Given all gates pass (passed:true), When createToken runs, Then createCardToken is called', () => {
    checkoutPageMock.runPreSubmitGates.mockReturnValue({ passed: true });

    handler.createToken();

    expect(checkoutPageMock.runPreSubmitGates).toHaveBeenCalledWith(cardFormMock);
    expect(cardFormMock.form.createCardToken).toHaveBeenCalled();
  });

  test('Given CheckoutPage.runPreSubmitGates is not a function, When createToken runs, Then the gate is skipped and createCardToken is called', () => {
    delete checkoutPageMock.runPreSubmitGates;

    handler.createToken();

    expect(cardFormMock.form.createCardToken).toHaveBeenCalled();
  });

  test('Given the gate passes on the Order Pay page, When the card token is created, Then it delegates to the Order Pay 3DS submission (not the standard checkout submit)', async () => {
    mountPaymentForm('custom', true);
    checkoutPageMock.runPreSubmitGates.mockReturnValue({ passed: true });
    handler.mpFormId = 'order_review';
    handler.handle3dsPayOrderFormSubmission = jest.fn();

    handler.createToken();
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(handler.handle3dsPayOrderFormSubmission).toHaveBeenCalled();
    expect(handler.hasToken).toBe(true);
  });
});

describe('MPEventHandler - Order Pay submit routing & SDK re-submit guard', () => {
  let MPEventHandlerForSubmit;
  let handler;
  let cardFormMock;
  let checkoutPageMock;

  const jqueryStub = jest.fn(checkoutJQuery);

  beforeAll(() => {
    checkoutPageMock = { runPreSubmitGates: jest.fn(), emitGateBlockedMetric: jest.fn() };

    MPEventHandlerForSubmit = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: jqueryStub,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
      setTimeout: global.setTimeout,
      clearTimeout: global.clearTimeout,
      CheckoutPage: checkoutPageMock,
    });
  });

  beforeEach(() => {
    document.body.innerHTML = '';
    checkoutPageMock.runPreSubmitGates = jest.fn();
    cardFormMock = { formMounted: false, form: { unmount: jest.fn() } };
    handler = new MPEventHandlerForSubmit(cardFormMock, { set3dsStatusValidationListener: jest.fn() });
  });

  describe('handleOrderReviewSubmit() — SDK programmatic re-submit', () => {
    test('Given a re-submit with no submitter (the SDK requestSubmit re-fire) while the Custom method is selected, When handled, Then it stops the event (incl. WooCommerce\'s later same-form block handler) and does not route to mercadoPagoFormHandler', () => {
      jest.spyOn(handler, 'isCheckoutCustomPaymentMethodSelected').mockReturnValue(true);
      jest.spyOn(handler, 'mercadoPagoFormHandler');
      const event = { preventDefault: jest.fn(), stopImmediatePropagation: jest.fn(), originalEvent: { submitter: null } };

      const result = handler.handleOrderReviewSubmit(event);

      expect(event.stopImmediatePropagation).toHaveBeenCalled();
      expect(event.preventDefault).toHaveBeenCalled();
      expect(result).toBe(false);
      expect(handler.mercadoPagoFormHandler).not.toHaveBeenCalled();
    });

    test('Given a no-submitter re-submit but the Custom method is NOT selected, When handled, Then the guard does not fire (no preventDefault) and it does not route to the Custom gate', () => {
      jest.spyOn(handler, 'isCheckoutCustomPaymentMethodSelected').mockReturnValue(false);
      jest.spyOn(handler, 'mercadoPagoFormHandler');
      const event = { preventDefault: jest.fn(), originalEvent: { submitter: null } };

      handler.handleOrderReviewSubmit(event);

      expect(event.preventDefault).not.toHaveBeenCalled();
      expect(handler.mercadoPagoFormHandler).not.toHaveBeenCalled();
    });

    test('Given a user-initiated submit (submitter present), When handled, Then it routes to mercadoPagoFormHandler', () => {
      jest.spyOn(handler, 'isCheckoutCustomPaymentMethodSelected').mockReturnValue(true);
      jest.spyOn(handler, 'mercadoPagoFormHandler').mockReturnValue(false);
      const event = { preventDefault: jest.fn(), originalEvent: { submitter: document.createElement('button') } };

      handler.handleOrderReviewSubmit(event);

      expect(handler.mercadoPagoFormHandler).toHaveBeenCalledWith(event);
    });
  });

  describe('mercadoPagoFormHandler() — Super Token does not touch the Custom gate', () => {
    test('Given the checkout type is super_token on the Order Pay page, When mercadoPagoFormHandler runs, Then it routes to the Super Token flow and never calls the Custom pre-submit gate', () => {
      mountPaymentForm('super_token', true);
      jest.spyOn(handler, 'handleWithSuperTokenSubmit').mockImplementation(() => {});
      const event = { preventDefault: jest.fn() };

      const result = handler.mercadoPagoFormHandler(event);

      expect(checkoutPageMock.runPreSubmitGates).not.toHaveBeenCalled();
      expect(handler.handleWithSuperTokenSubmit).toHaveBeenCalled();
      expect(result).toBe(false);
    });
  });
});

// =============================================================================
// mercadoPagoFormHandler — roteamento de branch (PSW-4344)
// A pré-validação server-side (validateCheckoutThenContinue) roda APENAS no
// ramo super_token; o ramo custom (cartão) tokeniza direto, sem fetch.
// =============================================================================
describe('MPEventHandler - prepared checkout readiness', () => {
  it('releases a complete prepared Super Token form with hasToken false without reauthorizing', () => {
    mountPaymentForm('super_token');
    const Handler = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub, jQuery: checkoutJQuery,
    });
    const sdkCreateToken = jest.fn();
    const handler = new Handler({ form: { createCardToken: sdkCreateToken } }, {});
    handler.setSuperTokenDependencies({
      triggerHandler: {}, authenticator: {}, metrics: {}, errorHandler: {},
      paymentMethods: {
        getActivePaymentMethod: () => ({ token: 'fixture-authorized-proof' }), hideSuperTokenError: jest.fn(),
      },
    });
    const authorize = jest.spyOn(handler, 'handleWithSuperTokenSubmit');
    const validate = jest.spyOn(handler, 'validateCheckoutThenContinue');
    handler.mercado_pago_submit = true;
    handler.hasToken = false;

    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(true);
    expect(authorize).not.toHaveBeenCalled();
    expect(validate).not.toHaveBeenCalled();
    expect(sdkCreateToken).not.toHaveBeenCalled();
    expect(handler.hasToken).toBe(false);
    document.body.replaceChildren();
  });

  it('releases a complete prepared Custom form without tokenizing or validating again', () => {
    const form = document.createElement('form');
    form.className = 'checkout';
    const fields = {
      checkout_type: 'custom',
      token: 'fixture-card-token',
      amount: '10.00',
      payment_method_id: 'visa',
      installments: '1',
    };
    const ids = { checkout_type: 'mp_checkout_type', token: 'cardTokenId' };
    Object.entries(fields).forEach(([field, value]) => {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = `mercadopago_custom[${field}]`;
      input.id = ids[field] || field;
      input.value = value;
      form.append(input);
    });
    document.body.replaceChildren(form);

    const sdkCreateToken = jest.fn();
    const MPEventHandlerLocal = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: checkoutJQuery,
    });
    const handler = new MPEventHandlerLocal({ form: { createCardToken: sdkCreateToken } }, {});
    const validate = jest.spyOn(handler, 'validateCheckoutThenContinue');
    handler.mercado_pago_submit = true;
    handler.hasToken = true;

    const result = handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});

    expect(result).toBe(true);
    expect(sdkCreateToken).not.toHaveBeenCalled();
    expect(validate).not.toHaveBeenCalled();
    expect(handler.mercado_pago_submit).toBe(true);
    expect(handler.hasToken).toBe(true);
    document.body.replaceChildren();
  });
});

describe.each(['event-handler.js', 'event-handler.min.js'])('MPEventHandler - Custom readiness recovery with real gates (%s)', (asset) => {
  let handler;
  let form;
  let cardForm;
  let checkoutPage;
  let submit;
  let post;
  let originalScroll;
  let sdkMetricsWrapper;
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
  const field = (name) => form.elements.namedItem(`mercadopago_custom[${name}]`);

  beforeAll(() => {
    originalScroll = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = jest.fn();
  });

  afterAll(() => { Element.prototype.scrollIntoView = originalScroll; });

  beforeEach(() => {
    form = mountPaymentForm();
    sdkMetricsWrapper = window.callSdkWithMetrics;
    delete window.callSdkWithMetrics;
    const container = document.createElement('div');
    container.className = 'mp-checkout-custom-container';
    ['form-checkout__cardNumber-container', 'mp-doc-div',
      'form-checkout__identificationNumber', 'mp-installments-error'].forEach((id) => {
      const element = document.createElement('div');
      element.id = id;
      container.append(element);
    });
    container.querySelector('#mp-doc-div').style.display = 'none';
    const select = document.createElement('select');
    select.id = 'form-checkout__installments';
    ['', '1', '3'].forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      select.append(option);
    });
    select.value = '3';
    container.append(select);
    form.append(container);
    window.wc_mercadopago_custom_checkout_params = {
      error_messages: { default: 'Fixture localized checkout error' },
    };
    const elements = loadFile(resolveAlias('assets/js/checkouts/custom/mp-custom-elements.js'), 'CheckoutElements', {});
    checkoutPage = loadFile(resolveAlias('assets/js/checkouts/custom/mp-custom-page.js'), 'CheckoutPage', {
      CheckoutElements: elements,
      wc_mercadopago_custom_checkout_params: { site_id: 'MLB', input_helper_message: {} },
      wc_mercadopago_custom_page_params: { installments_select_placeholder_text: 'Fixture installments' },
      sendMetric: jest.fn(),
    });
    cardForm = {
      form: { createCardToken: jest.fn().mockResolvedValue({ token: 'fixture-new-card-token' }) },
      removeLoadSpinner: jest.fn(), removeBlockOverlay: jest.fn(), scrollToCardForm: jest.fn(),
    };
    submit = jest.fn(() => {
      if (handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {}) === true) post();
    });
    post = jest.fn(() => ({ done: () => ({ error: jest.fn() }) }));
    const jq = (selector) => Object.assign(checkoutJQuery(selector), { submit });
    jq.post = post;
    const Handler = loadFile(resolveAlias(`assets/js/checkouts/custom/entities/${asset}`), 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: jq, CheckoutPage: checkoutPage,
    });
    handler = new Handler(cardForm, {});
  });

  afterEach(() => {
    document.body.replaceChildren();
    document.body.className = '';
    delete window.wc_mercadopago_custom_checkout_params;
    if (sdkMetricsWrapper) window.callSdkWithMetrics = sdkMetricsWrapper;
  });

  it('recovers a missing token despite stale flags and posts once with the new token', async () => {
    handler.mercado_pago_submit = true;
    handler.hasToken = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(false);
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledTimes(1);
    expect(field('token').value).toBe('fixture-new-card-token');
    expect(field('installments').value).toBe('3');
  });

  it.each(['payment_method_id', 'amount'])('stops after one tokenization if %s remains empty', async (name) => {
    field(name).value = '';
    field('token').value = 'fixture-previous-token';
    handler.mercado_pago_submit = true;
    handler.hasToken = true;
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(submit).not.toHaveBeenCalled();
    expect(post).not.toHaveBeenCalled();
    expect(handler.mercado_pago_submit).toBe(false);
    expect(handler.hasToken).toBe(false);
    expect(cardForm.removeLoadSpinner).toHaveBeenCalled();
    expect(cardForm.removeBlockOverlay).toHaveBeenCalled();
    expect(document.querySelector('.woocommerce-error').textContent).toContain('Fixture localized checkout error');
  });

  it('preserves the real installment gate without calling the SDK', () => {
    document.getElementById('form-checkout__installments').value = '';
    field('installments').value = '';
    handler.mercado_pago_submit = true;
    handler.hasToken = true;
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    expect(cardForm.form.createCardToken).not.toHaveBeenCalled();
    expect(post).not.toHaveBeenCalled();
    expect(handler.mercado_pago_submit).toBe(false);
  });

  it('preserves the real invalid-card gate without calling the SDK', () => {
    document.getElementById('form-checkout__cardNumber-container').classList.add('mp-error');
    handler.mercado_pago_submit = true;
    handler.hasToken = true;
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    expect(cardForm.form.createCardToken).not.toHaveBeenCalled();
    expect(post).not.toHaveBeenCalled();
    expect(cardForm.scrollToCardForm).toHaveBeenCalled();
  });

  it('does not let hasToken alone hold an unprepared attempt', async () => {
    handler.hasToken = true;
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledTimes(1);
  });

  it.each(['missing', 'disabled', 'fieldset', 'duplicate', 'outside'])('rejects a %s token control', async (variant) => {
    const token = field('token');
    token.value = 'fixture-previous-token';
    if (variant === 'missing') token.remove();
    if (variant === 'disabled') token.disabled = true;
    if (variant === 'fieldset') {
      const fieldset = document.createElement('fieldset');
      fieldset.disabled = true;
      form.append(fieldset);
      fieldset.append(token);
    }
    if (variant === 'duplicate') form.append(token.cloneNode());
    if (variant === 'outside') document.body.append(token);
    handler.mercado_pago_submit = true;
    handler.hasToken = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(false);
    await flush();
    expect(post).not.toHaveBeenCalled();
    expect(handler.mercado_pago_submit).toBe(false);
    expect(handler.hasToken).toBe(false);
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
  });

  it('writes the SDK token to the submitted form despite an outside duplicate ID', async () => {
    const outside = field('token').cloneNode();
    outside.value = 'fixture-outside-token';
    document.body.prepend(outside);
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(field('token').value).toBe('fixture-new-card-token');
    expect(outside.value).toBe('fixture-outside-token');
    expect(post).toHaveBeenCalledTimes(1);
  });

  it('permits zero amount as presence without changing its financial meaning', () => {
    field('token').value = 'fixture-prepared-token';
    field('amount').value = '0';
    handler.mercado_pago_submit = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(true);
    expect(cardForm.form.createCardToken).not.toHaveBeenCalled();
  });

  it('does not release prepared Custom data with literal zero installments', async () => {
    field('token').value = 'fixture-prepared-token';
    field('installments').value = '0';
    handler.mercado_pago_submit = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(false);
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(field('installments').value).toBe('3');
    expect(post).toHaveBeenCalledTimes(1);
  });

  it('ignores a disabled duplicate token control', () => {
    field('token').value = 'fixture-prepared-token';
    const duplicate = field('token').cloneNode();
    duplicate.disabled = true;
    form.append(duplicate);
    handler.mercado_pago_submit = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(true);
    expect(cardForm.form.createCardToken).not.toHaveBeenCalled();
  });

  it('uses the submitted form radio despite an outside duplicate ID', async () => {
    const outside = document.getElementById('payment_method_woo-mercado-pago-custom').cloneNode();
    outside.checked = false;
    document.body.prepend(outside);
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(post).toHaveBeenCalledTimes(1);
  });

  it.each(['wallet_button'])('preserves prepared %s behavior without applying the Custom guard', (type) => {
    field('checkout_type').value = type;
    field('amount').value = '';
    handler.mercado_pago_submit = true;
    expect(handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {})).toBe(true);
    expect(cardForm.form.createCardToken).not.toHaveBeenCalled();
  });

  it.each(['super_token', 'wallet_button', 'pix', 'replaced_form', 'replaced_sdk'])('discards a late token after %s takes over', async (change) => {
    let resolveToken;
    const sdk = cardForm.form.createCardToken;
    sdk.mockReturnValue(new Promise((resolve) => { resolveToken = resolve; }));
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    if (change === 'replaced_form') form.replaceWith(form.cloneNode(true));
    else if (change === 'replaced_sdk') cardForm.form = { createCardToken: jest.fn() };
    else if (change === 'pix') document.getElementById('payment_method_woo-mercado-pago-custom').checked = false;
    else field('checkout_type').value = change;
    resolveToken({ token: 'fixture-obsolete-token' });
    await flush();
    expect(submit).not.toHaveBeenCalled();
    expect(post).not.toHaveBeenCalled();
    expect(handler.mercado_pago_submit).toBe(false);
    expect(handler.customTokenRequest).toBeNull();
  });

  it('deduplicates clicks while SDK tokenization is pending', async () => {
    let resolveToken;
    cardForm.form.createCardToken.mockReturnValue(new Promise((resolve) => { resolveToken = resolve; }));
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    resolveToken({ token: 'fixture-new-card-token' });
    await flush();
    expect(post).toHaveBeenCalledTimes(1);
  });

  it('allows a new SDK form to tokenize while an obsolete request remains unresolved', async () => {
    let resolveObsolete;
    cardForm.form.createCardToken.mockReturnValue(new Promise((resolve) => { resolveObsolete = resolve; }));
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    cardForm.form = { createCardToken: jest.fn().mockResolvedValue({ token: 'fixture-current-token' }) };
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledTimes(1);
    expect(field('token').value).toBe('fixture-current-token');
    resolveObsolete({ token: 'fixture-obsolete-token' });
    await flush();
    expect(post).toHaveBeenCalledTimes(1);
    expect(field('token').value).toBe('fixture-current-token');
  });

  it('recovers a synchronous SDK failure and permits a later retry', async () => {
    cardForm.form.createCardToken.mockImplementationOnce(() => { throw new Error('fixture failure'); });
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    expect(handler.customTokenRequest).toBeNull();
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() }, {});
    await flush();
    expect(post).toHaveBeenCalledTimes(1);
  });

  it.each(['', 'fixture-prepared-token'])('protects the direct Order Pay path with token %s', (token) => {
    form.className = '';
    form.id = 'order_review';
    field('token').value = token;
    handler.handle3dsPayOrderFormSubmission();
    expect(post).toHaveBeenCalledTimes(token ? 1 : 0);
  });

  it.each([['the card row', false], ['only the Mercado Pago row', true]])('closes the card spinner immediately when the Order Pay payment is declined with %s', (_name, withoutCard) => {
    form.className = '';
    form.id = 'order_review';
    if (withoutCard) {
      const ownHost = document.createElement('div');
      ownHost.setAttribute('data-fp-cho-pro-host', '');
      form.appendChild(ownHost);
    }
    field('token').value = 'fixture-prepared-token';
    cardForm.initCardForm = jest.fn();
    post.mockImplementation(() => ({
      done: (callback) => {
        callback({ result: 'fail', messages: 'Fixture declined' });
        return { error: jest.fn() };
      },
    }));

    handler.handle3dsPayOrderFormSubmission();

    // The declined card form must be visible now, not after a pending Super Token load.
    expect(cardForm.removeLoadSpinner).toHaveBeenCalledWith({ immediate: true });
    // Without the card row there are no card fields to mount.
    expect(cardForm.initCardForm).toHaveBeenCalledTimes(withoutCard ? 0 : 1);
  });

  it('does not submit an incomplete Order Pay form after SDK completion', async () => {
    form.className = '';
    form.id = 'order_review';
    handler.mpFormId = 'order_review';
    field('payment_method_id').value = '';
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() });
    await flush();
    expect(cardForm.form.createCardToken).toHaveBeenCalledTimes(1);
    expect(post).not.toHaveBeenCalled();
    expect(cardForm.removeBlockOverlay).toHaveBeenCalled();
    // The incomplete-payment error must show with the card form now.
    expect(cardForm.removeLoadSpinner).toHaveBeenCalledWith({ immediate: true });
  });

  it('removes the later WooCommerce Order Pay overlay after a synchronous SDK failure', async () => {
    form.className = '';
    form.id = 'order_review';
    let blocked = false;
    cardForm.removeBlockOverlay.mockImplementation(() => { blocked = false; });
    cardForm.form.createCardToken.mockImplementation(() => { throw new Error('fixture failure'); });
    handler.mercadoPagoFormHandler({ preventDefault: jest.fn() });
    // Model only WooCommerce's later blockOnSubmit UI effect, not the recovery.
    blocked = true;
    await flush();
    expect(blocked).toBe(false);
    expect(post).not.toHaveBeenCalled();
  });
});

describe('MPEventHandler - mercadoPagoFormHandler (branch routing)', () => {
  let MPEventHandlerLocal;
  let handler;

  beforeAll(() => {
    MPEventHandlerLocal = loadFile(eventHandlerPath, 'MPEventHandler', {
      MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub,
      jQuery: checkoutJQuery,
      wc_mercadopago_custom_event_handler_params: global.wc_mercadopago_custom_event_handler_params,
      MPSuperTokenErrorCodes: global.MPSuperTokenErrorCodes,
      sendMetric: global.sendMetric,
    });
  });

  beforeEach(() => {
    mountPaymentForm();

    const cardForm = {
      formMounted: false,
      initCardForm: jest.fn(),
      createLoadSpinner: jest.fn(),
      removeLoadSpinner: jest.fn(),
    };

    handler = new MPEventHandlerLocal(cardForm, { set3dsStatusValidationListener: jest.fn() });
    handler.setMercadoPagoSessionId = jest.fn();
    handler.getSuperTokenDeps = jest.fn().mockReturnValue({});
    jest.spyOn(handler, 'setPayerIdentificationInfo').mockImplementation(() => {});
    jest.spyOn(handler, 'createToken').mockReturnValue(false);
    jest.spyOn(handler, 'validateCheckoutThenContinue').mockImplementation(() => {});
    global.window.fetch = jest.fn();
  });

  afterEach(() => {
    delete global.window.fetch;
  });

  it('Given a custom (card) submit, When mercadoPagoFormHandler runs, Then it tokenizes directly without pre-validation and returns false', () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    const event = { preventDefault: jest.fn() };

    const result = handler.mercadoPagoFormHandler(event, {});

    expect(handler.validateCheckoutThenContinue).not.toHaveBeenCalled();
    expect(global.window.fetch).not.toHaveBeenCalled();
    expect(handler.setPayerIdentificationInfo).toHaveBeenCalledTimes(1);
    expect(handler.createToken).toHaveBeenCalledTimes(1);
    expect(result).toBe(false);
  });

  it('Given a super_token submit, When mercadoPagoFormHandler runs, Then it still runs the pre-validation and returns false (regression guard)', () => {
    document.getElementById('mp_checkout_type').value = 'super_token';
    const event = { preventDefault: jest.fn() };

    const result = handler.mercadoPagoFormHandler(event, {});

    expect(handler.validateCheckoutThenContinue).toHaveBeenCalledTimes(1);
    expect(handler.createToken).not.toHaveBeenCalled();
    expect(result).toBe(false);
  });

  it('Given hasToken is set without ready state, When the Custom handler runs, Then it tokenizes again instead of remaining blocked', () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    handler.hasToken = true;
    const event = { preventDefault: jest.fn() };

    const result = handler.mercadoPagoFormHandler(event, {});

    expect(handler.validateCheckoutThenContinue).not.toHaveBeenCalled();
    expect(handler.setPayerIdentificationInfo).toHaveBeenCalledTimes(1);
    expect(handler.createToken).toHaveBeenCalledTimes(1);
    expect(result).toBe(false);
  });

  it('Given a submit already in progress (mercado_pago_submit=true), When mercadoPagoFormHandler runs, Then it returns true and neither validates nor tokenizes', () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    document.getElementById('cardTokenId').value = 'fixture-prepared-token';
    handler.mercado_pago_submit = true;
    const event = { preventDefault: jest.fn() };

    const result = handler.mercadoPagoFormHandler(event, {});

    expect(handler.validateCheckoutThenContinue).not.toHaveBeenCalled();
    expect(handler.createToken).not.toHaveBeenCalled();
    expect(result).toBe(true);
  });

  it('Given the Order Pay page with the custom method, When mercadoPagoFormHandler runs, Then it tokenizes directly without pre-validation (Order Pay behavior unchanged)', () => {
    document.getElementById('mp_checkout_type').value = 'custom';
    mountPaymentForm('custom', true);
    const event = { preventDefault: jest.fn() };

    const result = handler.mercadoPagoFormHandler(event, {});

    expect(handler.validateCheckoutThenContinue).not.toHaveBeenCalled();
    expect(global.window.fetch).not.toHaveBeenCalled();
    expect(handler.createToken).toHaveBeenCalledTimes(1);
    expect(result).toBe(false);
  });
});

/**
 * End to end on the Classic checkout: the real card spinner (MPCardForm), the real card
 * handler (MPEventHandler.handleUpdatedCheckout) and the real Super Token coordinator
 * (SuperTokenTriggerHandler: e-mail reset, load guard and reset tail). Only the SDK query and the
 * list rendering of the saved methods are simulated.
 */
describe('MPEventHandler - card spinner shared with the Super Token e-mail reset', () => {
  const { SuperTokenTriggerHandler } = require('@super-token/adapters/runtime/SuperTokenTriggerHandler');
  const cardFormPath = resolveAlias('assets/js/checkouts/custom/entities/card-form.js');
  let handler;
  let trigger;
  let authenticator;
  let queries;
  let dispatched;
  let timers;
  let paymentMethods;

  const loader = () => document.querySelector('.mp-checkout-custom-load');
  const waitTimeoutMetrics = () => timers.sendMetric.mock.calls
    .filter(([action]) => action === 'MP_SUPER_TOKEN_LOAD_WAIT_TIMEOUT');
  const isSpinnerShown = () => !loader().classList.contains('mp-display-none');
  const loadingEvents = () => dispatched.mock.calls
    .map(([event]) => event.type)
    .filter((type) => type.startsWith('mp_super_token_loading_'));

  beforeEach(() => {
    jest.useFakeTimers();
    mountPaymentForm('super_token');
    document.body.insertAdjacentHTML('beforeend', `<style>.mp-display-none { display: none; }</style>
      <div id="mp-checkout-custom-root" class="mp-checkout-container"></div>
      <div class="mp-checkout-custom-load mp-hidden mp-display-none"></div>`);
    window.melidataReady = Promise.resolve();
    dispatched = jest.spyOn(document, 'dispatchEvent');

    // The SDK boundary: each account-methods query waits until the test answers it.
    queries = [];
    authenticator = {
      getAmountUsed: jest.fn(() => null),
      getEmailUsed: jest.fn(() => null),
      formatAmount: jest.fn((amount) => amount),
      reset: jest.fn(),
      setSuperTokenValidation: jest.fn(),
      getAccountPaymentMethods: jest.fn(() => new Promise((resolve) => queries.push(resolve))),
    };
    paymentMethods = {
      SUPER_TOKEN_STYLES: { PAYMENT_METHOD_LIST: 'mp-payment-method-list' },
      clearRememberedSelections: jest.fn(), reset: jest.fn(),
      renderAccountPaymentMethods: jest.fn().mockResolvedValue(undefined),
      getStoredPaymentMethods: jest.fn(() => []), hasStoredPaymentMethods: jest.fn(() => false),
      hideSuperTokenError: jest.fn(), unmountCardForm: jest.fn(), mountCardForm: jest.fn(),
      getSelectedPreloadedPaymentMethod: jest.fn(() => null), hasCheckoutError: jest.fn(() => false),
      selectLastPaymentMethodChoosen: jest.fn(), selectPreloadedPaymentMethod: jest.fn().mockResolvedValue(undefined),
      storeSelectedPreloadedPaymentMethod: jest.fn(), getActivePaymentMethod: jest.fn(() => null),
      getPaymentMethodElementFromDOM: jest.fn(() => null), showPaymentMethodDetails: jest.fn(),
      paymentMethodIdentifier: jest.fn(() => 'visa'), getLastPaymentMethodChoosen: jest.fn(() => null),
      deselectAllPaymentMethods: jest.fn(), hideAllPaymentMethodDetails: jest.fn(),
      unmountActiveSecurityCodeInstance: jest.fn(), clearActivePaymentMethod: jest.fn(),
      observeCvvRecovery: jest.fn(),
    };
    trigger = new SuperTokenTriggerHandler(
      authenticator,
      { getEmail: jest.fn(() => null), isValid: jest.fn(() => true), onEmailChange: jest.fn(), setupEmailChangeHandlers: jest.fn() },
      paymentMethods,
      { handleError: jest.fn() },
      { sendMetric: jest.fn(), sendStaleCacheMetrics: jest.fn().mockResolvedValue(undefined) },
      'buyer@example.test',
    );

    timers = { Date, setTimeout, clearTimeout, setInterval, clearInterval, sendMetric: jest.fn() };
    const CardForm = loadFile(cardFormPath, 'MPCardForm', { ...global, ...timers });
    const cardForm = Object.create(CardForm.prototype);
    cardForm.amount = '10.00';
    cardForm.formMounted = false;
    const Handler = loadFile(eventHandlerPath, 'MPEventHandler', {
      ...timers, MobileCheckoutClassicObserver: MobileCheckoutClassicObserverStub, jQuery: checkoutJQuery,
    });
    handler = new Handler(cardForm, {});
    handler.mpSuperTokenTriggerHandler = trigger;
    handler.mpSuperTokenAuthenticator = authenticator;
    window.mpSuperTokenTriggerHandler = trigger;
    window.mpCustomCheckoutHandler = { cardForm, eventHandler: handler };
  });

  afterEach(() => {
    delete window.melidataReady;
    delete window.mpSuperTokenTriggerHandler;
    delete window.mpCustomCheckoutHandler;
    jest.clearAllTimers();
    jest.useRealTimers();
    jest.restoreAllMocks();
    document.body.replaceChildren();
  });

  it('keeps the spinner through a Classic refresh until the reset load settles, then shows the methods on the first fade-out', async () => {
    // Page load: the first refresh loads the saved methods and closes its own cycle.
    handler.handleUpdatedCheckout();
    queries.shift()(null);
    await jest.advanceTimersByTimeAsync(500 + 800);
    expect(isSpinnerShown()).toBe(false);

    // The buyer types another e-mail: the coordinator resets and starts a new load.
    trigger.resetCustomCheckout(true);
    expect(trigger.isFetchingPaymentMethods).toBe(true);

    // WooCommerce refreshes the checkout meanwhile; its load call returns at once (same identity).
    await handler.handleUpdatedCheckout();
    await jest.advanceTimersByTimeAsync(2000);

    expect(authenticator.getAccountPaymentMethods).toHaveBeenCalledTimes(2);
    expect(isSpinnerShown()).toBe(true);
    expect(loadingEvents()).toEqual([
      'mp_super_token_loading_start', 'mp_super_token_loading_end', 'mp_super_token_loading_start',
    ]);

    // The reset load settles: the wait closes the cycle and the reset tail closes again 500 ms later.
    queries.shift()([{ token: 'fixture-saved-card' }]);
    await jest.advanceTimersByTimeAsync(100 + 800);

    expect(trigger.isFetchingPaymentMethods).toBe(false);
    expect(isSpinnerShown()).toBe(false);
    expect(loadingEvents()).toEqual([
      'mp_super_token_loading_start', 'mp_super_token_loading_end',
      'mp_super_token_loading_start', 'mp_super_token_loading_end',
    ]);
  });

  // The Jira scenario `classic_overlap_early_end`: a second Classic update with the same amount and
  // e-mail finds the first load pending, so its load call returns at once.
  it('keeps the spinner when a second Classic update finds the first load pending, then reports one cycle', async () => {
    handler.handleUpdatedCheckout();
    expect(trigger.isFetchingPaymentMethods).toBe(true);

    await handler.handleUpdatedCheckout();
    await jest.advanceTimersByTimeAsync(2000);

    expect(authenticator.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
    expect(isSpinnerShown()).toBe(true);
    expect(loadingEvents()).toEqual(['mp_super_token_loading_start']);

    queries.shift()([{ token: 'fixture-saved-card' }]);
    await jest.advanceTimersByTimeAsync(100 + 800);

    expect(isSpinnerShown()).toBe(false);
    expect(loadingEvents()).toEqual(['mp_super_token_loading_start', 'mp_super_token_loading_end']);
  });

  describe('when another e-mail replaces the awaited load near the wait deadline', () => {
    // Page load closes its own cycle, then the buyer types an e-mail: the reset opens a cycle and a
    // Classic refresh during its load starts the wait. At 29.5 s of that wait the buyer types another
    // e-mail, which cancels the pending load and starts a new one inside the same cycle.
    const replaceAwaitedLoadNearDeadline = async () => {
      handler.handleUpdatedCheckout();
      queries.shift()(null);
      await jest.advanceTimersByTimeAsync(500 + 800);

      trigger.resetCustomCheckout(true);
      await handler.handleUpdatedCheckout();
      // The Classic close starts the wait 500 ms after the update.
      await jest.advanceTimersByTimeAsync(500 + 29500);
      expect(isSpinnerShown()).toBe(true);

      trigger.resetCustomCheckout(true);
      expect(authenticator.getAccountPaymentMethods).toHaveBeenCalledTimes(3);
    };

    it('keeps the spinner until the replacing load answers, discarding the replaced answer', async () => {
      await replaceAwaitedLoadNearDeadline();
      await jest.advanceTimersByTimeAsync(2000);

      expect(isSpinnerShown()).toBe(true);
      expect(loadingEvents()).toEqual([
        'mp_super_token_loading_start', 'mp_super_token_loading_end', 'mp_super_token_loading_start',
      ]);

      // The replaced load answers late: its stale result is dropped and the cycle stays open.
      queries.shift()([{ token: 'fixture-stale-card' }]);
      await jest.advanceTimersByTimeAsync(1000);
      expect(trigger.isFetchingPaymentMethods).toBe(true);
      expect(isSpinnerShown()).toBe(true);
      expect(paymentMethods.renderAccountPaymentMethods).not.toHaveBeenCalled();

      queries.shift()([{ token: 'fixture-saved-card' }]);
      await jest.advanceTimersByTimeAsync(100 + 800);

      expect(isSpinnerShown()).toBe(false);
      expect(loadingEvents()).toEqual([
        'mp_super_token_loading_start', 'mp_super_token_loading_end',
        'mp_super_token_loading_start', 'mp_super_token_loading_end',
      ]);
      expect(paymentMethods.renderAccountPaymentMethods).toHaveBeenCalledTimes(1);
      expect(paymentMethods.renderAccountPaymentMethods.mock.calls[0][0]).toEqual([{ token: 'fixture-saved-card' }]);
    });

    it('closes on the deadline of the replacing load when it never answers', async () => {
      await replaceAwaitedLoadNearDeadline();

      await jest.advanceTimersByTimeAsync(29800);
      expect(isSpinnerShown()).toBe(true);
      expect(waitTimeoutMetrics()).toHaveLength(0);

      await jest.advanceTimersByTimeAsync(300 + 800);
      expect(isSpinnerShown()).toBe(false);
      expect(waitTimeoutMetrics()).toHaveLength(1);
      expect(loadingEvents()).toEqual([
        'mp_super_token_loading_start', 'mp_super_token_loading_end',
        'mp_super_token_loading_start', 'mp_super_token_loading_end',
      ]);
    });
  });

  it('closes on the wait deadline even when the timeout metric throws', async () => {
    timers.sendMetric.mockImplementation((action) => {
      if (action === 'MP_SUPER_TOKEN_LOAD_WAIT_TIMEOUT') throw new Error('sessionStorage is blocked');
    });
    handler.handleUpdatedCheckout();
    await handler.handleUpdatedCheckout();

    // The Classic close runs 500 ms after the update, then the 30 s wait, one poll and the fade-out.
    await jest.advanceTimersByTimeAsync(500 + 30000 + 100 + 800);

    expect(isSpinnerShown()).toBe(false);
    expect(waitTimeoutMetrics()).toHaveLength(1);
    expect(loadingEvents()).toEqual(['mp_super_token_loading_start', 'mp_super_token_loading_end']);

    // The close stopped the wait: the throwing metric is not retried while the load stays pending.
    await jest.advanceTimersByTimeAsync(1000);
    expect(waitTimeoutMetrics()).toHaveLength(1);
  });
});
