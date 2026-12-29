const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { createElement } = require('../fixtures/payment-method-harness');
const { resolveAlias } = require('../../helpers/path-resolver');
const { loadFile } = require('../../helpers/load-file');
const { ClassicCheckout } = require('@super-token/adapters/checkout/ClassicCheckout');
const { FinalizeSuperTokenPayment } = require('@super-token/useCases/FinalizeSuperTokenPayment');
const { SuperTokenPaymentMethods } = require('@super-token/adapters/runtime/SuperTokenPaymentMethods');

// Static require so Jest's module graph links the suites using this fixture to the card row's handler.
require('assets/js/checkouts/custom/entities/event-handler.js');

const EVENT_HANDLER_PATH = resolveAlias('assets/js/checkouts/custom/entities/event-handler.js');

// jsdom has no scrollIntoView; the card row's error notice calls it.
if (typeof Element !== 'undefined' && !Element.prototype.scrollIntoView) {
  Element.prototype.scrollIntoView = function scrollIntoView() {};
}

// Real jQuery 3.7.1 (the WordPress build, see tests/JS/admin/fixtures/README.md) bound to the jsdom
// window. `Date` is read lazily so jQuery's fx clock follows Jest's fake timers.
const JQUERY_PATH = path.resolve(__dirname, '../../admin/fixtures/jquery-3.7.1.min.js');

function loadJQuery() {
  const jqueryModule = { exports: {} };
  const context = { window: document.defaultView, module: jqueryModule };
  Object.defineProperty(context, 'jQuery', { get: () => jqueryModule.exports });
  Object.defineProperty(context, 'Date', { get: () => global.Date });
  new vm.Script(fs.readFileSync(JQUERY_PATH, 'utf8'), { filename: JQUERY_PATH }).runInNewContext(context);
  return jqueryModule.exports;
}

const SELECTORS = {
  basicRadio: '#payment_method_woo-mercado-pago-basic',
  customRadio: '#payment_method_woo-mercado-pago-custom',
  basicBox: 'div.payment_box.payment_method_woo-mercado-pago-basic',
  customBox: 'div.payment_box.payment_method_woo-mercado-pago-custom',
  basicRow: 'li.payment_method_woo-mercado-pago-basic',
  customRow: 'li.payment_method_woo-mercado-pago-custom',
  ownHost: '[data-fp-cho-pro-host]',
  ownList: '[data-fp-cho-pro-host] > :first-child',
  accordion: '.mp-super-token-payment-method__accordion',
  method: 'article.mp-super-token-payment-method',
  host: '.mp-fp-cho-pro-host',
  other: 'section.mp-fp-cho-pro-other',
  otherBlock: 'section.mp-super-token-block--other-mp',
  savedCardsBlock: 'section.mp-super-token-block--saved-cards',
  blockHeader: 'header.mp-super-token-block__header',
  footer: 'footer.mp-privacy-policy-footer',
  divider: 'hr.mp-payment-methods-list-horizontal-row',
};

const PARAMS = {
  other_title: 'Other payment methods',
  other_description: "We'll take you to Mercado Pago to pay.",
  mp_icon: 'https://static.example.test/mercado-pago-icon.svg',
  default_error_message: 'Synthetic row fallback payment error',
};

// Five saved cards ("saved cards" block) plus account money ("You can also use" block). Each one
// carries its own synthetic pseudotoken, the value its authorization proof must match.
const STORED_METHODS = [
  { id: 'synthetic-card-1', type: 'card', token: 'synthetic-pseudotoken-card-1' },
  { id: 'synthetic-card-2', type: 'card', token: 'synthetic-pseudotoken-card-2' },
  { id: 'synthetic-card-3', type: 'card', token: 'synthetic-pseudotoken-card-3' },
  { id: 'synthetic-card-4', type: 'card', token: 'synthetic-pseudotoken-card-4' },
  { id: 'synthetic-card-5', type: 'card', token: 'synthetic-pseudotoken-card-5' },
  { id: 'synthetic-account-money', type: 'account_money', token: 'synthetic-pseudotoken-account-money' },
];

const PROOF_SELECTOR = 'input[name="mercadopago_custom[authorized_pseudotoken]"]';

