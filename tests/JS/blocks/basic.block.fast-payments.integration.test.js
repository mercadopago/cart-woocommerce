/**
 * Fast Payments in the Mercado Pago block, end to end on the client: the real block
 * (assets/js/blocks/basic.block.js), the real controller (checkout-pro-fast-payments.helper.js), the
 * real Blocks finalizer (BlocksCheckout + FinalizeSuperTokenPayment, as the Super Token bundle
 * publishes it) and the static markup of the real host template (fast-payments-host.php).
 *
 * Only the WordPress/WooCommerce packages (virtual modules) and the SDK side of the Super Token
 * runtime (checkout-pro-fast-payments-fixture.js) are simulated. basic.block.test.js covers the
 * block's wiring with a controller double; this suite covers what that double cannot: the checkout
 * state WooCommerce sets around onPaymentSetup, and late SDK answers (PR #1517 review).
 */
const fs = require('fs');
const path = require('path');
const React = require('react');
const { createRoot } = require('react-dom/client');
const { act } = require('react');
const { BlocksCheckout } = require('@super-token/adapters/checkout/BlocksCheckout');
const { FinalizeSuperTokenPayment } = require('@super-token/useCases/FinalizeSuperTokenPayment');
const {
  STORED_METHODS,
  SELECTORS,
  PARAMS,
  createRuntime,
  installGlobals,
  removeGlobals,
} = require('../checkouts/basic/checkout-pro-fast-payments-fixture');
const { MPCheckoutProFastPayments, MPCheckoutProFastPaymentsAb } = require('../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');

const ROOT = path.resolve(__dirname, '../../..');
const ST_ROOT = '#mp-checkout-super-token-root';
const RESPONSES = { SUCCESS: 'success', ERROR: 'error', FAIL: 'fail' };
const CARD = STORED_METHODS[0];
const OTHER_CARD = STORED_METHODS[1];

/** The template's static markup, with the two values the server writes (amount, currency ratio). */
function hostMarkup() {
  const template = fs.readFileSync(path.join(ROOT, 'templates/public/checkouts/fast-payments-host.php'), 'utf8');
  return template
    .replace(/<\?php\s+echo\s+esc_textarea\(\$amount\);\s*\?>/g, '150.00')
    .replace(/<\?php\s+echo\s+esc_textarea\(\$currency_ratio\);\s*\?>/g, '1')
    .replace(/<\?php[\s\S]*?\?>/g, '')
    .trim();
}

const mockSettings = {
  title: 'Checkout Pro',
  supports: ['products'],
  params: {
    content: '<div id="mp-checkout-pro-root">Checkout Pro</div>',
    icon: 'mp.png',
    fee_title: '',
    fast_payments: { ...PARAMS, enabled: true, host: hostMarkup(), currency_ratio: 1, loading_text: 'Loading' },
  },
};
const mockRegisterPaymentMethod = jest.fn();
const mockCart = {
  totals: { total_price: '15000' },
  extensions: { mercadopago_fast_payments: { cart_total: '15000', amount: '150.00' } },
};
const mockExtensionCartUpdate = jest.fn(() => Promise.resolve(mockCart));
const mockHasValidationErrors = jest.fn(() => false);

jest.mock('@wordpress/element', () => require('react'), { virtual: true });
jest.mock('@wordpress/html-entities', () => ({ decodeEntities: (value) => value }), { virtual: true });
jest.mock('@wordpress/data', () => ({
  select: () => ({ hasValidationErrors: () => mockHasValidationErrors() }),
  useSelect: (get) => get(() => ({ getCartData: () => mockCart })),
}), { virtual: true });
jest.mock('@woocommerce/block-data', () => ({ VALIDATION_STORE_KEY: 'wc/store/validation' }), { virtual: true });
jest.mock('@woocommerce/blocks-registry', () => ({
  registerPaymentMethod: (method) => mockRegisterPaymentMethod(method),
}), { virtual: true });
jest.mock('@woocommerce/blocks-checkout', () => ({
  extensionCartUpdate: (...args) => mockExtensionCartUpdate(...args),
}), { virtual: true });
jest.mock('@woocommerce/settings', () => ({
  getSetting: (name, fallback) => (name === 'woo-mercado-pago-basic_data' ? mockSettings : fallback),
}), { virtual: true });

