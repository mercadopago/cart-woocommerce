const { resolveAlias } = require('../../helpers/path-resolver');
const { loadFile } = require('../../helpers/load-file');
const { timers } = require('../fixtures/payment-method-harness');
const { getCheckoutTelemetryContext, setCheckoutTelemetryContext } = require('@super-token/adapters/platform/checkoutTelemetryContext');
const {
  loadJQuery,
  SELECTORS,
  PARAMS,
  STORED_METHODS,
  buildCheckout,
  replacePaymentSection,
  createRuntime,
  createAbBundle,
  installGlobals,
  removeGlobals,
  installValidation,
  CAPTCHA_TOKEN,
  PROOF_SELECTOR,
  VALIDATION_ENDPOINT,
  DEFAULT_ERROR_MESSAGE,
} = require('./checkout-pro-fast-payments-fixture');

const source = resolveAlias('assets/js/checkouts/basic/mp-checkout-pro-fast-payments.js');
const $ = loadJQuery();

const PLACE_ORDER = 'checkout_place_order_woo-mercado-pago-basic';
const METRIC_TARGET = 'mp_checkout_pro_fast_payments';
const METRIC_DETAILS = expect.objectContaining({ checkout_row: 'chopro', ab_variant: expect.any(String) });
const DECIDED = 'mp-fp-cho-pro-decided';
const HOST = 'mp-fp-cho-pro-host';
const OTHER_SELECTED = 'mp-fp-cho-pro-other--selected';
const OTHER_METRIC = 'MP_CHO_PRO_FAST_PAYMENTS_OTHER_METHODS_SELECTED';
const ORIGIN_FIELD = 'mercadopago_custom[fast_payments_origin]';