/** The Super Token hidden fields of the card template (the runtime writes them by id). */
function superTokenFields() {
  const hidden = (field, value = '', id = undefined) => createElement('input', {
    type: 'hidden',
    name: `mercadopago_custom[${field}]`,
    value,
    ...(id ? { id } : {}),
  });
  return [
    hidden('checkout_type', 'custom', 'mp_checkout_type'),
    hidden('amount', '150.00'),
    hidden('payment_method_id', '', 'paymentMethodId'),
    hidden('payment_type_id', '', 'paymentTypeId'),
    hidden('token', '', 'cardTokenId'),
    hidden('installments', '', 'cardInstallments'),
    hidden('super_token_validation', 'false', 'super_token_validation'),
    hidden('authorized_pseudotoken', '', 'authorized_pseudotoken'),
  ];
}

function radio(gateway, checked) {
  const attributes = {
    type: 'radio',
    id: `payment_method_${gateway}`,
    class: 'input-radio',
    name: 'payment_method',
    value: gateway,
  };
  if (checked) attributes.checked = 'checked';
  return createElement('input', attributes);
}

/**
 * The `ul.wc_payment_methods` WooCommerce re-renders on every `updated_checkout`. `cardRow: false` is
 * a store with the card gateway off: the server renders the row's own Super Token list instead
 * (basic-checkout-container.php). `otherGateway` adds a third-party row.
 */
function buildPaymentMethods({ loader = true, basicChecked = true, customBox = true, cardRow = true, otherGateway = false } = {}) {
  const customRow = createElement(
    'li',
    { class: 'wc_payment_method payment_method_woo-mercado-pago-custom' },
    radio('woo-mercado-pago-custom', !basicChecked),
    createElement('label', { for: 'payment_method_woo-mercado-pago-custom' }, 'Card'),
  );
  if (customBox) {
    customRow.append(createElement(
      'div',
      { class: 'payment_box payment_method_woo-mercado-pago-custom', style: 'display: none;' },
      createElement('div', { class: 'mp-checkout-custom-load' }),
      createElement('div', { class: 'mp-super-token-payment-method__accordion' }, 'New card'),
      // The card form template has its own privacy footer, nested (not a direct child of the box).
      createElement(
        'div',
        { class: 'mp-wallet-button-container' },
        createElement('footer', { class: 'mp-privacy-policy-footer' }, 'Template privacy policy'),
      ),
      ...superTokenFields(),
    ));
  }

  const basicBox = createElement('div', { class: 'payment_box payment_method_woo-mercado-pago-basic' });
  if (loader) basicBox.append(createElement('div', { class: 'mp-fp-cho-pro-loader' }));
  if (!cardRow) {
    basicBox.append(createElement(
      'div',
      { 'data-fp-cho-pro-host': '', style: 'display:none;' },
      createElement('div', { id: 'mp-checkout-super-token-root', style: 'display:none;' }, ...superTokenFields()),
    ));
  }
  basicBox.append(createElement('div', { class: 'mp-checkout-container' }, 'Checkout Pro content'));

  const basicRow = createElement(
    'li',
    { class: 'wc_payment_method payment_method_woo-mercado-pago-basic' },
    radio('woo-mercado-pago-basic', basicChecked),
    createElement('label', { for: 'payment_method_woo-mercado-pago-basic' }, 'Mercado Pago'),
    basicBox,
  );

  const rows = cardRow ? [customRow, basicRow] : [basicRow];
  if (otherGateway) {
    rows.push(createElement(
      'li',
      { class: 'wc_payment_method payment_method_bacs' },
      radio('bacs', !basicChecked && !cardRow),
      createElement('label', { for: 'payment_method_bacs' }, 'Bank transfer'),
      createElement('div', { class: 'payment_box payment_method_bacs', style: 'display: none;' }, 'Bank transfer content'),
    ));
  }
  return createElement('ul', { class: 'wc_payment_methods payment_methods methods' }, ...rows);
}

// A single-use captcha token of the checkout form (reCAPTCHA field name).
const CAPTCHA_TOKEN = 'synthetic-captcha-token';

function buildCheckout({ email = 'buyer@example.test', emailId = 'billing_email', orderPay = false, captcha = false, ...options } = {}) {
  // Order Pay renders #order_review with the payment methods and no e-mail field.
  const form = orderPay
    ? createElement(
      'form',
      { id: 'order_review', method: 'post' },
      createElement('div', { id: 'payment' }, buildPaymentMethods(options)),
    )
    : createElement(
      'form',
      { class: 'checkout woocommerce-checkout', name: 'checkout' },
      createElement('input', { type: 'email', id: emailId, name: emailId, value: email }),
      ...(captcha ? [createElement('input', { type: 'hidden', name: 'g-recaptcha-response', value: CAPTCHA_TOKEN })] : []),
      createElement('div', { id: 'payment' }, buildPaymentMethods(options)),
    );
  document.body.replaceChildren(form);
  return form;
}