// Same drain/advance as the controller suite: promises, then the 0ms timers they schedule.
const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};
const advance = async (ms) => {
  await drain();
  jest.advanceTimersByTime(ms);
  for (let round = 0; round < 4; round += 1) {
    await drain();
    jest.advanceTimersByTime(1);
  }
  await drain();
};

let paymentMethod;

beforeAll(() => {
  global.React = React;
  global.IS_REACT_ACT_ENVIRONMENT = true;
  require('../../../assets/js/blocks/basic.block.js');
  paymentMethod = mockRegisterPaymentMethod.mock.calls[0][0];
});

afterAll(() => {
  delete global.React;
  delete global.IS_REACT_ACT_ENVIRONMENT;
});

describe('Checkout Pro block with Fast Payments (real block, controller and finalizer)', () => {
  let runtime;
  let view;

  const el = (selector) => document.querySelector(selector);

  /** The block inside the payment step's fieldset, as WooCommerce renders it. */
  async function mountBlock() {
    runtime = createRuntime({ target: ST_ROOT });
    installGlobals({ $: undefined, runtime });
    Object.assign(runtime.methods, {
      hideSuperTokenError: jest.fn(),
      forceShowValidationErrors: jest.fn(),
      selectLastPaymentMethodChoosen: jest.fn(),
    });
    window.mpSuperTokenMetrics = { registerClickOnPlaceOrderButton: jest.fn(), sendMetric: jest.fn() };
    window.mpSuperTokenFinalizeBlocks = (input) => new BlocksCheckout({ finalize: new FinalizeSuperTokenPayment(), ...input }).finalize();
    window.mpHiddenInputDataFromBlocksCheckout = { 'mercadopago_checkout_session[flow_id]': 'flow' };

    const fieldset = document.createElement('fieldset');
    document.body.appendChild(fieldset);
    const root = createRoot(fieldset);
    const props = {
      billing: { cartTotal: { value: 15000 }, currency: { minorUnit: 2 }, billingAddress: { email: 'buyer@example.test' } },
      eventRegistration: {
        onPaymentSetup: jest.fn(() => jest.fn()),
        onCheckoutSuccess: jest.fn(() => jest.fn()),
        onCheckoutFail: jest.fn(() => jest.fn()),
      },
      emitResponse: { responseTypes: RESPONSES, noticeContexts: { PAYMENTS: 'payments' } },
    };
    act(() => root.render(React.cloneElement(paymentMethod.content, props)));
    await advance(200);

    view = {
      fieldset,
      paymentSetup: () => props.eventRegistration.onPaymentSetup.mock.calls[0][0](),
      updateTotal: async (minorUnits) => {
        props.billing = { ...props.billing, cartTotal: { value: minorUnits } };
        act(() => root.render(React.cloneElement(paymentMethod.content, props)));
        await advance(200);
      },
      unmount: () => act(() => root.unmount()),
    };
    return view;
  }

  function chooseSavedMethod(method = CARD) {
    el(`${ST_ROOT} ${SELECTORS.method}[data-id="${method.id}"]`).click();
  }

  beforeEach(() => {
    jest.useFakeTimers();
    mockCart.totals.total_price = '15000';
    mockCart.extensions.mercadopago_fast_payments = { cart_total: '15000', amount: '150.00' };
    MPCheckoutProFastPaymentsAb.activeRequest = null;
    MPCheckoutProFastPayments.authorization = null;
  });

  afterEach(() => {
    view?.unmount();
    view = null;
    jest.clearAllTimers();
    jest.useRealTimers();
    removeGlobals();
    ['mpSuperTokenMetrics', 'mpSuperTokenFinalizeBlocks', 'mpHiddenInputDataFromBlocksCheckout'].forEach((name) => delete window[name]);
    document.body.innerHTML = '';
  });

  test('the list is shown in the block, with the host fields of the real template', async () => {
    await mountBlock();

    expect(el(`${ST_ROOT} ${SELECTORS.method}`)).not.toBeNull();
    expect(el('#mercadopago-utilities #authorized_pseudotoken')).not.toBeNull();
    expect(el(SELECTORS.other)).not.toBeNull();
  });

  test('a failed fee update never loads Fast Payments with the previous total', async () => {
    mockExtensionCartUpdate.mockRejectedValueOnce(new Error('fixture fee failure'));
    await mountBlock();
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    expect(el(SELECTORS.host)).toBeNull();
    expect(await view.paymentSetup()).toEqual(expect.objectContaining({ type: RESPONSES.SUCCESS }));
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
  });

  test('a fee answer from an unmounted block cannot release the new block', async () => {
    let finishOld;
    let finishNew;
    mockExtensionCartUpdate.mockImplementationOnce(() => new Promise((resolve) => { finishOld = resolve; }));
    await mountBlock();
    view.unmount();
    view = null;
    mockExtensionCartUpdate.mockImplementationOnce(() => new Promise((resolve) => { finishNew = resolve; }));
    await mountBlock();
    finishOld({ totals: { total_price: '9000' } });
    await advance(200);
    expect(runtime.trigger.loadSuperToken).not.toHaveBeenCalled();
    finishNew(mockCart);
    await advance(200);
    expect(runtime.trigger.loadSuperToken).toHaveBeenCalledTimes(1);
    expect(runtime.trigger.loadSuperToken).toHaveBeenCalledWith('150.00');
  });

  test('an unexpected current finalizer rejection returns a recoverable payment notice', async () => {
    await mountBlock();
    chooseSavedMethod();
    window.mpSuperTokenFinalizeBlocks = jest.fn().mockRejectedValue(new Error('fixture finalizer failure'));
    expect(await view.paymentSetup()).toEqual({
      type: RESPONSES.ERROR, messageContext: 'payments', message: 'Synthetic default payment error',
    });
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
    el(`${SELECTORS.other} button`).click();
    expect(await view.paymentSetup()).toEqual(expect.objectContaining({ type: RESPONSES.SUCCESS }));
  });

  test('an unselected list returns the selection notice without authorizing, then an explicit Other choice can continue', async () => {
    await mountBlock();
    const finalize = jest.spyOn(window, 'mpSuperTokenFinalizeBlocks');

    const rejected = await view.paymentSetup();

    expect(rejected).toEqual({
      type: RESPONSES.ERROR,
      messageContext: 'payments',
      message: 'Select a payment method to complete your purchase.',
    });
    expect(finalize).not.toHaveBeenCalled();
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();

    el(`${SELECTORS.other} button`).click();
    expect(await view.paymentSetup()).toEqual({
      type: RESPONSES.SUCCESS,
      meta: { paymentMethodData: { 'mercadopago_checkout_session[flow_id]': 'flow' } },
    });
    expect(finalize).not.toHaveBeenCalled();
    finalize.mockRestore();
  });

  test('a saved choice with no finalizer stays on the checkout until the buyer explicitly chooses Other', async () => {
    await mountBlock();
    chooseSavedMethod();
    delete window.mpSuperTokenFinalizeBlocks;

    expect(await view.paymentSetup()).toEqual({
      type: RESPONSES.ERROR,
      messageContext: 'payments',
      message: 'Synthetic default payment error',
    });
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();

    el(`${SELECTORS.other} button`).click();
    expect((await view.paymentSetup()).type).toBe(RESPONSES.SUCCESS);
  });

  test.each(['selection', 'unavailable'])('missing runtime copy for %s returns the row fallback message without authorizing', async (reason) => {
    await mountBlock();
    delete window.wc_mercadopago_custom_checkout_params;
    delete window.wc_mercadopago_supertoken_bundle_params;
    if (reason === 'unavailable') {
      chooseSavedMethod();
      delete window.mpSuperTokenFinalizeBlocks;
    }

    expect(await view.paymentSetup()).toEqual({
      type: RESPONSES.ERROR,
      messageContext: 'payments',
      message: PARAMS.default_error_message,
    });
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();

    el(`${SELECTORS.other} button`).click();
    expect((await view.paymentSetup()).type).toBe(RESPONSES.SUCCESS);
  });

  test('WooCommerce disables the payment step during onPaymentSetup: the saved method is still paid with its own proof', async () => {
    const { fieldset, paymentSetup } = await mountBlock();
    chooseSavedMethod();
    // WooCommerce disables the payment step's fieldset while the checkout is processing.
    fieldset.disabled = true;

    const response = await paymentSetup();

    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledWith(CARD.token);
    expect(response.type).toBe(RESPONSES.SUCCESS);
    expect(response.meta.paymentMethodData).toEqual(expect.objectContaining({
      'mercadopago_checkout_session[flow_id]': 'flow',
      'mercadopago_custom[checkout_type]': 'super_token',
      'mercadopago_custom[fast_payments_origin]': 'cho_pro',
      'mercadopago_custom[payment_method_id]': CARD.id,
      'mercadopago_custom[payment_type_id]': 'credit_card',
      'mercadopago_custom[installments]': '1',
      'mercadopago_custom[authorized_pseudotoken]': CARD.token,
    }));
  });

  test('a changed total authorizes and submits the server amount instead of the old host amount', async () => {
    await mountBlock();
    mockCart.totals.total_price = '3113';
    mockCart.extensions.mercadopago_fast_payments = { cart_total: '3113', amount: '15.57' };
    await view.updateTotal(3113);
    chooseSavedMethod();

    expect(runtime.trigger.loadSuperToken).toHaveBeenLastCalledWith('15.57');
    expect(el('#mercadopago-utilities #mp-amount').value).toBe('150.00');
    const result = await view.paymentSetup();
    expect(result.type).toBe(RESPONSES.SUCCESS);
    expect(result.meta.paymentMethodData['mercadopago_custom[amount]']).toBe('15.57');
  });

  test('an authorization that ends without a proof is not sent, even with the payment step disabled', async () => {
    const { fieldset, paymentSetup } = await mountBlock();
    chooseSavedMethod();
    el('#authorized_pseudotoken').value = OTHER_CARD.token;
    runtime.state.authorization = 'expired';
    fieldset.disabled = true;

    const response = await paymentSetup();

    expect(response).toEqual(expect.objectContaining({ type: RESPONSES.ERROR, messageContext: 'payments' }));
    expect(el('#authorized_pseudotoken').value).toBe('');
    // A new Super Token session with the selection kept, as the server rejection used to trigger.
    expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(true);

    // The next submit authenticates again and is paid.
    runtime.state.authorization = 'authorize';
    const next = await paymentSetup();
    expect(next.type).toBe(RESPONSES.SUCCESS);
    expect(next.meta.paymentMethodData['mercadopago_custom[authorized_pseudotoken]']).toBe(CARD.token);
  });

  test('a rejection of the current attempt resets the list as in the card block', async () => {
    const { paymentSetup } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'reject';

    const response = await paymentSetup();

    expect(response).toEqual({ type: RESPONSES.ERROR });
    expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledTimes(1);
    expect(runtime.trigger.setLastException).toHaveBeenCalledTimes(1);
  });

  test('a late rejection after the block unmounts does not reset the shared runtime', async () => {
    const { paymentSetup, unmount } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'pending';
    const pending = paymentSetup();
    await drain();

    unmount();
    view = null;
    runtime.state.rejectAuthorization();
    const response = await pending;

    expect(response.type).toBe(RESPONSES.ERROR);
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(runtime.trigger.setLastException).not.toHaveBeenCalled();
    expect(window.mpSuperTokenErrorHandler.handleError).not.toHaveBeenCalled();
  });

  test('a late authorization after the block unmounts is dropped without touching the shared runtime', async () => {
    const { paymentSetup, unmount } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'pending';
    const pending = paymentSetup();
    await drain();

    unmount();
    view = null;
    runtime.state.resolveAuthorization();

    await expect(pending).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(runtime.authenticator.setSuperTokenValidation).not.toHaveBeenCalled();
  });

  test('a late proof of an earlier submit is not sent with a newer submit that ends without one', async () => {
    const { paymentSetup } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'pending';
    const first = paymentSetup();
    await drain();
    const completeFirst = runtime.state.resolveAuthorization;

    const second = paymentSetup();
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);

    completeFirst();
    await expect(first).resolves.toEqual({ type: RESPONSES.ERROR });
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(2);
    runtime.state.resolveAuthorization({ proof: false });

    expect(await second).toEqual(expect.objectContaining({ type: RESPONSES.ERROR, messageContext: 'payments' }));
    expect(el('#authorized_pseudotoken').value).toBe('');
  });

  test.each(['changed-buyer@example.test', '', 'invalid-email'])('an e-mail changed to %s during authorization invalidates the Checkout Pro attempt despite unchanged billing props', async (email) => {
    const input = document.createElement('input');
    Object.assign(input, { id: 'email', type: 'email', value: 'buyer@example.test' });
    document.body.appendChild(input);
    const { paymentSetup } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'pending';
    const pending = paymentSetup();
    await drain();

    input.value = email;
    runtime.state.resolveAuthorization();

    await expect(pending).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(runtime.authenticator.setSuperTokenValidation).not.toHaveBeenCalled();

    input.value = 'buyer@example.test';
    runtime.state.authorization = 'authorize';
    const next = await paymentSetup();
    expect(next.type).toBe(RESPONSES.SUCCESS);
    expect(next.meta.paymentMethodData['mercadopago_custom[authorized_pseudotoken]']).toBe(CARD.token);
  });

  test('an e-mail change while the security code is pending stops authorization before its SDK call', async () => {
    const input = document.createElement('input');
    Object.assign(input, { id: 'email', type: 'email', value: 'buyer@example.test' });
    document.body.appendChild(input);
    const { paymentSetup } = await mountBlock();
    chooseSavedMethod();
    let resolveSecurityCode;
    runtime.methods.updateSecurityCode.mockImplementationOnce(() => new Promise((resolve) => { resolveSecurityCode = resolve; }));
    const pending = paymentSetup();
    await drain();

    input.value = 'changed-buyer@example.test';
    resolveSecurityCode();

    await expect(pending).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
  });

  test('a late rejection after a newer submit does not reset it, and the newer submit is paid', async () => {
    const { paymentSetup } = await mountBlock();
    chooseSavedMethod();
    runtime.state.authorization = 'pending';
    const first = paymentSetup();
    await drain();
    const rejectFirst = runtime.state.rejectAuthorization;

    const second = paymentSetup();
    await drain();
    rejectFirst();
    await expect(first).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(runtime.trigger.setLastException).not.toHaveBeenCalled();

    // The newer submit waited for the first authorization before calling the SDK.
    await drain();
    runtime.state.resolveAuthorization();
    const response = await second;
    expect(response.type).toBe(RESPONSES.SUCCESS);
    expect(response.meta.paymentMethodData['mercadopago_custom[authorized_pseudotoken]']).toBe(CARD.token);
  });
});