describe('Checkout Pro Fast Payments (Classic checkout)', () => {
  let documentListeners;

  const el = (selector) => document.querySelector(selector);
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
  // Ready callback + decide + settle all run on 0ms timers; stays far below the 1.5s e-mail check.
  const flush = () => advance(50);
  const metricCalls = (name) => window.sendMetric.mock.calls.filter(([metric]) => metric === name);
  const placeOrder = (form) => $(form).triggerHandler(PLACE_ORDER);
  // The card row's validation (fetch + resolver), the real finalizer and the post run on promise callbacks.
  const settle = drain;
  const originMarker = () => el(`input[name="${ORIGIN_FIELD}"]`);
  const isDecided = () => el(SELECTORS.basicBox).classList.contains(DECIDED);

  function start({ checkout = {}, runtime = createRuntime(), withRuntime = true, reducedMotion = true, bodyClass, params, ab, sourcePath = source } = {}) {
    const form = buildCheckout(checkout);
    if (bodyClass) document.body.classList.add(bodyClass);
    installGlobals({
      $,
      runtime: withRuntime ? runtime : null,
      reducedMotion,
      ...(params === undefined ? {} : { params }),
      ...(ab === undefined ? {} : { ab }),
    });
    loadFile(sourcePath, 'undefined', { ...timers(), Date });
    return { form, runtime };
  }

  async function startEligible(options) {
    const started = start(options);
    await flush();
    return started;
  }

  function typeEmail(value) {
    const input = el('#billing_email');
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function savedMethod(id = 'synthetic-card-1') {
    return el(`${SELECTORS.host} ${SELECTORS.method}[data-id="${id}"]`);
  }

  function expectOtherSelected(selected) {
    const option = el(SELECTORS.other);
    expect(option.classList.contains(OTHER_SELECTED)).toBe(selected);
    expect(option.querySelector('button').getAttribute('aria-pressed')).toBe(String(selected));
  }

  function selectGateway(selector) {
    el(selector).checked = true;
    $(document.body).trigger('payment_method_selected');
  }

  beforeAll(() => new Promise((resolve) => $(resolve)));

  beforeEach(() => {
    jest.useFakeTimers();
    documentListeners = jest.spyOn(document, 'addEventListener');
  });

  afterEach(() => {
    documentListeners.mock.calls.forEach(([type, listener, options]) => document.removeEventListener(type, listener, options));
    $(document).off();
    $(document.body).off();
    $.timers.splice(0);
    $.fx.stop();
    jest.clearAllTimers();
    jest.useRealTimers();
    jest.restoreAllMocks();
    removeGlobals();
    delete window.mpSuperTokenMetrics;
    delete window.mpFastPaymentsGetTelemetryContext;
    delete window.mpFastPaymentsSetTelemetryContext;
    delete window.melidataReady;
    setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'not_available' });
    document.body.className = '';
    document.body.replaceChildren();
  });

  describe('observability of the actual decision', () => {
    test.each([
      ['Classic', false, 'gateway'], ['Order Pay', true, 'gateway'],
      ['Classic', false, 'fragment'], ['Order Pay', true, 'fragment'],
    ])('abandons pending loading (%s, orderPay=%s, replacement=%s) without reporting a presentation', async (_mode, orderPay, reason) => {
      window.melidataReady = Promise.resolve();
      if (orderPay) window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      const events = [];
      for (const type of ['mp_super_token_loading_start', 'mp_super_token_loading_end']) {
        document.addEventListener(type, (event) => events.push({ type, ...event.detail }));
      }
      try {
        const { runtime } = await startEligible({
          checkout: { orderPay }, bodyClass: orderPay ? 'woocommerce-order-pay' : undefined,
        });
        runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
        replacePaymentSection();
        $(document.body).trigger('updated_checkout');
        await drain();
        const pendingId = events.filter((event) => event.type === 'mp_super_token_loading_start').at(-1).loading_id;

        if (reason === 'gateway') selectGateway(SELECTORS.customRadio);
        else {
          replacePaymentSection();
          $(document.body).trigger('updated_checkout');
        }
        await flush();
        expect(events.filter((event) => event.type === 'mp_super_token_loading_end' && event.loading_id === pendingId)).toEqual([]);

        if (reason === 'gateway') {
          selectGateway(SELECTORS.basicRadio);
          await flush();
        }
        const latest = events.filter((event) => event.type === 'mp_super_token_loading_start').at(-1);
        expect(latest.loading_id).not.toBe(pendingId);
        expect(events.filter((event) => event.type === 'mp_super_token_loading_end' && event.loading_id === latest.loading_id))
          .toEqual([expect.objectContaining({ loaded_as: 'super_token_cho_pro' })]);
      } finally {
        delete window.wc_mercadopago_supertoken_bundle_params;
      }
    });

    test.each([
      ['cho_pro_A', 'cho_pro'], ['cho_pro_B', 'super_token_cho_pro'],
    ])('correlates one loading pair for %s and retains assignment when switching to the card row', async (variant, loadedAs) => {
      window.mpFastPaymentsGetTelemetryContext = getCheckoutTelemetryContext;
      window.mpFastPaymentsSetTelemetryContext = setCheckoutTelemetryContext;
      window.melidataReady = Promise.resolve();
      const events = [];
      document.addEventListener('mp_super_token_loading_start', (event) => events.push(['start', event.detail]));
      document.addEventListener('mp_super_token_loading_end', (event) => events.push(['end', event.detail]));
      const previous = Object.getOwnPropertyDescriptor(window.crypto, 'randomUUID');
      Object.defineProperty(window.crypto, 'randomUUID', { configurable: true, value: () => '152de922-5a34-4a2b-b9c6-b2fa3272d41e' });
      try {
        await startEligible({ ab: createAbBundle({ variant }) });
        expect(events).toEqual([
          ['start', expect.objectContaining({ checkout_row: 'chopro', loading_id: '152de922-5a34-4a2b-b9c6-b2fa3272d41e' })],
          ['end', expect.objectContaining({ checkout_row: 'chopro', loading_id: '152de922-5a34-4a2b-b9c6-b2fa3272d41e', loaded_as: loadedAs })],
        ]);
        expect(getCheckoutTelemetryContext()).toEqual({ checkout_row: 'chopro', ab_variant: variant });
        selectGateway(SELECTORS.customRadio);
        expect(getCheckoutTelemetryContext()).toEqual({ checkout_row: 'chocustom', ab_variant: variant });
        expect(el(SELECTORS.customBox).getAttribute('data-mp-fast-payments-presentation')).toBe('super_token');
      } finally {
        if (previous) Object.defineProperty(window.crypto, 'randomUUID', previous);
        else delete window.crypto.randomUUID;
      }
    });

    test('adds row and confirmed assignment to selection and redirect metrics', async () => {
      const { form } = await startEligible();
      el(SELECTORS.other).click();
      placeOrder(form);
      expect(metricCalls(OTHER_METRIC)[0][3]).toEqual({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT')[0][3]).toEqual({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
    });

    test.each([
      ['Classic', false], ['Order Pay', true],
    ])('posts the confirmed assignment with the saved-method payment in %s', async (_mode, orderPay) => {
      window.mpFastPaymentsGetTelemetryContext = getCheckoutTelemetryContext;
      window.mpFastPaymentsSetTelemetryContext = setCheckoutTelemetryContext;
      if (orderPay) {
        window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      }
      try {
        const { form, runtime } = await startEligible({
          checkout: { orderPay },
          bodyClass: orderPay ? 'woocommerce-order-pay' : undefined,
          ab: createAbBundle({ variant: 'cho_pro_B' }),
        });
        const posts = [];
        if (orderPay) {
          runtime.custom.eventHandler.handle3dsPayOrderFormSubmission.mockImplementation(() => {
            posts.push($(form).serialize());
          });
        } else {
          $(form).on('submit', () => {
            if (placeOrder(form) !== false) posts.push($(form).serialize());
            return false;
          });
        }

        savedMethod().click();
        if (orderPay) $(form).trigger('submit');
        else placeOrder(form);
        await settle();

        expect(posts).toHaveLength(1);
        expect(new URLSearchParams(posts[0]).get('mercadopago_custom[fast_payments_ab_variant]')).toBe('cho_pro_B');
        expect(new URLSearchParams(posts[0]).get(ORIGIN_FIELD)).toBe('cho_pro');
      } finally {
        delete window.wc_mercadopago_supertoken_bundle_params;
      }
    });
  });

  describe('inert cases', () => {
    test('Given the server rendered no loader in the Mercado Pago row, When the checkout runs, Then the script stays inert', async () => {
      const ab = createAbBundle();
      const { form, runtime } = start({ checkout: { loader: false }, ab });
      await flush();
      $(document.body).trigger('payment_method_selected');
      $(document.body).trigger('updated_checkout');
      await advance(6000);

      expect(isDecided()).toBe(false);
      expect(el(SELECTORS.host)).toBeNull();
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(window.sendMetric).not.toHaveBeenCalled();
      expect(placeOrder(form)).toBe(true);
      // Where the feature cannot run, the bundle is not asked to fetch its config.
      expect(ab.isActive).not.toHaveBeenCalled();
    });

    test('Given a page without the Classic or Order Pay form (Blocks checkout), When the script loads, Then it stays inert', async () => {
      const runtime = createRuntime();
      buildCheckout();
      el('form.checkout').classList.remove('checkout');
      installGlobals({ $, runtime });
      loadFile(source, 'undefined', { ...timers(), Date });
      await advance(6000);

      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(documentListeners).not.toHaveBeenCalledWith('click', expect.any(Function), true);
    });

    test('Given jQuery is not available, When the script loads, Then nothing runs', async () => {
      const runtime = createRuntime();
      buildCheckout();
      installGlobals({ $, runtime });
      delete window.jQuery;
      loadFile(source, 'undefined', { ...timers(), Date });
      await advance(6000);

      expect(isDecided()).toBe(false);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    });
  });

  describe('decision', () => {
    test.each([
      ['no e-mail', ''],
      ['an invalid e-mail', 'buyer-without-domain'],
    ])('Given the Mercado Pago row is selected with %s, When the decision runs, Then Checkout Pro is shown without a metric', async (_name, email) => {
      const { runtime } = start({ checkout: { email } });
      await flush();

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(0);
    });

    test('Given a guest e-mail field without the billing id, When the decision runs, Then it reads the same field as the runtime', async () => {
      const { runtime } = start({ checkout: { emailId: 'guest_email' } });
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalled();
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(0);
    });

    test('Given a valid e-mail and stored methods, When the runtime renders them, Then the list replaces the Checkout Pro content', async () => {
      const { runtime } = await startEligible();
      const customBox = el(SELECTORS.customBox);
      const basicBox = el(SELECTORS.basicBox);

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith('150.00');
      expect(customBox.closest('li')).toBe(el(SELECTORS.basicRow));
      expect(customBox.classList).toContain(HOST);
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
      expect(customBox.querySelectorAll(SELECTORS.method)).toHaveLength(6);

      const accordion = customBox.querySelector(SELECTORS.accordion);
      expect(accordion.style.getPropertyValue('display')).toBe('none');
      expect(accordion.style.getPropertyPriority('display')).toBe('important');
      expect(accordion.classList).toContain('mp-fp-cho-pro-hidden');
      expect(customBox.querySelector('.mp-checkout-custom-load').classList).toContain('mp-display-none');

      const divider = customBox.querySelector(SELECTORS.divider);
      expect(divider.style.getPropertyValue('display')).toBe('none');
      expect(divider.style.getPropertyPriority('display')).toBe('important');

      expect(basicBox.style.display).toBe('none');
      expect(basicBox.classList).toContain(DECIDED);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_SHOWN', '6', METRIC_TARGET, METRIC_DETAILS);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(1);
    });

    test('Given the hosted list, When the runtime re-renders it (reset), Then the option, divider and selection are re-applied', async () => {
      const { runtime } = await startEligible();
      const customBox = el(SELECTORS.customBox);
      el(SELECTORS.other).click();

      // SavedCardsView.reset() removes every block (taking the option with it) before re-rendering.
      customBox.querySelectorAll('.mp-super-token-block, .mp-payment-methods-list-horizontal-row').forEach((node) => node.remove());
      runtime.trigger.loadSuperToken('150.00');
      await Promise.resolve();
      await Promise.resolve();

      const option = el(SELECTORS.other);
      expect(option).not.toBeNull();
      expect(option.closest(SELECTORS.otherBlock)).not.toBeNull();
      expect(option.classList).toContain(OTHER_SELECTED);
      expect(customBox.querySelector(SELECTORS.divider).style.getPropertyValue('display')).toBe('none');
      expect(customBox.querySelector(SELECTORS.accordion).style.getPropertyValue('display')).toBe('none');
      expect(placeOrder(el('form.checkout'))).toBe(true);
    });

    test('Given the runtime reset left the list empty for a moment, When it renders its own "You can also use" block, Then the block created meanwhile is removed and the option ends the runtime block', async () => {
      window.wc_mercadopago_supertoken_bundle_params = { mp_methods_title: 'You can also use' };
      const { runtime } = await startEligible();
      const customBox = el(SELECTORS.customBox);

      // SavedCardsView.reset() empties the list; the host observer runs before the re-render.
      customBox.querySelectorAll('.mp-super-token-block').forEach((node) => node.remove());
      await Promise.resolve();
      expect(customBox.querySelectorAll('[data-fp-cho-pro-block]')).toHaveLength(1);

      runtime.trigger.loadSuperToken('150.00');
      await Promise.resolve();
      await Promise.resolve();

      expect(customBox.querySelectorAll('[data-fp-cho-pro-block]')).toHaveLength(0);
      const blocks = customBox.querySelectorAll(SELECTORS.otherBlock);
      expect(blocks).toHaveLength(1);
      expect(blocks[0].lastElementChild).toBe(el(SELECTORS.other));
      delete window.wc_mercadopago_supertoken_bundle_params;
    });

    test('Given the initial e-mail check after a Fast Payments decision, When the e-mail and amount are unchanged, Then nothing is reloaded', async () => {
      const { runtime } = await startEligible();
      await advance(2000);

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(1);
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given the runtime finishes without stored methods, When the decision settles, Then Checkout Pro is shown as not eligible', async () => {
      const { runtime } = start({ runtime: createRuntime({ storedMethods: [] }) });
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalled();
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'not_eligible', METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given the runtime never appears, When its availability window ends, Then conventional Checkout Pro recovers', async () => {
      start({ withRuntime: false });
      await advance(14000);
      expect(isDecided()).toBe(false);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(0);
      await advance(1200);
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'runtime_unavailable', METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given the runtime composes after the SDK loads, When it appears within the budget, Then the list is shown', async () => {
      const runtime = createRuntime();
      start({ runtime, withRuntime: false });
      await advance(800);
      expect(el(SELECTORS.host)).toBeNull();

      installGlobals({ $, runtime });
      await advance(150);
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalled();
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
      expect(isDecided()).toBe(true);
    });

    test('Given the runtime is still fetching, When the stored methods arrive before the budget, Then they are rendered into the row', async () => {
      const runtime = createRuntime();
      runtime.state.renders = false;
      runtime.trigger.isFetchingPaymentMethods = true;
      start({ runtime });
      await advance(1000);
      expect(el(SELECTORS.host)).toBeNull();

      // Fetched while the section was being replaced: stored but not rendered yet.
      runtime.state.renders = true;
      runtime.state.stored = true;
      runtime.trigger.isFetchingPaymentMethods = false;
      await advance(150);

      expect(el(SELECTORS.customBox).classList).toContain(HOST);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(1);
    });

    test.each([
      [
        'the card gateway is not available',
        { checkout: { customBox: false } },
        'missing_custom_gateway',
        50,
      ],
      [
        'loadSuperToken throws',
        {
          runtime: (() => {
            const runtime = createRuntime();
            runtime.trigger.loadSuperToken.mockImplementation(() => { throw new Error('synthetic load failure'); });
            return runtime;
          })(),
        },
        'load_error',
        50,
      ],
      [
        'the runtime still holds another buyer session',
        { runtime: createRuntime({ emailUsed: 'other-buyer@example.test' }) },
        'stale_buyer',
        1500 + 3500 + 100,
      ],
    ])('Given %s, When the decision runs, Then Checkout Pro is shown with the cause', async (_name, options, cause, wait) => {
      start(options);
      await advance(wait);

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', cause, METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given a checkout update, When fees are pending, Then no query starts with the previous total', async () => {
      const { runtime } = await startEligible();
      runtime.trigger.loadSuperToken.mockClear();
      $(document.body).trigger('update_checkout');
      await advance(7000);
      expect(isDecided()).toBe(false);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      runtime.custom.cardForm.getAmount.mockReturnValue('90.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await flush();
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith('90.00');
      expect(isDecided()).toBe(true);
    });

    test('Given flaky runtime helpers and metrics, When the decision runs, Then the list is still shown', async () => {
      const runtime = createRuntime();
      runtime.custom.cardForm.getAmount.mockImplementation(() => { throw new Error('synthetic amount failure'); });
      start({ runtime });
      window.sendMetric.mockImplementation(() => { throw new Error('synthetic metrics failure'); });
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith(null);
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });
  });

  describe('"Other payment methods" option', () => {
    test('Given the list is shown, When the option is rendered, Then it is the last item of the "You can also use" block', async () => {
      await startEligible();
      const customBox = el(SELECTORS.customBox);
      const otherBlock = customBox.querySelector(SELECTORS.otherBlock);
      const option = customBox.querySelector(SELECTORS.other);

      expect(customBox.querySelectorAll(SELECTORS.other)).toHaveLength(1);
      expect(option.parentElement).toBe(otherBlock);
      expect(otherBlock.lastElementChild).toBe(option);
      expect(option.previousElementSibling.getAttribute('data-id')).toBe('synthetic-account-money');
      expect(customBox.querySelector(SELECTORS.savedCardsBlock).contains(option)).toBe(false);
    });

    test('Given the list is shown, When the option is rendered, Then it carries the localized title, description, icon and accessible name', async () => {
      await startEligible();
      const option = el(SELECTORS.other);

      const button = option.querySelector('button');
      expect(button.type).toBe('button');
      expect(button.getAttribute('aria-pressed')).toBe('false');
      expect(button.getAttribute('aria-label')).toBe(PARAMS.other_title);
      expect(option.querySelector('.mp-fp-cho-pro-other__title').textContent).toBe(PARAMS.other_title);
      expect(option.querySelector('.mp-fp-cho-pro-other__description').textContent).toBe(PARAMS.other_description);
      const icon = option.querySelector('.mp-fp-cho-pro-other__icon');
      expect(icon.getAttribute('aria-hidden')).toBe('true');
      expect(icon.querySelector('img').getAttribute('src')).toBe(PARAMS.mp_icon);
      expect(icon.querySelector('img').getAttribute('alt')).toBe('');
      expect(option.classList).not.toContain(OTHER_SELECTED);
    });

    test('Given no description is localized, When the option is rendered, Then the accessible name is the title only', async () => {
      await startEligible({ params: { other_title: PARAMS.other_title, mp_icon: PARAMS.mp_icon } });
      const option = el(SELECTORS.other);

      expect(option.querySelector('button').getAttribute('aria-label')).toBe(PARAMS.other_title);
      expect(option.querySelector('.mp-fp-cho-pro-other__description')).toBeNull();
    });

    test('Given no localized params at all, When the option is rendered, Then it still renders empty without breaking the list', async () => {
      await startEligible({ params: null });
      const option = el(SELECTORS.other);

      expect(option.querySelector('button').getAttribute('aria-label')).toBe('');
      expect(option.querySelector('.mp-fp-cho-pro-other__title').textContent).toBe('');
      expect(option.querySelector('img').getAttribute('src')).toBe('');
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given a buyer with saved cards only (no "You can also use" block), When the list is hosted, Then a block with the runtime title is created before the privacy footer', async () => {
      window.wc_mercadopago_supertoken_bundle_params = { mp_methods_title: 'You can also use' };
      await startEligible({ runtime: createRuntime({ blocks: false }) });
      const customBox = el(SELECTORS.customBox);
      const option = customBox.querySelector(SELECTORS.other);
      const block = option.closest(SELECTORS.otherBlock);
      const footer = customBox.querySelector(`:scope > ${SELECTORS.footer}`);

      expect(block).not.toBeNull();
      expect(block.hasAttribute('data-fp-cho-pro-block')).toBe(true);
      expect(block.querySelector('.mp-super-token-block__title').textContent).toBe('You can also use');
      expect(block.getAttribute('aria-label')).toBe('You can also use');
      expect(block.nextElementSibling).toBe(footer);
      expect(block.lastElementChild).toBe(option);
      expect(customBox.querySelector('.mp-wallet-button-container').contains(option)).toBe(false);

      // Unhost removes the created block together with the option.
      el(SELECTORS.customRadio).click();
      $(document.body).trigger('payment_method_selected');
      expect(customBox.querySelector('[data-fp-cho-pro-block]')).toBeNull();
      delete window.wc_mercadopago_supertoken_bundle_params;
    });

    test('Given neither the block nor a direct-child privacy footer, When the list is hosted, Then the created block (without a title) ends the list', async () => {
      await startEligible({ runtime: createRuntime({ blocks: false, footer: false }) });
      const customBox = el(SELECTORS.customBox);
      const block = customBox.querySelector('[data-fp-cho-pro-block]');

      // The card form template footer is nested, so it is not used as the anchor.
      expect(customBox.querySelector(SELECTORS.footer)).not.toBeNull();
      expect(customBox.lastElementChild).toBe(block);
      expect(block.querySelector('.mp-super-token-block__header')).toBeNull();
      expect(block.lastElementChild).toBe(customBox.querySelector(SELECTORS.other));
    });

    test('Given the option, When it is selected and then another method is chosen, Then the button and description expose their current state', async () => {
      await startEligible();
      const option = el(SELECTORS.other);
      const button = option.querySelector('button');
      const expand = option.querySelector('.mp-fp-cho-pro-other__expand');
      expect(button.getAttribute('aria-controls')).toBe(expand.id);
      expect(button.getAttribute('aria-expanded')).toBe('false');
      expect(expand.hasAttribute('inert')).toBe(true);
      option.click();
      expectOtherSelected(true);
      expect(button.getAttribute('aria-expanded')).toBe('true');
      expect(button.getAttribute('aria-describedby')).toBe(expand.id);
      expect(expand.getAttribute('aria-hidden')).toBe('false');
      expect(expand.hasAttribute('inert')).toBe(false);
      el(SELECTORS.host).querySelector(SELECTORS.method).click();
      expectOtherSelected(false);
      expect(button.getAttribute('aria-expanded')).toBe('false');
      expect(button.hasAttribute('aria-describedby')).toBe(false);
      expect(expand.getAttribute('aria-hidden')).toBe('true');
      expect(expand.hasAttribute('inert')).toBe(true);
    });

    test.each(['Enter', ' '])('Given "Other payment methods", When a saved method is chosen with the keyboard (%p), Then the order is paid with it', async (key) => {
      const { form, runtime } = await startEligible();
      // Stands in for WooCommerce's AJAX post of the authorized payment.
      $(form).on('submit', () => false);
      el(SELECTORS.other).click();

      // The runtime selects a row on Enter/Space keydown without a click.
      savedMethod().dispatchEvent(new KeyboardEvent('keydown', { key, code: key === ' ' ? 'Space' : 'Enter', bubbles: true }));

      expectOtherSelected(false);
      expect(placeOrder(form)).toBe(false);
      await settle();
      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(1);
    });

    test('Given another key on a saved method, When pressed, Then the choice does not change', async () => {
      await startEligible();
      el(SELECTORS.other).click();
      savedMethod().dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', code: 'Tab', bubbles: true }));

      expectOtherSelected(true);
    });

    test('Given the list is shown, When the buyer clicks the option, Then Checkout Pro is selected and the list stays visible', async () => {
      const { runtime } = await startEligible();
      const customBox = el(SELECTORS.customBox);
      const basicBox = el(SELECTORS.basicBox);

      el(SELECTORS.other).click();

      expect(runtime.methods.deselectAllPaymentMethods).toHaveBeenCalled();
      expect(runtime.methods.hideAllPaymentMethodDetails).toHaveBeenCalled();
      expect(runtime.methods.unmountActiveSecurityCodeInstance).toHaveBeenCalled();
      expect(runtime.methods.clearActivePaymentMethod).toHaveBeenCalled();
      expectOtherSelected(true);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
      expect(customBox.classList).toContain(HOST);
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
      expect(customBox.querySelectorAll(SELECTORS.method)).toHaveLength(6);
      expect(basicBox.style.display).toBe('none');
      expect(window.sendMetric).toHaveBeenCalledWith(OTHER_METRIC, 'true', METRIC_TARGET, METRIC_DETAILS);
    });

    test.each([
      ['Enter', { key: 'Enter' }, true],
      ['Space', { code: 'Space', key: ' ' }, true],
      ['Tab', { key: 'Tab' }, false],
    ])('Given the option is focused, When %s is pressed, Then it is selected only for activation keys', async (_name, init, selects) => {
      await startEligible();
      const event = new KeyboardEvent('keydown', { ...init, bubbles: true, cancelable: true });
      el(SELECTORS.other).dispatchEvent(event);

      expect(event.defaultPrevented).toBe(selects);
      expectOtherSelected(selects);
      expect(metricCalls(OTHER_METRIC)).toHaveLength(selects ? 1 : 0);
    });

    test('Given the option is selected, When the buyer clicks a saved method, Then the option is deselected', async () => {
      const { runtime } = await startEligible();
      el(SELECTORS.other).click();

      savedMethod('synthetic-account-money').click();

      expectOtherSelected(false);
      expect(runtime.state.active).toEqual(expect.objectContaining({ id: 'synthetic-account-money', type: 'account_money' }));
    });

    test('Given the buyer goes back and forth, When the option is picked again, Then the metric is sent once per transition', async () => {
      await startEligible();

      el(SELECTORS.other).click();
      el(SELECTORS.other).click();
      expect(metricCalls(OTHER_METRIC)).toHaveLength(1);

      savedMethod().click();
      el(SELECTORS.other).click();
      expect(metricCalls(OTHER_METRIC)).toHaveLength(2);
      expectOtherSelected(true);
    });

    test('Given deselecting the runtime methods fails, When the option is clicked, Then it is still selected and the error is measured', async () => {
      const runtime = createRuntime();
      runtime.methods.deselectAllPaymentMethods.mockImplementation(() => { throw new Error('synthetic deselect failure'); });
      await startEligible({ runtime });
      el(SELECTORS.other).click();

      expectOtherSelected(true);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_DESELECT_ERROR', 'Error', METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given motion is allowed, When the list is hosted, Then it enters from the initial state like the card row', async () => {
      start({ reducedMotion: false });
      // The decision runs on 0ms timers; the two entry frames come after it.
      await advance(5);
      const customBox = el(SELECTORS.customBox);
      expect(customBox.classList).toContain(HOST);
      expect(customBox.classList).toContain('mp-initial-state');

      await advance(100);
      expect(customBox.classList).not.toContain('mp-initial-state');
      expect(customBox.classList).not.toContain('mp-fp-cho-pro-no-transition');
    });
  });

  describe('place order', () => {
    function chooseSavedMethod() {
      el(`${SELECTORS.host} ${SELECTORS.method}`).click();
    }

    // Stands in for WooCommerce: a form submit runs the gateway's place order handler again and,
    // when it lets the submit through, posts the form as it is now.
    function recordPosts(form) {
      const posts = [];
      $(form).on('submit', () => {
        if (placeOrder(form) !== false) {
          posts.push({
            basic: el(SELECTORS.basicRadio).checked,
            custom: el(SELECTORS.customRadio).checked,
            origin: originMarker()?.value ?? null,
            originInHost: !!el(SELECTORS.host)?.contains(originMarker()),
          });
        }
        return false;
      });
      return posts;
    }

    test('Given a saved method chosen in the row, When the order is placed, Then it is authorized by the card finalizer and posted with this row and the origin marker', async () => {
      const { form, runtime } = await startEligible();
      const click = jest.fn();
      window.mpSuperTokenMetrics = { registerClickOnPlaceOrderButton: click };
      const posts = recordPosts(form);
      chooseSavedMethod();

      expect(placeOrder(form)).toBe(false);
      // A second click while the authorization runs.
      expect(placeOrder(form)).toBe(false);
      await settle();

      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(1);
      expect(runtime.finalizeClassic.mock.calls[0][0]).toEqual(expect.objectContaining({ paymentMethods: runtime.methods }));
      // The card row's validation ran first, then the runtime authorized the chosen method's token.
      expect(runtime.custom.eventHandler.validateCheckoutThenContinue).toHaveBeenCalledTimes(1);
      expect(runtime.authenticator.authorizePayment).toHaveBeenCalledWith('synthetic-pseudotoken-card-1');
      expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-1');
      // Once for the validation, once for the authorization (same as the card row).
      expect(runtime.custom.eventHandler.showCheckoutClassicLoader).toHaveBeenCalledTimes(2);
      // The order keeps this row (and its discount/commission); the server delegates on the marker.
      expect(posts).toEqual([{ basic: true, custom: false, origin: 'cho_pro', originInHost: true }]);
      expect(click).toHaveBeenCalledTimes(1);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toEqual([['MP_CHO_PRO_FAST_PAYMENTS_HANDOFF', 'classic', METRIC_TARGET, METRIC_DETAILS]]);

      $(document.body).trigger('checkout_error');
      expect(originMarker()).toBeNull();
      expect(el(SELECTORS.basicRadio).checked).toBe(true);

      // After the error the buyer can retry.
      expect(placeOrder(form)).toBe(false);
      await settle();
      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(2);
      expect(posts).toHaveLength(2);
      expect(click).toHaveBeenCalledTimes(2);
      delete window.mpSuperTokenMetrics;
    });

    test('Given the finalizer does not authorize the method, When it ends, Then nothing is posted, the loader is removed and the buyer can place the order again', async () => {
      const { form, runtime } = await startEligible();
      const posts = recordPosts(form);
      // The finalizer's installment check fails (it shows its own error).
      runtime.methods.validateInstallmentSelection.mockReturnValueOnce(false);
      chooseSavedMethod();

      expect(placeOrder(form)).toBe(false);
      await settle();

      expect(posts).toEqual([]);
      expect(originMarker()).toBeNull();
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toHaveLength(0);

      expect(placeOrder(form)).toBe(false);
      await settle();
      expect(posts).toHaveLength(1);
    });

    test('Given the finalizer throws, When it ends, Then nothing is posted and the failure is measured', async () => {
      const { form, runtime } = await startEligible();
      const posts = recordPosts(form);
      runtime.finalizeClassic.mockImplementationOnce(() => { throw new Error('synthetic finalize failure'); });
      chooseSavedMethod();

      expect(placeOrder(form)).toBe(false);
      await settle();

      expect(posts).toEqual([]);
      expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_FINALIZE_ERROR', 'Error', METRIC_TARGET, METRIC_DETAILS);
      expect(el('ul.woocommerce-error').textContent).toBe(DEFAULT_ERROR_MESSAGE);
    });

    describe('binding to the attempt (PR #1517 review)', () => {
      test.each(['changed-buyer@example.test', '', 'invalid-email'])('Given an authorization in progress, When the e-mail changes to %s without an event, Then the old attempt is dropped and a fresh attempt can pay', async (email) => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();

        el('#billing_email').value = email;
        runtime.state.resolveAuthorization();
        await settle();

        expect(posts).toEqual([]);
        expect(originMarker()).toBeNull();
        expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
        expect(runtime.custom.eventHandler.handleIncompletePayment).not.toHaveBeenCalled();
        expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();
        expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toHaveLength(0);

        el('#billing_email').value = 'buyer@example.test';
        runtime.state.authorization = 'authorize';
        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(posts).toHaveLength(1);
        expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(2);
      });

      test('Given an authorization in progress, When only surrounding e-mail spaces change, Then the same attempt still pays', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();

        el('#billing_email').value = '  buyer@example.test  ';
        runtime.state.resolveAuthorization();
        await settle();

        expect(posts).toHaveLength(1);
        expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);
      });

      const errorNotice = () => el('ul.woocommerce-error');

      test('Given card A was authorized and its checkout failed, When card B is placed and the simplified authentication expired, Then B is not posted with the proof of A', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();
        expect(posts).toHaveLength(1);
        expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-1');

        $(document.body).trigger('checkout_error');
        savedMethod('synthetic-card-2').click();
        runtime.state.authorization = 'expired';
        expect(placeOrder(form)).toBe(false);
        await settle();

        expect(runtime.authenticator.authorizePayment).toHaveBeenLastCalledWith('synthetic-pseudotoken-card-2');
        expect(posts).toHaveLength(1);
        expect(el(PROOF_SELECTOR).value).toBe('');
        expect(originMarker()).toBeNull();
        // Same outcome as the card row's incomplete payment: an error, no post, the buyer may retry.
        expect(runtime.custom.eventHandler.handleIncompletePayment).toHaveBeenCalledTimes(1);
        expect(errorNotice().textContent).toBe(DEFAULT_ERROR_MESSAGE);
        expect(runtime.authenticator.setSuperTokenValidation).toHaveBeenLastCalledWith(false);
        // A new Super Token session with the selection kept, as the server rejection used to trigger.
        expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(true);
        expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toHaveLength(1);

        runtime.state.authorization = 'authorize';
        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(posts).toHaveLength(2);
        expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-2');
      });

      test('Given an earlier proof is still in the form, When the authorization ends without a new one, Then nothing is posted', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        savedMethod('synthetic-card-2').click();
        el(PROOF_SELECTOR).value = 'synthetic-pseudotoken-card-1';
        runtime.state.authorization = 'expired';

        expect(placeOrder(form)).toBe(false);
        await settle();

        expect(posts).toEqual([]);
        expect(el(PROOF_SELECTOR).value).toBe('');
        expect(runtime.custom.eventHandler.handleIncompletePayment).toHaveBeenCalledTimes(1);
      });

      test('Given the authorization of card A is still running, When the buyer picks card B, Then the late completion of A is dropped and B is authorized on the next submit', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();

        savedMethod('synthetic-card-2').click();
        runtime.state.resolveAuthorization();
        await settle();

        expect(posts).toEqual([]);
        expect(runtime.custom.eventHandler.handleIncompletePayment).not.toHaveBeenCalled();
        expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();

        runtime.state.authorization = 'authorize';
        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(runtime.authenticator.authorizePayment).toHaveBeenLastCalledWith('synthetic-pseudotoken-card-2');
        expect(posts).toHaveLength(1);
        expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-2');
      });

      test('Given the installments change while the authorization runs, When it completes, Then the attempt is not posted', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();

        el('input[name="mercadopago_custom[installments]"]').value = '6';
        runtime.state.resolveAuthorization();
        await settle();

        expect(posts).toEqual([]);
        expect(originMarker()).toBeNull();
      });

      test('Given a checkout_error while the authorization runs, When a new attempt starts and the old one completes, Then only the new attempt is posted', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();
        const completeFirst = runtime.state.resolveAuthorization;

        $(document.body).trigger('checkout_error');
        placeOrder(form);
        await settle();

        completeFirst();
        await settle();
        expect(posts).toEqual([]);

        // The new attempt called the SDK only once the first authorization ended.
        runtime.state.resolveAuthorization();
        await settle();
        expect(posts).toHaveLength(1);
      });
    });

    describe('authorized post and concurrent attempts (PR #1517 independent review)', () => {
      test('Given another place order handler stops the authorized post, When the buyer picks another card and places the order, Then that card is authorized again and nothing stays armed', async () => {
        const { form, runtime } = await startEligible();
        const posts = [];
        let blocked = true;
        // Stands in for WooCommerce with a captcha/terms handler that stops the first post before ours.
        $(form).on('submit', () => {
          if (blocked) return false;
          if (placeOrder(form) !== false) posts.push({ proof: el(PROOF_SELECTOR).value, origin: originMarker()?.value ?? null });
          return false;
        });
        savedMethod('synthetic-card-1').click();

        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(posts).toEqual([]);
        expect(originMarker()).toBeNull();
        expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();

        blocked = false;
        savedMethod('synthetic-card-2').click();
        expect(placeOrder(form)).toBe(false);
        await settle();

        expect(runtime.authenticator.authorizePayment).toHaveBeenLastCalledWith('synthetic-pseudotoken-card-2');
        expect(posts).toEqual([{ proof: 'synthetic-pseudotoken-card-2', origin: 'cho_pro' }]);
      });

      test('Given a checkout_error while card A authorizes, When a new attempt starts and A writes its proof late, Then the new attempt waits for A and is not posted with that proof', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        runtime.state.authorization = 'pending';
        savedMethod('synthetic-card-1').click();
        placeOrder(form);
        await settle();
        const completeFirst = runtime.state.resolveAuthorization;

        $(document.body).trigger('checkout_error');
        placeOrder(form);
        await settle();
        // The new attempt waits: the SDK is called once until the first authorization ends.
        expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);

        completeFirst();
        await settle();
        expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(2);
        // The second SDK call ends without a proof (expired simplified authentication).
        runtime.state.resolveAuthorization({ proof: false });
        await settle();

        expect(posts).toEqual([]);
        expect(el(PROOF_SELECTOR).value).toBe('');
        expect(runtime.custom.eventHandler.handleIncompletePayment).toHaveBeenCalledTimes(1);
      });
    });

    describe('captcha of the checkout form (PR #1517 review)', () => {
      // Invariant: a single-use captcha token never reaches the pre-validation (it runs
      // woocommerce_checkout_process, where captcha plugins consume it) and always reaches every real
      // submit, of any payment method. WooCommerce posts the checkout with $form.serialize().
      const CAPTCHA_FIELD = `g-recaptcha-response=${CAPTCHA_TOKEN}`;
      const validationBodies = () => window.fetch.mock.calls
        .filter(([url]) => url === VALIDATION_ENDPOINT)
        .map(([, init]) => init.body);

      /** Stands in for WooCommerce: a submit runs the place order handlers, then posts the form. */
      function recordRealSubmits(form) {
        const submits = [];
        $(form).on('submit', () => {
          if (placeOrder(form) !== false) submits.push($(form).serialize());
          return false;
        });
        return submits;
      }

      async function submitCheckout(form) {
        $(form).trigger('submit');
        await settle();
      }

      test('Given a saved method, When the order is placed, Then the pre-validation omits the captcha and the authorized post keeps it', async () => {
        const { form } = await startEligible({ checkout: { captcha: true } });
        const submits = recordRealSubmits(form);
        savedMethod('synthetic-card-1').click();

        await submitCheckout(form);

        expect(validationBodies()).toHaveLength(1);
        expect(validationBodies()[0]).not.toContain('g-recaptcha-response');
        expect(validationBodies()[0]).toContain('billing_email=buyer%40example.test');
        expect(submits).toHaveLength(1);
        expect(submits[0]).toContain(CAPTCHA_FIELD);
      });

      test('Given the pre-validation blocked a saved method, When the buyer fixes it and places the order with "Other payment methods", Then that post keeps the captcha', async () => {
        const { form } = await startEligible({ checkout: { captcha: true } });
        const submits = recordRealSubmits(form);
        installValidation({ action: 'BLOCK', errors: [{ field: 'billing_postcode', code: 'required', message: 'Synthetic postcode error' }] });
        savedMethod('synthetic-card-1').click();
        await submitCheckout(form);
        expect(submits).toEqual([]);

        installValidation();
        el(SELECTORS.other).click();
        await submitCheckout(form);

        expect(submits).toHaveLength(1);
        expect(submits[0]).toContain(CAPTCHA_FIELD);
      });

      test('Given the runtime reached the code that installs its captcha spy (card row submit, e-mail reset), When any real submit follows, Then it keeps the captcha', async () => {
        const { form, runtime } = await startEligible({ checkout: { captcha: true } });
        const submits = recordRealSubmits(form);

        runtime.methods.hideSuperTokenError();
        el(SELECTORS.other).click();
        await submitCheckout(form);

        expect(submits).toHaveLength(1);
        expect(submits[0]).toContain(CAPTCHA_FIELD);
        expect($.fn.serialize.toString()).not.toContain('captchaFields');
      });

      // A previous fix restricted the runtime spy to the selected card gateway, so on a page
      // without the marker it no longer strips the captcha from the Mercado Pago row's real submit.
      test('Given a jQuery without the marker (an older plugin version), When the runtime installs its spy with the Mercado Pago row selected, Then a real submit keeps the captcha', async () => {
        const { form, runtime } = await startEligible({ checkout: { captcha: true } });
        const olderPage = loadJQuery();
        window.jQuery = olderPage;

        runtime.methods.hideSuperTokenError();

        expect(olderPage(form).serialize()).toContain('g-recaptcha-response');
        window.jQuery = $;
      });

      // Every sequence of three buyer actions followed by a submit: the invariant holds at each
      // pre-validation and at each real submit, whatever the order.
      const ACTIONS = ['saved', 'other', 'block', 'submit', 'error', 'spy'];
      const SEQUENCES = ACTIONS.flatMap((a) => ACTIONS.flatMap((b) => ACTIONS.map((c) => [a, b, c, 'submit'])));

      test.each(SEQUENCES.map((sequence) => [sequence.join(' > '), sequence]))('sequence %s keeps the captcha out of the pre-validation and in every real submit', async (_name, sequence) => {
        const { form, runtime } = await startEligible({ checkout: { captcha: true } });
        const submits = recordRealSubmits(form);
        let blockNext = false;

        for (const action of sequence) {
          if (action === 'saved') savedMethod('synthetic-card-1').click();
          if (action === 'other') el(SELECTORS.other).click();
          if (action === 'block') blockNext = true;
          if (action === 'error') $(document.body).trigger('checkout_error');
          if (action === 'spy') runtime.methods.hideSuperTokenError();
          if (action === 'submit') {
            // Only the resolver's verdict changes, so every pre-validation request stays recorded.
            window.mpResolveCheckoutValidation.mockReturnValue(blockNext
              ? { action: 'BLOCK', errors: [{ field: 'billing_postcode', code: 'required', message: 'Synthetic postcode error' }] }
              : { action: 'PROCEED' });
            blockNext = false;
            await submitCheckout(form);
          }
        }

        validationBodies().forEach((body) => expect(body).not.toContain('g-recaptcha-response'));
        submits.forEach((submit) => expect(submit).toContain(CAPTCHA_FIELD));
        // A sequence without a selection now stays local and asks the buyer to choose.
        if (submits.length + validationBodies().length === 0) {
          expect(el('ul.woocommerce-error').textContent).toBe('Select a payment method to complete your purchase.');
          expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
        }
      });
    });

    describe('checkout validation before the authorization (PR #1517 review)', () => {
      test.each(['changed-buyer@example.test', '', 'invalid-email'])('Given a checkout pre-validation in progress, When the e-mail changes to %s without an event, Then its response cannot authorize or post', async (email) => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'buyer@example.test' };
        let resolveValidation;
        window.fetch.mockImplementationOnce(() => new Promise((resolve) => { resolveValidation = resolve; }));
        savedMethod('synthetic-card-1').click();
        expect(placeOrder(form)).toBe(false);

        el('#billing_email').value = email;
        resolveValidation({ json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }) });
        await settle();

        expect(runtime.finalizeClassic).not.toHaveBeenCalled();
        expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
        expect(posts).toEqual([]);
        expect(originMarker()).toBeNull();
        expect(runtime.custom.eventHandler.isValidating).toBe(false);
        expect(runtime.custom.eventHandler.hideCheckoutClassicLoader).toHaveBeenCalled();

        el('#billing_email').value = 'buyer@example.test';
        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(posts).toHaveLength(1);
      });

      test('Given invalid checkout fields, When the order is placed with a saved method, Then the errors show and nothing is authorized', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        installValidation({ action: 'BLOCK', errors: [{ field: 'billing_postcode', code: 'required', message: 'Synthetic postcode error' }] });
        savedMethod('synthetic-card-1').click();

        expect(placeOrder(form)).toBe(false);
        await settle();

        expect(window.fetch).toHaveBeenCalledWith(VALIDATION_ENDPOINT, expect.objectContaining({ method: 'POST' }));
        expect(el('ul.woocommerce-error').textContent).toBe('Synthetic postcode error');
        expect(runtime.finalizeClassic).not.toHaveBeenCalled();
        expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
        expect(posts).toEqual([]);

        // Fixed fields: the next submit validates again and pays.
        installValidation();
        expect(placeOrder(form)).toBe(false);
        await settle();
        expect(runtime.finalizeClassic).toHaveBeenCalledTimes(1);
        expect(posts).toHaveLength(1);
      });

      test('Given the validation is running, When the order is placed again, Then that validation goes on and the method is authorized once', async () => {
        const { form, runtime } = await startEligible();
        const posts = recordPosts(form);
        savedMethod('synthetic-card-1').click();

        expect(placeOrder(form)).toBe(false);
        expect(runtime.custom.eventHandler.isValidating).toBe(true);
        expect(placeOrder(form)).toBe(false);
        await settle();

        expect(window.fetch).toHaveBeenCalledTimes(1);
        expect(runtime.finalizeClassic).toHaveBeenCalledTimes(1);
        expect(posts).toHaveLength(1);
      });

      test('Given the buyer picks "Other payment methods" during the validation, When it passes, Then the saved method is not authorized', async () => {
        const { form, runtime } = await startEligible();
        savedMethod('synthetic-card-1').click();
        placeOrder(form);

        el(SELECTORS.other).click();
        await settle();

        expect(runtime.finalizeClassic).not.toHaveBeenCalled();
        expect(placeOrder(form)).toBe(true);
      });

      test('Given the card row handler is not published, When the order is placed with a saved method, Then it stays on the checkout', async () => {
        const { form, runtime } = await startEligible();
        delete runtime.custom.eventHandler;
        delete window.mpEventHandler;
        savedMethod('synthetic-card-1').click();

        expect(placeOrder(form)).toBe(false);
        expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      });
    });

    test('Given a posted payment that ended without checkout_error (e.g. 3DS closed), When the order is placed again, Then a new authorization runs', async () => {
      const { form, runtime } = await startEligible();
      const posts = recordPosts(form);
      chooseSavedMethod();
      placeOrder(form);
      await settle();
      expect(posts).toHaveLength(1);

      expect(placeOrder(form)).toBe(false);
      await settle();
      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(2);
      expect(posts).toHaveLength(2);
    });

    test('Given a posted payment, When the section is re-rendered with a new amount, Then a new decision runs with that amount', async () => {
      const { form, runtime } = await startEligible();
      recordPosts(form);
      chooseSavedMethod();
      placeOrder(form);
      await settle();

      runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenLastCalledWith('300.00');
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given an authorization in progress, When the buyer picks "Other payment methods", Then the saved method is not posted and the order redirects', async () => {
      const { form, runtime } = await startEligible();
      const posts = recordPosts(form);
      runtime.state.authorization = 'pending';
      chooseSavedMethod();
      placeOrder(form);
      await settle();

      el(SELECTORS.other).click();
      runtime.state.resolveAuthorization();
      await settle();

      expect(posts).toEqual([]);
      expect(originMarker()).toBeNull();
      expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();
      expect(placeOrder(form)).toBe(true);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', 'checkout_pro', METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given the runtime publishes no Classic finalizer, When the order is placed with a saved method, Then it stays on the checkout', async () => {
      const { form } = await startEligible();
      delete window.mpSuperTokenFinalizeClassic;
      chooseSavedMethod();

      expect(placeOrder(form)).toBe(false);
      expect(el('ul.woocommerce-error').textContent).toBe(DEFAULT_ERROR_MESSAGE);
      expect(originMarker()).toBeNull();
      el(SELECTORS.other).click();
      expect(placeOrder(form)).toBe(true);
    });

    test('Given the list without an explicit choice, When the order is placed, Then it asks for a selection without posting', async () => {
      const { form, runtime } = await startEligible();

      expect(placeOrder(form)).toBe(false);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
      expect(el('ul.woocommerce-error').textContent).toBe('Select a payment method to complete your purchase.');
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT')).toHaveLength(0);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();

      // A new, explicit choice recovers from the error without carrying a stale proof.
      el(SELECTORS.other).click();
      expect(placeOrder(form)).toBe(true);
      expect(runtime.methods.hideSuperTokenError).toHaveBeenCalledTimes(2);
      expect(originMarker()).toBeNull();
    });

    test.each(['selection', 'unavailable', 'loading'])('Given missing runtime message configuration for %s, When submission is blocked, Then the row fallback message is visible and recovery remains usable', async (reason) => {
      const { form, runtime } = await startEligible();
      delete window.wc_mercadopago_custom_checkout_params;
      delete window.wc_mercadopago_supertoken_bundle_params;
      if (reason === 'unavailable') {
        chooseSavedMethod();
        delete window.mpSuperTokenFinalizeClassic;
      }
      if (reason === 'loading') {
        delete window.mpSuperTokenTriggerHandler;
        replacePaymentSection();
        $(document.body).trigger('updated_checkout');
      }

      expect(placeOrder(form)).toBe(false);
      expect(el('ul.woocommerce-error').textContent).toBe(PARAMS.default_error_message);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
      // Every refused submit is counted with its reason; nothing was hidden, so nothing restored.
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED')).toEqual([
        ['MP_CHO_PRO_FAST_PAYMENTS_SUBMIT_BLOCKED', reason, METRIC_TARGET, METRIC_DETAILS],
      ]);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toHaveLength(0);

      if (reason === 'loading') await advance(15100);
      else el(SELECTORS.other).click();
      expect(placeOrder(form)).toBe(true);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
    });

    test('Given "Other payment methods" is selected, When the order is placed, Then the regular Checkout Pro redirect proceeds', async () => {
      const { form } = await startEligible();
      el(SELECTORS.other).click();

      expect(placeOrder(form)).toBe(true);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', 'checkout_pro', METRIC_TARGET, METRIC_DETAILS);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toHaveLength(0);
    });

    test('Given "Other payment methods" was selected first, When the buyer then picks a saved method and places the order, Then the saved method is paid', async () => {
      const { form } = await startEligible();
      const posts = recordPosts(form);
      el(SELECTORS.other).click();
      chooseSavedMethod();

      expect(placeOrder(form)).toBe(false);
      await settle();
      expect(posts).toEqual([{ basic: true, custom: false, origin: 'cho_pro', originInHost: true }]);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF')).toHaveLength(1);
    });

    test('Given Other was explicitly selected, When a fee update changes the total, Then the choice stays selected', async () => {
      const { form, runtime } = await startEligible();
      el(SELECTORS.other).click();
      $(document.body).trigger('update_checkout');
      runtime.custom.cardForm.getAmount.mockReturnValue('90.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await flush();
      expectOtherSelected(true);
      expect(placeOrder(form)).toBe(true);
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
    });

    test('Given a row click whose active runtime method is the new card, When the order is placed, Then it is not handed off', async () => {
      const { form, runtime } = await startEligible();
      chooseSavedMethod();
      runtime.state.active = { id: 'new_card' };

      expect(placeOrder(form)).toBe(false);
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
    });

    test('Given clicks outside the hosted list or on a block header, When the order is placed, Then no saved method counts as chosen', async () => {
      const { form, runtime } = await startEligible();
      runtime.state.active = { id: 'synthetic-card-1' };
      el('#billing_email').click();
      el(`${SELECTORS.host} ${SELECTORS.otherBlock} ${SELECTORS.blockHeader}`).click();

      expect(placeOrder(form)).toBe(false);
      expect(el('ul.woocommerce-error').textContent).toBe('Select a payment method to complete your purchase.');
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT')).toHaveLength(0);
    });

    test('Given a click on the option icon, When the order is placed, Then it counts as "Other payment methods", not as a saved method', async () => {
      const { form } = await startEligible();
      el(SELECTORS.other).querySelector('img').click();

      expectOtherSelected(true);
      expect(placeOrder(form)).toBe(true);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', 'checkout_pro', METRIC_TARGET, METRIC_DETAILS);
    });
  });

  describe('lifecycle', () => {
    test('Given the list is hosted, When another payment method is selected, Then the list goes back to the card row', async () => {
      await startEligible();
      selectGateway(SELECTORS.customRadio);
      const customBox = el(SELECTORS.customBox);
      const accordion = customBox.querySelector(SELECTORS.accordion);

      expect(customBox.closest('li')).toBe(el(SELECTORS.customRow));
      expect(customBox.classList).not.toContain(HOST);
      expect(customBox.querySelector(SELECTORS.other)).toBeNull();
      expect(el(SELECTORS.other)).toBeNull();
      expect(customBox.querySelector(SELECTORS.divider).style.getPropertyValue('display')).toBe('');
      expect(accordion.style.getPropertyValue('display')).toBe('');
      expect(accordion.classList).not.toContain('mp-fp-cho-pro-hidden');
      expect(customBox.querySelector('.mp-checkout-custom-load').classList).not.toContain('mp-display-none');
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
    });

    test('Given the card row had already hidden its form loader, When the hosted list goes back to the card row, Then that loader stays hidden', async () => {
      start();
      // The card row loaded its saved methods first and hid its own form loader.
      el(SELECTORS.customBox).querySelector('.mp-checkout-custom-load').classList.add('mp-display-none');
      await flush();
      const customBox = el(SELECTORS.customBox);
      expect(customBox.classList).toContain(HOST);

      selectGateway(SELECTORS.customRadio);

      expect(customBox.closest('li')).toBe(el(SELECTORS.customRow));
      expect(customBox.classList).not.toContain(HOST);
      expect(customBox.querySelector('.mp-checkout-custom-load').classList).toContain('mp-display-none');
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
    });

    test('Given the row decided, When its stylesheet is missing, Then the row loader is hidden by attribute and shown again only while a new decision loads', async () => {
      await startEligible();
      const loader = el(SELECTORS.basicBox).querySelector('.mp-fp-cho-pro-loader');
      expect(loader.hidden).toBe(true);

      selectGateway(SELECTORS.customRadio);
      selectGateway(SELECTORS.basicRadio);
      expect(el(SELECTORS.basicBox).classList).toContain('mp-fp-cho-pro-loading');
      expect(loader.hidden).toBe(false);

      await flush();
      expect(el(SELECTORS.basicBox).classList).not.toContain('mp-fp-cho-pro-loading');
      expect(loader.hidden).toBe(true);
    });

    test('Given the list is hosted, When WooCommerce slides the payment boxes while switching to the card row, Then the list stays visible in the card row', async () => {
      await startEligible();
      const customBox = el(SELECTORS.customBox);

      // WooCommerce (checkout.js payment_method_selected): slide up the open boxes, which still
      // include the hosted card box, then announce the new method.
      el(SELECTORS.customRadio).checked = true;
      $('div.payment_box').slideUp(230);
      $(document.body).trigger('payment_method_selected');
      await advance(500);

      expect(customBox.closest('li')).toBe(el(SELECTORS.customRow));
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
    });

    test('Given the list went back to the card row, When a script shows the Checkout Pro box, Then nothing is restored any more', async () => {
      await startEligible();
      selectGateway(SELECTORS.customRadio);
      await flush();

      $(el(SELECTORS.basicBox)).show();
      $(el(SELECTORS.customBox)).hide();
      await drain();

      expect(el(SELECTORS.customBox).closest('li')).toBe(el(SELECTORS.customRow));
      expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toHaveLength(0);
    });

    test('Given updated_checkout re-hosted the list in a new section, When a script shows the new Checkout Pro box, Then the new list is shown again', async () => {
      await startEligible();
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      const basicBox = el(SELECTORS.basicBox);
      const customBox = el(SELECTORS.customBox);
      expect(customBox.classList).toContain(HOST);

      $(basicBox).show();
      await drain();

      expect(basicBox.style.display).toBe('none');
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
      expect(customBox.style.getPropertyPriority('display')).toBe('important');
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED')).toEqual([
        ['MP_CHO_PRO_FAST_PAYMENTS_HOST_RESTORED', 'reselect', METRIC_TARGET, METRIC_DETAILS],
      ]);
    });

    test('Given the buyer went to the card row and back, When the Mercado Pago row is selected again, Then a new decision hosts the list again', async () => {
      const { runtime } = await startEligible();
      selectGateway(SELECTORS.customRadio);
      selectGateway(SELECTORS.basicRadio);
      expect(isDecided()).toBe(false);
      await flush();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(2);
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(2);
    });

    test('Given a Fast Payments decision, When updated_checkout replaces the section with the same e-mail and amount, Then it is re-applied synchronously', async () => {
      const { runtime } = await startEligible();
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');

      const customBox = el(SELECTORS.customBox);
      expect(customBox.closest('li')).toBe(el(SELECTORS.basicRow));
      expect(customBox.classList).toContain(HOST);
      expect(customBox.querySelectorAll(SELECTORS.other)).toHaveLength(1);
      expect(customBox.querySelector(SELECTORS.otherBlock).lastElementChild).toBe(el(SELECTORS.other));
      expect(customBox.querySelector(SELECTORS.divider).style.getPropertyValue('display')).toBe('none');
      expectOtherSelected(false);
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.basicBox).style.display).toBe('none');
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(2);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(1);
    });

    test('Given "Other payment methods" is selected, When updated_checkout replaces the section, Then the option is selected again in the new list', async () => {
      const { form } = await startEligible();
      el(SELECTORS.other).click();
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');

      const customBox = el(SELECTORS.customBox);
      expect(customBox.classList).toContain(HOST);
      expect(customBox.style.getPropertyValue('display')).toBe('flex');
      expect(el(SELECTORS.basicBox).style.display).toBe('none');
      expect(customBox.querySelector(SELECTORS.other)).toBe(el(SELECTORS.other));
      expectOtherSelected(true);
      expect(metricCalls(OTHER_METRIC)).toHaveLength(1);
      expect(placeOrder(form)).toBe(true);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_REDIRECT', 'checkout_pro', METRIC_TARGET, METRIC_DETAILS);
    });

    test('Given a Checkout Pro decision, When updated_checkout replaces the section, Then it is re-applied without asking the runtime', async () => {
      const { runtime } = start({ runtime: createRuntime({ storedMethods: [] }) });
      await flush();
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');

      expect(isDecided()).toBe(true);
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(1);
    });

    test('Given a Fast Payments decision, When updated_checkout brings a new amount, Then a new decision starts with the new amount', async () => {
      const { runtime } = await startEligible();
      runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      expect(isDecided()).toBe(false);

      await flush();
      expect(runtime.trigger.loadSuperToken).toHaveBeenLastCalledWith('300.00');
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given a Fast Payments decision, When updated_checkout runs without the runtime, Then a new decision starts', async () => {
      await startEligible();
      delete window.mpSuperTokenTriggerHandler;
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');

      expect(isDecided()).toBe(false);
      expect(el(SELECTORS.host)).toBeNull();
    });

    test('Given no e-mail at first, When the buyer types a valid e-mail, Then the list is shown after the debounce', async () => {
      const { runtime } = start({ checkout: { email: '' } });
      // Past the initial e-mail check (1.5s): only the debounced listener can react now.
      await advance(2000);
      expect(isDecided()).toBe(true);

      typeEmail('buyer@example.test');
      // advance() adds a few 1ms steps for the bundle promises: stop clearly before the 3s debounce.
      await advance(2990);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();

      await advance(10);
      await flush();
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given the list is hosted, When the e-mail becomes invalid, Then the list goes back hidden to the card row and Checkout Pro is shown', async () => {
      await startEligible();
      typeEmail('not-an-email');
      await advance(3000);
      await flush();

      const customBox = el(SELECTORS.customBox);
      expect(customBox.closest('li')).toBe(el(SELECTORS.customRow));
      expect(customBox.style.display).toBe('none');
      expect(customBox.querySelector(SELECTORS.other)).toBeNull();
      expect(customBox.querySelector(SELECTORS.divider).style.getPropertyValue('display')).toBe('');
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
    });
  });

  describe.each([
    ['source', source],
    ['distributed Classic/Order Pay', resolveAlias('assets/js/checkouts/basic/mp-checkout-pro-fast-payments.min.js')],
  ])('resolution after applying Checkout Pro (%s)', (_name, sourcePath) => {
    const startResolution = (options) => start({ ...options, sourcePath });
    const submitWithoutOffer = (form) => {
      // A pending decision blocks submission while the server still offers Fast Payments.
      const box = el(SELECTORS.basicBox);
      const loader = box.querySelector('.mp-fp-cho-pro-loader');
      loader.remove();
      try {
        return placeOrder(form);
      } finally {
        box.prepend(loader);
      }
    };

    test('an inactive answer after the deadline leaves resolution silent even before the timer runs', async () => {
      const ab = createAbBundle();
      let resolveActive;
      ab.isActive.mockImplementation(() => new Promise((resolve) => { resolveActive = resolve; }));
      startResolution({ ab });
      await flush();

      expect(ab.isActive).toHaveBeenCalledTimes(1);
      jest.setSystemTime(Date.now() + 30001);
      resolveActive(false);
      await drain();

      expect(isDecided()).toBe(true);
      expect(ab.reportEligibility).toHaveBeenCalledWith('timeout', expect.objectContaining({ checkout: 'classic' }));
      expect(ab.reportResolution).not.toHaveBeenCalled();
    });

    test.each([
      ['classic', false, 'cho_pro_A', 'amount'], ['classic', false, 'cho_pro_B', 'amount'],
      ['order_pay', true, 'cho_pro_A', 'amount'], ['order_pay', true, 'cho_pro_B', 'amount'],
      ['classic', false, 'cho_pro_A', 'email'], ['classic', false, 'cho_pro_B', 'email'],
      ['order_pay', true, 'cho_pro_A', 'email'], ['order_pay', true, 'cho_pro_B', 'email'],
    ])('Given %s (Order Pay=%s) assigned %s, When %s becomes ineligible, Then conventional UI retains the assignment without confirming no-group', async (checkout, orderPay, variant, changedInput) => {
      const available = [...STORED_METHODS];
      const runtime = createRuntime({ storedMethods: available });
      const ab = createAbBundle({ variant });
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      startResolution({ ab, runtime, checkout: { orderPay } });
      await flush();
      expect(ab.assign).toHaveBeenCalledTimes(1);
      expect(ab.reportEligibility).toHaveBeenCalledWith('eligible', expect.any(Object));

      available.length = 0;
      if (changedInput === 'amount') runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
      else if (orderPay) window.wc_mercadopago_supertoken_bundle_params.current_user_email = 'next-buyer@example.test';
      else el('#billing_email').value = 'next-buyer@example.test';
      $(document.body).trigger('updated_checkout');
      await flush();

      expect(ab.reportEligibility).toHaveBeenLastCalledWith('not_eligible', expect.objectContaining({ checkout }));
      expect(ab.assign).toHaveBeenCalledTimes(1);
      expect(ab.reportResolution).not.toHaveBeenCalled();
      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
      if (variant === 'cho_pro_B') {
        expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN', 'not_eligible', METRIC_TARGET,
          expect.objectContaining({ checkout_row: 'chopro', ab_variant: variant }));
      }
    });

    test.each([['classic', false], ['order_pay', true]])('Given literal not_eligible in %s, When conventional Checkout Pro is applied, Then its confirmation follows eligibility and presentation', async (checkout, orderPay) => {
      const events = [];
      const ab = createAbBundle();
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      document.addEventListener('mp:fast-payments:presentation', (event) => {
        if (event.target.matches(SELECTORS.basicBox)) events.push('applied');
      });
      ab.reportEligibility.mockImplementation((result) => events.push(result));
      ab.reportResolution.mockImplementation(() => events.push('confirmed'));
      startResolution({ ab, runtime: createRuntime({ storedMethods: [] }), checkout: { orderPay } });
      await flush();

      expect(events).toEqual(['not_eligible', 'applied', 'confirmed']);
      expect(ab.reportResolution.mock.calls).toEqual([[{ checkout }]]);
      expect(ab.assign).not.toHaveBeenCalled();
      expect(el(SELECTORS.host)).toBeNull();
      $(document.body).trigger('updated_checkout');
      await flush();
      expect(ab.reportResolution).toHaveBeenCalledTimes(1);
    });

    test.each(['switch', 'generation', 'submit', 'processing', 'disabled'])('Given not_eligible reporting re-enters %s, When fallback is applied, Then only a current decision can confirm', async (action) => {
      const ab = createAbBundle();
      let form;
      let submitted;
      ab.reportEligibility.mockImplementationOnce(() => {
        if (action === 'switch' || action === 'generation') selectGateway(SELECTORS.customRadio);
        if (action === 'generation') selectGateway(SELECTORS.basicRadio);
        if (action === 'submit') submitted = submitWithoutOffer(form);
        if (action === 'processing') form.classList.add('processing');
        if (action === 'disabled') el(SELECTORS.basicBox).querySelector('.mp-fp-cho-pro-loader').remove();
      });
      ({ form } = startResolution({ ab, runtime: createRuntime({ storedMethods: [] }) }));
      await flush();

      expect(ab.reportEligibility).toHaveBeenCalledWith('not_eligible', expect.any(Object));
      expect(ab.assign).not.toHaveBeenCalled();
      if (action === 'submit') expect(submitted).toBe(true);
      if (action === 'generation') {
        expect(ab.reportEligibility).toHaveBeenCalledTimes(2);
        expect(ab.reportResolution.mock.calls).toEqual([[{ checkout: 'classic' }]]);
      } else {
        expect(ab.reportResolution).not.toHaveBeenCalled();
      }
    });

    test('Given presentation changes the selected method synchronously, When not_eligible finishes, Then its obsolete confirmation stays silent', async () => {
      const ab = createAbBundle();
      let changed = false;
      document.addEventListener('mp:fast-payments:presentation', (event) => {
        if (!changed && event.target.matches(SELECTORS.basicBox)) {
          changed = true;
          selectGateway(SELECTORS.customRadio);
        }
      });
      startResolution({ ab, runtime: createRuntime({ storedMethods: [] }) });
      await flush();

      expect(changed).toBe(true);
      expect(ab.reportEligibility).toHaveBeenCalledWith('not_eligible', expect.any(Object));
      expect(ab.reportResolution).not.toHaveBeenCalled();
    });

    test('Given submit precedes not_eligible and reporting clears it, When fallback finishes, Then the earlier invalid decision does not confirm', async () => {
      const ab = createAbBundle();
      const runtime = createRuntime({ storedMethods: [] });
      let form;
      let submitted;
      runtime.methods.hasStoredPaymentMethods.mockImplementationOnce(() => {
        submitted = submitWithoutOffer(form);
        return false;
      });
      ab.reportEligibility.mockImplementationOnce(() => $(document.body).trigger('checkout_error'));
      ({ form } = startResolution({ ab, runtime }));
      await flush();

      expect(submitted).toBe(true);
      expect(ab.reportEligibility).toHaveBeenCalledWith('not_eligible', expect.any(Object));
      expect(ab.reportResolution).not.toHaveBeenCalled();
      expect(placeOrder(form)).toBe(true);
    });

    test.each([
      ['an old bundle', undefined],
      ['a throwing reporter', () => { throw new Error('telemetry down'); }],
      ['a rejected reporter', () => Promise.reject(new Error('telemetry down'))],
      ['a pending reporter', () => new Promise(() => {})],
    ])('Given not_eligible and %s, When fallback is applied, Then conventional submission remains available', async (_failure, reportResolution) => {
      const ab = { ...createAbBundle(), reportResolution };
      const { form } = startResolution({ ab, runtime: createRuntime({ storedMethods: [] }) });
      await flush();

      expect(isDecided()).toBe(true);
      expect(placeOrder(form)).toBe(true);
      expect(ab.assign).not.toHaveBeenCalled();
    });

    test.each([['classic', false], ['order_pay', true]])('Given an inactive preload in %s, When selected later, Then the cached decision is confirmed only with its checkout', async (checkout, orderPay) => {
      const ab = createAbBundle({ active: false });
      const { runtime } = startResolution({ ab, checkout: { orderPay, basicChecked: false } });
      await flush();

      expect(ab.isActive).toHaveBeenCalledTimes(1);
      expect(ab.reportResolution).not.toHaveBeenCalled();
      expect(ab.assign).not.toHaveBeenCalled();

      const presented = [];
      ab.reportResolution.mockImplementation(() => presented.push(isDecided()));
      selectGateway(SELECTORS.basicRadio);
      await flush();

      expect(ab.isActive).toHaveBeenCalledTimes(1);
      expect(ab.reportResolution.mock.calls).toEqual([[{ checkout }]]);
      expect(presented).toEqual([true]);
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(ab.assign).not.toHaveBeenCalled();
      $(document.body).trigger('updated_checkout');
      await flush();
      expect(ab.reportResolution).toHaveBeenCalledTimes(1);
    });

    test.each([['classic', false], ['order_pay', true]])('Given an eligible buyer without an assigned arm in %s, When the decision ends, Then the applied fallback is confirmed', async (checkout, orderPay) => {
      const ab = createAbBundle({ variant: null });
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      const presented = [];
      ab.reportResolution.mockImplementation(() => presented.push([isDecided(), el(SELECTORS.host)]));
      startResolution({ ab, checkout: { orderPay } });
      jest.advanceTimersByTime(50);
      expect(ab.reportResolution).not.toHaveBeenCalled();
      await flush();

      expect(ab.assign).toHaveBeenCalledWith({ checkout });
      expect(ab.reportResolution.mock.calls).toEqual([[{ checkout }]]);
      expect(presented).toEqual([[true, null]]);
    });

    test.each([
      ['classic', false, 'inactive'], ['classic', false, 'null assignment'],
      ['order_pay', true, 'inactive'], ['order_pay', true, 'null assignment'],
    ])('Given %s applies a fallback for %s Order Pay and %s, When presentation switches the gateway, Then it confirms nothing', async (_checkout, orderPay, outcome) => {
      const ab = createAbBundle({ active: outcome !== 'inactive', variant: null });
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      let switched = false;
      const switchGateway = (event) => {
        if (switched || !event.target.matches(SELECTORS.basicBox)) return;
        switched = true;
        selectGateway(SELECTORS.customRadio);
      };
      document.addEventListener('mp:fast-payments:presentation', switchGateway);
      try {
        startResolution({ ab, checkout: { orderPay } });
        await flush();

        expect(switched).toBe(true);
        expect(el(SELECTORS.customRadio).checked).toBe(true);
        expect(ab.assign).toHaveBeenCalledTimes(outcome === 'inactive' ? 0 : 1);
        expect(ab.reportResolution).not.toHaveBeenCalled();
      } finally {
        document.removeEventListener('mp:fast-payments:presentation', switchGateway);
      }
    });

    test.each(['switch', 'submit', 'processing', 'disabled'])('Given a pending inactive response, When %s invalidates its row, Then it confirms no resolution', async (action) => {
      let answer;
      const ab = createAbBundle();
      ab.isActive.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
      const { form } = startResolution({ ab });
      await flush();
      if (action === 'switch') selectGateway(SELECTORS.customRadio);
      if (action === 'submit') expect(submitWithoutOffer(form)).toBe(true);
      if (action === 'processing') form.classList.add('processing');
      if (action === 'disabled') el(SELECTORS.basicBox).querySelector('.mp-fp-cho-pro-loader').remove();
      answer(false);
      await flush();

      expect(ab.reportResolution).not.toHaveBeenCalled();
      expect(ab.assign).not.toHaveBeenCalled();
    });

    test.each(['switch', 'submit', 'processing', 'disabled'])('Given a pending null assignment, When %s invalidates its row, Then it confirms no resolution', async (action) => {
      let answer;
      const ab = createAbBundle();
      ab.assign.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
      const { form } = startResolution({ ab });
      await flush();
      expect(ab.assign).toHaveBeenCalledTimes(1);
      if (action === 'switch') selectGateway(SELECTORS.customRadio);
      if (action === 'submit') expect(submitWithoutOffer(form)).toBe(true);
      if (action === 'processing') form.classList.add('processing');
      if (action === 'disabled') el(SELECTORS.basicBox).querySelector('.mp-fp-cho-pro-loader').remove();
      answer(null);
      await flush();

      expect(ab.reportResolution).not.toHaveBeenCalled();
    });

    test.each([
      ['an old bundle', undefined],
      ['a throwing reporter', () => { throw new Error('telemetry down'); }],
      ['a rejected reporter', () => Promise.reject(new Error('telemetry down'))],
      ['a pending reporter', () => new Promise(() => {})],
    ])('Given %s, When Checkout Pro is applied, Then submission remains available', async (_name, reportResolution) => {
      const ab = { ...createAbBundle({ active: false }), reportResolution };
      const { form } = startResolution({ ab });
      await flush();

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(placeOrder(form)).toBe(true);
    });
  });

  describe('A/B (scripts bundle)', () => {
    const LOADING = 'mp-fp-cho-pro-loading';
    const READY_EVENT = 'mp:cho-pro-fast-payments-ab:ready';
    const BUNDLE_TIMEOUT = 3000;

    test('Given the group is unknown, When the row opens, Then loading is immediate and assignment still waits for eligibility', async () => {
      const ab = createAbBundle();
      start({ ab });
      jest.advanceTimersByTime(50);
      expect(isDecided()).toBe(false);
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(ab.assign).not.toHaveBeenCalled();
      expect(ab.reportResolution).not.toHaveBeenCalled();
      await flush();
      expect(ab.assign).toHaveBeenCalledTimes(1);
      expect(el(SELECTORS.host)).not.toBeNull();
      expect(ab.reportResolution).not.toHaveBeenCalled();
    });

    test('Given an eligible buyer in the control arm, When eligibility arrives, Then the Checkout Pro stays and the arm is asked only now', async () => {
      const ab = createAbBundle({ variant: 'cho_pro_A' });
      const { runtime } = start({ ab });
      await flush();

      expect(el(SELECTORS.host)).toBeNull();
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
      expect(runtime.trigger.loadSuperToken).toHaveBeenCalled();
      expect(ab.assign).toHaveBeenCalledTimes(1);
      expect(ab.assign).toHaveBeenCalledWith({ checkout: 'classic' });
      expect(ab.reportEligibility).toHaveBeenCalledWith('eligible', { checkout: 'classic', decision_time_ms: expect.any(Number) });
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(0);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(0);
    });

    test('Given an eligible buyer in the treatment arm, When eligibility arrives, Then the saved methods replace the Checkout Pro without loading', async () => {
      start({ ab: createAbBundle({ variant: 'cho_pro_B' }) });
      await flush();

      expect(el(SELECTORS.customBox).classList).toContain(HOST);
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_SHOWN')).toHaveLength(1);
    });

    test('Given a buyer who is not eligible, When the decision ends, Then they stay out of the test with no draw', async () => {
      const ab = createAbBundle();
      start({ ab, checkout: { email: 'buyer-without-domain' } });
      await flush();

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(ab.assign).not.toHaveBeenCalled();
      expect(ab.reportEligibility).toHaveBeenCalledWith('no_email', expect.objectContaining({ checkout: 'classic' }));
      expect(ab.reportResolution).not.toHaveBeenCalled();
    });

    test('Given pending eligibility, When the buyer places the order, Then submission waits for the applicable result', async () => {
      const ab = createAbBundle();
      const { form, runtime } = start({ ab });
      jest.advanceTimersByTime(50);
      expect(placeOrder(form)).toBe(false);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      await flush();
      expect(el(SELECTORS.host)).not.toBeNull();
      expect(ab.assign).toHaveBeenCalledTimes(1);
    });

    test('Given a Checkout Pro submit that failed, When the buyer decides again, Then the row can still show the saved methods', async () => {
      const { form, runtime } = start();
      jest.advanceTimersByTime(50);
      placeOrder(form);
      $(document.body).trigger('checkout_error');
      runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await flush();

      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test('Given a buyer already in the treatment arm, When updated_checkout brings a new amount, Then the loading shows until the new decision', async () => {
      const ab = createAbBundle();
      const { form, runtime } = start({ ab });
      await flush();
      expect(el(SELECTORS.customBox).classList).toContain(HOST);

      runtime.custom.cardForm.getAmount.mockReturnValue('300.00');
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(true);
      expect(placeOrder(form)).toBe(false);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();

      await flush();
      expect(el(SELECTORS.customBox).classList).toContain(HOST);
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
      // The arm stays the same for the page: the bundle is asked once.
      expect(ab.assign).toHaveBeenCalledTimes(1);
      expect(ab.isActive).toHaveBeenCalledTimes(1);
    });

    test.each(['150.00', '300.00'])('Given a treatment buyer, When updated_checkout removes the Fast Payments offer with amount %s, Then conventional Checkout Pro remains usable', async (amount) => {
      const { form, runtime } = await startEligible();
      runtime.custom.cardForm.getAmount.mockReturnValue(amount);
      replacePaymentSection({ loader: false });
      $(document.body).trigger('updated_checkout');

      expect(el(SELECTORS.host)).toBeNull();
      expect(placeOrder(form)).toBe(true);
      await advance(4500);
      expect(placeOrder(form)).toBe(true);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
      expect(el('ul.woocommerce-error')).toBeNull();
    });

    test('Given a treatment buyer with unchanged inputs, When the list reloads, Then submission waits and recovers after timeout fallback', async () => {
      const { form, runtime } = await startEligible();
      delete window.mpSuperTokenTriggerHandler;
      replacePaymentSection();
      $(document.body).trigger('updated_checkout');
      await advance(1000);

      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(true);
      expect(placeOrder(form)).toBe(false);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();

      await advance(15100);
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
      expect(placeOrder(form)).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
    });

    test.each(['other', 'saved', 'none'])('Given stale e-mail and %s, When no matching query exists, Then the old list is discarded and conventional Checkout Pro recovers', async (choice) => {
      const { form, runtime } = await startEligible({ runtime: createRuntime({ emailUsed: 'buyer@example.test' }) });
      if (choice === 'other') el(SELECTORS.other).click();
      if (choice === 'saved') savedMethod().click();
      const email = el('#billing_email');
      email.value = 'changed-buyer@example.test';
      email.dispatchEvent(new Event('change', { bubbles: true }));
      expect(placeOrder(form)).toBe(false);
      await flush();
      expect(placeOrder(form)).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
    });

    test('Given an e-mail edited before debounce, When submitted, Then an old list never authorizes', async () => {
      const { form, runtime } = await startEligible({ runtime: createRuntime({ emailUsed: 'buyer@example.test' }) });
      savedMethod().click();
      typeEmail('changed-buyer@example.test');
      expect(placeOrder(form)).toBe(false);
      await flush();
      expect(placeOrder(form)).toBe(true);
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
    });

    test('Given the test is switched off, When the row opens, Then it stays as today and does not call Super Token', async () => {
      const ab = createAbBundle({ active: false });
      const { runtime } = start({ ab });
      await flush();

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(ab.assign).not.toHaveBeenCalled();
    });

    describe.each([
      ['source', source],
      ['minified', source.replace(/\.js$/, '.min.js')],
    ])('conventional submission after a buyer change (%s)', (_asset, sourcePath) => {
      test.each([
        ['Classic', false, 'inactive'], ['Classic', false, 'missing'], ['Classic', false, 'control'],
        ['Order Pay', true, 'inactive'], ['Order Pay', true, 'missing'], ['Order Pay', true, 'control'],
      ])('%s with %s orderPay and %s experiment recovers without another saved-method query', async (_mode, orderPay, experiment) => {
        const ab = experiment === 'missing' ? null : createAbBundle({ active: experiment !== 'inactive', variant: 'cho_pro_A' });
        if (orderPay) window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
        try {
          const { form, runtime } = start({ sourcePath, ab, checkout: { orderPay }, bodyClass: orderPay ? 'woocommerce-order-pay' : undefined });
          // Let both the initial e-mail check and an absent bundle's wait finish first.
          await advance(5000);
          expect(isDecided()).toBe(true);
          expect(el(SELECTORS.host)).toBeNull();
          const initialLoads = runtime.trigger.loadSuperToken.mock.calls.length;
          expect(initialLoads).toBe(experiment === 'control' ? 1 : 0);

          if (orderPay) {
            window.wc_mercadopago_supertoken_bundle_params.current_user_email = 'changed-order-buyer@example.test';
          } else {
            const email = el('#billing_email');
            email.value = 'changed-buyer@example.test';
            email.dispatchEvent(new Event('change', { bubbles: true }));
          }
          const submit = () => $(form).triggerHandler(orderPay ? 'submit' : PLACE_ORDER);
          const allowed = orderPay ? undefined : true;
          // An inactive or missing test is already known here: like control, the first submit passes.
          expect(submit()).toBe(allowed);
          await flush();
          expect(submit()).toBe(allowed);
          await advance(60000);
          expect(submit()).toBe(allowed);
          expect(isDecided()).toBe(true);
          expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
          expect(el(SELECTORS.basicBox).style.display).not.toBe('none');
          expect(el(SELECTORS.host)).toBeNull();
          expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(initialLoads);
          if (ab) {
            expect(ab.isActive).toHaveBeenCalledTimes(1);
            expect(ab.assign).toHaveBeenCalledTimes(experiment === 'control' ? 1 : 0);
          }
          expect(runtime.finalizeClassic).not.toHaveBeenCalled();
          expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
          expect(originMarker()).toBeNull();
        } finally {
          if (orderPay) delete window.wc_mercadopago_supertoken_bundle_params;
        }
      });
    });

    test('Given the test answer is still pending, When the e-mail changes and the buyer places the order, Then the submit still waits for the answer', async () => {
      const ab = createAbBundle({ active: false, variant: null });
      let answer;
      ab.isActive.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
      const { form } = start({ ab });
      await flush();
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(true);

      const email = el('#billing_email');
      email.value = 'changed-buyer@example.test';
      email.dispatchEvent(new Event('change', { bubbles: true }));
      expect($(form).triggerHandler(PLACE_ORDER)).toBe(false);

      answer(false);
      await flush();
      expect(el(SELECTORS.basicBox).classList.contains(LOADING)).toBe(false);
      expect($(form).triggerHandler(PLACE_ORDER)).toBe(true);
      expect(ab.isActive).toHaveBeenCalledTimes(1);
    });

    test('Given the bundle never loads, When its wait runs out, Then the row stays as today and does not call Super Token', async () => {
      const { runtime } = start({ ab: null });
      await flush();
      expect(isDecided()).toBe(false);

      await advance(BUNDLE_TIMEOUT);
      expect(el(SELECTORS.host)).toBeNull();
      expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
      expect(metricCalls('MP_CHO_PRO_FAST_PAYMENTS_NOT_SHOWN')).toHaveLength(0);
    });

    test('Given the bundle loads after the row, When it announces itself within the wait, Then the eligible buyer in the treatment arm sees the list', async () => {
      start({ ab: null });
      await flush();
      expect(el(SELECTORS.host)).toBeNull();

      window.mpChoProFastPaymentsAb = createAbBundle();
      window.dispatchEvent(new Event(READY_EVENT));
      await flush();

      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });

    test.each([
      ['an unknown arm', { assign: () => Promise.resolve('v2') }],
      ['a non-string arm', { assign: () => Promise.resolve({ variant: 'cho_pro_B' }) }],
      ['a rejected arm', { assign: () => Promise.reject(new Error('down')) }],
      ['an assign that throws', { assign: () => { throw new Error('down'); } }],
      ['a non-boolean isActive', { isActive: () => Promise.resolve('true') }],
      ['an isActive that throws', { isActive: () => { throw new Error('down'); } }],
      ['an object without assign', { assign: undefined }],
    ])('Given the bundle answers with %s, When an eligible buyer decides, Then the Checkout Pro stays', async (_name, override) => {
      start({ ab: { ...createAbBundle(), ...override } });
      await flush();
      await advance(BUNDLE_TIMEOUT);

      expect(isDecided()).toBe(true);
      expect(el(SELECTORS.host)).toBeNull();
    });

    test('Given the bundle never answers the arm, When its wait runs out, Then the Checkout Pro stays', async () => {
      const ab = createAbBundle();
      ab.assign.mockReturnValue(new Promise(() => {}));
      start({ ab });
      await flush();
      await advance(BUNDLE_TIMEOUT);

      expect(ab.assign).toHaveBeenCalled();
      expect(el(SELECTORS.host)).toBeNull();
    });

    test('Given a reportEligibility that throws, When the decision runs, Then the list is still shown', async () => {
      const ab = createAbBundle();
      ab.reportEligibility.mockImplementation(() => { throw new Error('metrics down'); });
      start({ ab });
      await flush();

      expect(el(SELECTORS.customBox).classList).toContain(HOST);
    });
  });

  describe('Order Pay', () => {
    async function startOrderPay(options = {}) {
      window.wc_mercadopago_supertoken_bundle_params = { current_user_email: 'order-buyer@example.test' };
      const started = start({ checkout: { orderPay: true }, bodyClass: 'woocommerce-order-pay', ...options });
      await flush();
      return started;
    }

    afterEach(() => {
      delete window.wc_mercadopago_supertoken_bundle_params;
    });

    test('Given the order billing e-mail (no e-mail field), When the Mercado Pago row loads, Then the saved methods are shown', async () => {
      const { runtime } = await startOrderPay();

      expect(runtime.trigger.loadSuperToken).toHaveBeenCalled();
      expect(el(SELECTORS.host)).not.toBeNull();
      expect(el(SELECTORS.other)).not.toBeNull();
    });

    test('Given an Order Pay list without a choice, When the form submits, Then the selection notice stops the native post until Other is chosen', async () => {
      const { form, runtime } = await startOrderPay();
      const posts = [];
      $(form).on('submit', (event) => {
        posts.push('native');
        event.preventDefault();
      });

      $(form).trigger('submit');
      await settle();
      expect(posts).toEqual([]);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(el('ul.woocommerce-error').textContent).toBe('Select a payment method to complete your purchase.');
      expect(originMarker()).toBeNull();

      el(SELECTORS.other).click();
      $(form).trigger('submit');
      expect(posts).toEqual(['native']);
    });

    test('Given a saved method, When #order_review is submitted, Then the native post is stopped and the Custom AJAX pay posts it once, with this row and the origin marker', async () => {
      const { form, runtime } = await startOrderPay();
      const click = jest.fn();
      window.mpSuperTokenMetrics = { registerClickOnPlaceOrderButton: click };
      const posts = [];
      // Stands in for the native post that follows ours.
      $(form).on('submit', (event) => {
        posts.push('native');
        event.preventDefault();
      });
      runtime.custom.eventHandler.handle3dsPayOrderFormSubmission.mockImplementation(() => {
        posts.push({ basic: el(SELECTORS.basicRadio).checked, origin: originMarker()?.value ?? null });
      });

      savedMethod().click();
      $(form).trigger('submit');
      expect(posts).toEqual([]);
      await settle();

      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(1);
      expect(runtime.finalizeClassic.mock.calls[0][0].isOrderPayPage()).toBe(true);
      expect(click).toHaveBeenCalledTimes(1);
      expect(posts).toEqual([{ basic: true, origin: 'cho_pro' }]);
      expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_HANDOFF', 'order_pay', METRIC_TARGET, METRIC_DETAILS);
      // The card row's validation skips Order Pay (its nonce is not the checkout's).
      expect(runtime.custom.eventHandler.validateCheckoutThenContinue).toHaveBeenCalledTimes(1);
      expect(window.fetch).not.toHaveBeenCalled();
      expect(el(PROOF_SELECTOR).value).toBe('synthetic-pseudotoken-card-1');
    });

    test('Given the simplified authentication expired, When #order_review is submitted with a saved method, Then the AJAX pay is not called', async () => {
      const { form, runtime } = await startOrderPay();
      $(form).on('submit', (event) => event.preventDefault());
      el(PROOF_SELECTOR).value = 'synthetic-pseudotoken-card-2';
      runtime.state.authorization = 'expired';

      savedMethod().click();
      $(form).trigger('submit');
      await settle();

      expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).not.toHaveBeenCalled();
      expect(runtime.custom.eventHandler.handleIncompletePayment).toHaveBeenCalledTimes(1);
      expect(originMarker()).toBeNull();
    });

    test('Given an Order Pay authorization in progress without an e-mail field, When the localized order e-mail changes, Then no AJAX pay runs and a fresh attempt can pay', async () => {
      const { form, runtime } = await startOrderPay();
      $(form).on('submit', (event) => event.preventDefault());
      runtime.state.authorization = 'pending';
      savedMethod().click();
      $(form).trigger('submit');
      await settle();

      window.wc_mercadopago_supertoken_bundle_params.current_user_email = 'changed-order-buyer@example.test';
      runtime.state.resolveAuthorization();
      await settle();

      expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
      expect(runtime.custom.eventHandler.removePaymentLoaders).toHaveBeenCalled();

      window.wc_mercadopago_supertoken_bundle_params.current_user_email = 'order-buyer@example.test';
      runtime.state.authorization = 'authorize';
      $(form).trigger('submit');
      await settle();
      expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).toHaveBeenCalledTimes(1);
    });

    // Regression: the submission lives on the card event handler. Calling it on
    // the checkout handler silently did nothing, so the authorized payment was never posted.
    test('Given only window.mpEventHandler carries the card handlers, When the saved method is authorized, Then the Order Pay submission still runs', async () => {
      const { form, runtime } = await startOrderPay();
      $(form).on('submit', (event) => event.preventDefault());
      const events = runtime.custom.eventHandler;
      delete runtime.custom.eventHandler;
      window.mpEventHandler = events;

      savedMethod().click();
      $(form).trigger('submit');
      await settle();

      expect(events.handle3dsPayOrderFormSubmission).toHaveBeenCalledTimes(1);
      expect(events.showCheckoutClassicLoader).toHaveBeenCalledTimes(1);
      delete window.mpEventHandler;
    });

    test('Given the AJAX pay failed, When the Custom handler prepends .woocommerce-error, Then the payment ends and the next submit authorizes again', async () => {
      const { form, runtime } = await startOrderPay();
      $(form).on('submit', (event) => event.preventDefault());
      savedMethod().click();
      $(form).trigger('submit');
      await settle();
      expect(originMarker()).not.toBeNull();

      const error = document.createElement('div');
      error.className = 'woocommerce-error';
      form.prepend(error);
      await Promise.resolve();

      expect(originMarker()).toBeNull();
      expect(el(SELECTORS.basicRadio).checked).toBe(true);
      $(form).trigger('submit');
      await settle();
      expect(runtime.finalizeClassic).toHaveBeenCalledTimes(2);
    });

    test('Given the previous attempt\'s error is still in the form, When the next payment mutates the form, Then that payment is not ended', async () => {
      const { form } = await startOrderPay();
      $(form).on('submit', (event) => event.preventDefault());
      const staleError = document.createElement('div');
      staleError.className = 'woocommerce-error';
      form.prepend(staleError);
      await Promise.resolve();

      savedMethod().click();
      $(form).trigger('submit');
      await settle();
      // e.g. the blockUI overlay added while the Custom handler pays.
      form.append(document.createElement('div'));
      await Promise.resolve();

      expect(originMarker()?.value).toBe('cho_pro');
    });

    test('Given "Other payment methods", When #order_review is submitted, Then the regular Checkout Pro post goes through', async () => {
      const { form } = await startOrderPay();
      const posts = [];
      $(form).on('submit', (event) => {
        posts.push(el(SELECTORS.basicRadio).checked ? 'basic' : 'custom');
        event.preventDefault();
      });

      el(SELECTORS.other).click();
      $(form).trigger('submit');

      expect(posts).toEqual(['basic']);
    });

    test('Given an Order Pay buyer with a stale e-mail, When submitting Other, Then the bounded fallback restores the native Checkout Pro post', async () => {
      const { form, runtime } = await startOrderPay({ runtime: createRuntime({ emailUsed: 'order-buyer@example.test' }) });
      const posts = [];
      $(form).on('submit', (event) => {
        posts.push(el(SELECTORS.basicRadio).checked ? 'basic' : 'custom');
        event.preventDefault();
      });
      el(SELECTORS.other).click();
      await advance(2000);
      window.wc_mercadopago_supertoken_bundle_params.current_user_email = 'changed-order-buyer@example.test';

      $(form).trigger('submit');
      expect(posts).toEqual([]);
      await advance(3600);
      $(form).trigger('submit');

      expect(posts).toEqual(['basic']);
      expect(runtime.finalizeClassic).not.toHaveBeenCalled();
      expect(runtime.custom.eventHandler.handle3dsPayOrderFormSubmission).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();
    });

    test('Given Order Pay without runtime error copy or finalizer, When a saved method is submitted, Then the row message is visible and Other can still post', async () => {
      const { form, runtime } = await startOrderPay();
      const posts = [];
      $(form).on('submit', (event) => {
        posts.push('native');
        event.preventDefault();
      });
      savedMethod().click();
      delete window.mpSuperTokenFinalizeClassic;
      delete window.wc_mercadopago_custom_checkout_params;

      $(form).trigger('submit');
      expect(posts).toEqual([]);
      expect(el('ul.woocommerce-error').textContent).toBe(PARAMS.default_error_message);
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(originMarker()).toBeNull();

      el(SELECTORS.other).click();
      $(form).trigger('submit');
      expect(posts).toEqual(['native']);
    });
  });
});