/** Replaces the payment section the way WooCommerce does on `updated_checkout`. */
function replacePaymentSection(options) {
  document.getElementById('payment').replaceChildren(buildPaymentMethods(options));
}

function buildMethodRow(method, onSelect) {
  const row = createElement(
    'article',
    { class: 'mp-super-token-payment-method', 'data-id': method.id },
    createElement('span', {}, method.id),
  );
  // Same selection as the runtime rows (interactiveRow.ts): click, and Enter/Space on keydown.
  row.addEventListener('click', () => onSelect(method));
  row.addEventListener('keydown', (event) => {
    if (event.code === 'Space' || event.key === 'Enter') onSelect(method);
  });
  return row;
}

function buildBlock(modifier, title, rows) {
  return createElement(
    'section',
    { class: `mp-super-token-block ${modifier}`, role: 'group', 'aria-label': title },
    createElement('header', { class: 'mp-super-token-block__header' }, title),
    ...rows,
  );
}

/**
 * Fake Super Token runtime (the globals the bridge publishes for Classic consumers). It renders
 * synchronously into whatever custom payment box is currently in the document, like the real one:
 * the v2.1 blocks ("saved cards" and "You can also use") plus the list divider and the privacy
 * footer as direct children of the box. `blocks: false` renders the rows without blocks and
 * `footer: false` skips the direct-child footer, to exercise the fallback placements; `target`
 * points the render at another element (the Blocks host).
 */
function createRuntime({
  storedMethods = STORED_METHODS,
  emailUsed = null,
  blocks = true,
  footer = true,
  // The Blocks checkout renders into the Mercado Pago block's own host instead of the card box.
  target = SELECTORS.customBox,
} = {}) {
  const state = { stored: false, active: null, renders: true };

  // Like the runtime's selection: the active method and its Super Token fields in the page.
  const setField = (field, value) => {
    document.querySelectorAll(`input[name="mercadopago_custom[${field}]"]`).forEach((input) => { input.value = value; });
  };
  const select = (method) => {
    state.active = method;
    const card = method.type === 'card';
    setField('payment_method_id', method.id);
    setField('payment_type_id', card ? 'credit_card' : 'account_money');
    setField('installments', card ? '1' : '');
  };

  const render = () => {
    const box = document.querySelector(target);
    if (!box || box.querySelector(SELECTORS.method)) return;
    const accordion = box.querySelector(SELECTORS.accordion);
    const row = (method) => buildMethodRow(method, select);
    setField('checkout_type', 'super_token');

    if (blocks) {
      const cards = storedMethods.filter((method) => method.type === 'card').map(row);
      const others = storedMethods.filter((method) => method.type !== 'card').map(row);
      if (cards.length) box.insertBefore(buildBlock('mp-super-token-block--saved-cards', 'Saved cards', cards), accordion);
      if (others.length) box.insertBefore(buildBlock('mp-super-token-block--other-mp', 'You can also use', others), accordion);
    } else {
      storedMethods.forEach((method) => box.insertBefore(row(method), accordion));
    }

    box.insertBefore(createElement('hr', { class: 'mp-payment-methods-list-horizontal-row' }), accordion);
    if (footer) box.append(createElement('footer', { class: 'mp-privacy-policy-footer' }, 'Privacy policy'));
  };

  const trigger = {
    isFetchingPaymentMethods: false,
    loadSuperToken: jest.fn(() => {
      if (state.renders) {
        state.stored = storedMethods.length > 0;
        if (state.stored) render();
      }
      return Promise.resolve();
    }),
  };

  const methods = {
    hasStoredPaymentMethods: jest.fn(() => state.stored),
    paymentMethodsAreRendered: jest.fn(() => !!document.querySelector(SELECTORS.method)),
    getStoredPaymentMethods: jest.fn(() => storedMethods),
    getActivePaymentMethod: jest.fn(() => state.active),
    deselectAllPaymentMethods: jest.fn(),
    hideAllPaymentMethodDetails: jest.fn(),
    unmountActiveSecurityCodeInstance: jest.fn(),
    clearActivePaymentMethod: jest.fn(() => { state.active = null; }),
    // The runtime's real method: it would install the captcha spy (excludeRecaptchaFromPreValidation),
    // as the card row's submit and every Super Token reset (e-mail change) do on the page.
    hideSuperTokenError: jest.fn(() => SuperTokenPaymentMethods.prototype.hideSuperTokenError.call(
      Object.assign(Object.create(SuperTokenPaymentMethods.prototype), { mpSuperTokenMetrics: captchaMetrics }),
    )),
    // The finalization contract (FinalizeSuperTokenPayment).
    isSelectedPaymentMethodValid: jest.fn(() => true),
    validateInstallmentSelection: jest.fn(() => true),
    updateSecurityCode: jest.fn(() => Promise.resolve()),
    unmountCardForm: jest.fn(),
  };
  trigger.resetSuperTokenOnError = jest.fn();
  trigger.setLastException = jest.fn();

  // The SDK boundary. `state.authorization` picks what authorizePayment does:
  //   'authorize' writes the proof of the authorized token, like the real authorizer;
  //   'expired'   resolves without a proof (the simplified authentication expired, AuthorizePayment.ts);
  //   'pending'   waits for `state.resolveAuthorization()` (then authorizes; with
  //               `{ proof: false }` it ends without a proof, like 'expired') or
  //               `state.rejectAuthorization()` (then rejects as the SDK does);
  //   'reject'    rejects as the SDK does.
  state.authorization = 'authorize';
  const writeProof = (token) => {
    const proof = document.getElementById('authorized_pseudotoken');
    if (proof) proof.value = token;
  };
  const authenticator = {
    getEmailUsed: jest.fn(() => emailUsed),
    setSuperTokenValidation: jest.fn(),
    authorizePayment: jest.fn((token) => {
      switch (state.authorization) {
        case 'expired':
          return Promise.resolve();
        case 'pending':
          return new Promise((resolve, reject) => {
            state.resolveAuthorization = ({ proof = true } = {}) => {
              if (proof) writeProof(token);
              resolve();
            };
            state.rejectAuthorization = () => reject(new Error('AUTHORIZE_PAYMENT_METHOD_ERROR'));
          });
        case 'reject':
          return Promise.reject(new Error('AUTHORIZE_PAYMENT_METHOD_ERROR'));
        default:
          writeProof(token);
          return Promise.resolve();
      }
    }),
  };

  // The card row's real event handler (mp-custom-checkout.js publishes it): this row reuses its
  // checkout validation, incomplete-payment error, loaders and Order Pay submission. Only the
  // blockUI loaders and the Order Pay AJAX post are replaced.
  const eventHandler = createEventHandler();
  const custom = {
    cardForm: { getAmount: jest.fn(() => '150.00') },
    eventHandler,
  };

  // The card row's real Classic finalizer (ClassicCheckout + FinalizeSuperTokenPayment), as the
  // Super Token bundle publishes it.
  const finalizeClassic = jest.fn((deps) => new ClassicCheckout({ finalize: new FinalizeSuperTokenPayment(), ...deps }).finalize());

  return { state, render, select, trigger, methods, authenticator, custom, finalizeClassic };
}

function createEventHandler() {
  let ownJQuery = null;
  const MPEventHandler = loadFile(EVENT_HANDLER_PATH, 'MPEventHandler', {
    // Read when called: the suite installs the page's jQuery after creating the runtime.
    jQuery: (...args) => (window.jQuery ?? ownJQuery ?? (ownJQuery = loadJQuery()))(...args),
    setTimeout: (...args) => setTimeout(...args),
    clearTimeout: (...args) => clearTimeout(...args),
    AbortController: global.AbortController,
    sendMetric: (...args) => window.sendMetric?.(...args),
    MobileCheckoutClassicObserver: class {},
  });
  const handler = new MPEventHandler({ removeLoadSpinner: jest.fn(), createLoadSpinner: jest.fn() }, {});
  handler.showCheckoutClassicLoader = jest.fn();
  handler.hideCheckoutClassicLoader = jest.fn();
  handler.removePaymentLoaders = jest.fn();
  handler.handle3dsPayOrderFormSubmission = jest.fn();
  jest.spyOn(handler, 'validateCheckoutThenContinue');
  jest.spyOn(handler, 'handleIncompletePayment');
  return handler;
}

// The telemetry of the captcha spy; the spy is installed once per test file (jQuery is loaded once).
const captchaMetrics = { errorToExcludeRecaptchaFromPreValidation: jest.fn(), captchaFieldToggledOnPreValidation: jest.fn() };

const RUNTIME_GLOBALS = [
  'mpChoProFastPaymentsAb',
  'jQuery',
  'wc_mercadopago_checkout_pro_fast_payments_params',
  'wc_mercadopago_supertoken_bundle_params',
  'sendMetric',
  'matchMedia',
  'mpSuperTokenTriggerHandler',
  'mpSuperTokenAuthenticator',
  'mpSuperTokenPaymentMethods',
  'mpCustomCheckoutHandler',
  'mpSuperTokenFinalizeClassic',
  'mpSuperTokenErrorHandler',
  'mpEventHandler',
  'wc_mercadopago_checkout_update_params',
  'wc_mercadopago_custom_checkout_params',
  'mpResolveCheckoutValidation',
  'fetch',
];

const VALIDATION_ENDPOINT = '/?wc-ajax=mp_validate_checkout';
const DEFAULT_ERROR_MESSAGE = 'Synthetic default payment error';

/**
 * The card row's checkout pre-validation boundary: the wc-ajax route (window.fetch) and the CDN
 * resolver. `verdict` is what the resolver answers: { action: 'PROCEED' } or a BLOCK with errors.
 */
function installValidation(verdict = { action: 'PROCEED' }) {
  window.wc_mercadopago_checkout_update_params = { validationEndpoint: VALIDATION_ENDPOINT };
  window.fetch = jest.fn(() => Promise.resolve({ json: () => Promise.resolve({ success: true, data: { valid: true, errors: [] } }) }));
  window.mpResolveCheckoutValidation = jest.fn(() => verdict);
}

/**
 * The A/B bundle of the scripts repository (window.mpChoProFastPaymentsAb). By default the test runs
 * and every eligible buyer is in the treatment arm, so the list shows; `variant` picks another arm,
 * `active: false` switches the test off.
 */
function createAbBundle({ active = true, variant = 'cho_pro_B' } = {}) {
  return {
    isActive: jest.fn(() => Promise.resolve(active)),
    assign: jest.fn(() => Promise.resolve(variant)),
    reportEligibility: jest.fn(),
    reportResolution: jest.fn(),
  };
}

function installGlobals({ $, runtime, reducedMotion = true, params = PARAMS, ab = createAbBundle() }) {
  if (ab) window.mpChoProFastPaymentsAb = ab;
  window.jQuery = $;
  window.wc_mercadopago_checkout_pro_fast_payments_params = params;
  window.wc_mercadopago_supertoken_bundle_params = {
    select_payment_method_error_text: 'Select a payment method to complete your purchase.',
    ...window.wc_mercadopago_supertoken_bundle_params,
  };
  window.sendMetric = jest.fn();
  window.matchMedia = jest.fn(() => ({ matches: reducedMotion }));
  window.wc_mercadopago_custom_checkout_params = { error_messages: { default: DEFAULT_ERROR_MESSAGE } };
  window.mpSuperTokenErrorHandler = { handleError: jest.fn() };
  installValidation();
  if (runtime) {
    window.mpEventHandler = runtime.custom.eventHandler;
    // On the page jQuery loads before event-handler.js, which then marks jQuery's serialize so the
    // runtime's captcha spy is not installed (MPEventHandler.markCaptchaSerializeHandled). Here the
    // handler was created before the page's jQuery, so run that step now.
    runtime.custom.eventHandler.constructor.markCaptchaSerializeHandled?.();
    window.mpSuperTokenTriggerHandler = runtime.trigger;
    window.mpSuperTokenAuthenticator = runtime.authenticator;
    window.mpSuperTokenPaymentMethods = runtime.methods;
    window.mpCustomCheckoutHandler = runtime.custom;
    window.mpSuperTokenFinalizeClassic = runtime.finalizeClassic;
  }
}

function removeGlobals() {
  RUNTIME_GLOBALS.forEach((name) => { delete window[name]; });
}

module.exports = {
  loadJQuery,
  SELECTORS,
  PARAMS,
  STORED_METHODS,
  PROOF_SELECTOR,
  VALIDATION_ENDPOINT,
  DEFAULT_ERROR_MESSAGE,
  CAPTCHA_TOKEN,
  installValidation,
  buildCheckout,
  replacePaymentSection,
  createRuntime,
  createAbBundle,
  installGlobals,
  removeGlobals,
};
