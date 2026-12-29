/**
 * Saved-method (Super Token) payments of the card block, end to end on the client: the real block
 * (assets/js/blocks/custom.block.js), the real Blocks finalizer (BlocksCheckout +
 * FinalizeSuperTokenPayment, as the Super Token bundle publishes it) or the block's own fallback flow
 * when the bundle is absent, and the hidden fields of the real card template (custom-checkout.php).
 *
 * Only the WordPress/WooCommerce packages and the SDK side of the Super Token runtime
 * (checkout-pro-fast-payments-fixture.js) are simulated. The payment step's fieldset is disabled
 * during onPaymentSetup, as WooCommerce does (PR #1517 review).
 */
const fs = require('fs');
const path = require('path');
const React = require('react');
const { createRoot } = require('react-dom/client');
const { act } = require('react');
const { BlocksCheckout } = require('@super-token/adapters/checkout/BlocksCheckout');
const { FinalizeSuperTokenPayment } = require('@super-token/useCases/FinalizeSuperTokenPayment');
const { MPSuperTokenErrorCodes } = require('@super-token/core/checkoutSession/ErrorClassification');
const { STORED_METHODS, createRuntime } = require('../checkouts/basic/checkout-pro-fast-payments-fixture');

const ROOT = path.resolve(__dirname, '../../..');
const RESPONSES = { SUCCESS: 'success', ERROR: 'error', FAIL: 'fail' };
const CARD = STORED_METHODS[0];
const OTHER_CARD = STORED_METHODS[1];
const DEFAULT_ERROR_MESSAGE = 'Synthetic default payment error';

/** The template's #mercadopago-utilities block, with the values the server writes. */
function utilitiesMarkup() {
  const template = fs.readFileSync(path.join(ROOT, 'templates/public/checkouts/custom-checkout.php'), 'utf8');
  const block = template.match(/<div id="mercadopago-utilities"[\s\S]*?<\/div>/)[0];
  return block
    .replace(/<\?php\s+echo\s+esc_textarea\(\$amount\);\s*\?>/g, '150.00')
    .replace(/<\?php\s+echo\s+esc_textarea\(\$currency_ratio\);\s*\?>/g, '1')
    .replace(/<\?php[\s\S]*?\?>/g, '');
}

const mockRegisterPaymentMethod = jest.fn();
const mockHasValidationErrors = jest.fn(() => false);
let mockFastPaymentsAmount = '150.00';
const mockSettings = {
  title: 'Card',
  supports: ['products'],
  params: { icon: 'card.svg', currencyRatio: 1, content: `<div class="mp-checkout-custom-container">${utilitiesMarkup()}</div>` },
};

jest.mock('@wordpress/element', () => require('react'), { virtual: true });
jest.mock('@wordpress/html-entities', () => ({ decodeEntities: (value) => value }), { virtual: true });
jest.mock('@woocommerce/blocks-registry', () => ({
  registerPaymentMethod: (method) => mockRegisterPaymentMethod(method),
}), { virtual: true });
jest.mock('@woocommerce/blocks-checkout', () => ({
  extensionCartUpdate: () => Promise.resolve({ totals: { total_price: 15000 } }),
}), { virtual: true });
jest.mock('@woocommerce/settings', () => ({ getSetting: () => mockSettings }), { virtual: true });
jest.mock('@woocommerce/block-data', () => ({ VALIDATION_STORE_KEY: 'validation' }), { virtual: true });
jest.mock('@wordpress/data', () => ({
  select: () => ({ hasValidationErrors: () => mockHasValidationErrors() }),
  useSelect: (get) => get(() => ({ getCartData: () => ({
    extensions: { mercadopago_fast_payments: { cart_total: '15000', amount: mockFastPaymentsAmount } },
  }) })),
}), { virtual: true });

const drain = async () => {
  for (let i = 0; i < 100; i += 1) await Promise.resolve();
};

let paymentMethod;

beforeAll(() => {
  global.React = React;
  global.IS_REACT_ACT_ENVIRONMENT = true;
  global.MPSuperTokenErrorCodes = MPSuperTokenErrorCodes;
  require('../../../assets/js/blocks/custom.block.js');
  paymentMethod = mockRegisterPaymentMethod.mock.calls[0][0];
});

afterAll(() => {
  delete global.React;
  delete global.IS_REACT_ACT_ENVIRONMENT;
  delete global.MPSuperTokenErrorCodes;
});

const FLOWS = {
  // The Super Token bundle published its finalizer.
  finalizer: () => {
    window.mpSuperTokenFinalizeBlocks = (input) => new BlocksCheckout({ finalize: new FinalizeSuperTokenPayment(), ...input }).finalize();
  },
  // The bundle is absent: the block's own fallback flow.
  fallback: () => {
    delete window.mpSuperTokenFinalizeBlocks;
  },
};

describe.each(Object.keys(FLOWS))('card block Super Token payment (%s flow)', (flow) => {
  let runtime;
  let view;

  const el = (selector) => document.querySelector(selector);

  async function mountBlock() {
    runtime = createRuntime({ target: '#no-list-in-this-suite' });
    Object.assign(runtime.methods, {
      hideSuperTokenError: jest.fn(),
      forceShowValidationErrors: jest.fn(),
      selectLastPaymentMethodChoosen: jest.fn(),
    });
    window.mpSuperTokenPaymentMethods = runtime.methods;
    window.mpSuperTokenAuthenticator = runtime.authenticator;
    window.mpSuperTokenTriggerHandler = runtime.trigger;
    window.mpSuperTokenErrorHandler = { handleError: jest.fn() };
    window.mpSuperTokenMetrics = { registerClickOnPlaceOrderButton: jest.fn(), sendMetric: jest.fn() };
    window.mpCustomCheckoutHandler = { cardForm: { removeLoadSpinner: jest.fn() } };
    window.mpHiddenInputDataFromBlocksCheckout = { external: 'preserved' };
    window.wc_mercadopago_custom_checkout_params = { error_messages: { default: DEFAULT_ERROR_MESSAGE } };
    window.sendMetric = jest.fn();
    FLOWS[flow]();

    const fieldset = document.createElement('fieldset');
    document.body.appendChild(fieldset);
    const root = createRoot(fieldset);
    let setup;
    const props = {
      activePaymentMethod: 'woo-mercado-pago-custom',
      checkoutStatus: { isIdle: true },
      billing: { cartTotal: { value: 15000 }, currency: { minorUnit: 2 } },
      eventRegistration: {
        onPaymentSetup: jest.fn((callback) => { setup = callback; return jest.fn(); }),
        onCheckoutSuccess: jest.fn(() => jest.fn()),
        onCheckoutFail: jest.fn(() => jest.fn()),
      },
      emitResponse: { responseTypes: RESPONSES, noticeContexts: { CHECKOUT: 'checkout', PAYMENTS: 'payments' } },
      onSubmit: jest.fn(),
    };
    await act(async () => root.render(React.cloneElement(paymentMethod.content, props)));
    // The runtime renders the saved methods and writes the Super Token checkout type.
    el('#mp_checkout_type').value = 'super_token';

    view = {
      fieldset,
      // WooCommerce disables the payment step's fieldset while onPaymentSetup runs.
      setup: () => {
        fieldset.disabled = true;
        return setup();
      },
      refreshQuote: async (amount) => {
        mockFastPaymentsAmount = amount;
        await act(async () => root.render(React.cloneElement(paymentMethod.content, props)));
      },
      unmount: async () => {
        await act(async () => root.unmount());
      },
    };
    return view;
  }

  beforeEach(() => {
    mockFastPaymentsAmount = '150.00';
    mockHasValidationErrors.mockReturnValue(false);
  });

  afterEach(async () => {
    if (view) await view.unmount();
    view = null;
    [
      'mpSuperTokenPaymentMethods', 'mpSuperTokenAuthenticator', 'mpSuperTokenTriggerHandler', 'mpSuperTokenErrorHandler',
      'mpSuperTokenMetrics', 'mpSuperTokenFinalizeBlocks', 'mpCustomCheckoutHandler', 'mpHiddenInputDataFromBlocksCheckout',
      'wc_mercadopago_custom_checkout_params', 'sendMetric',
    ].forEach((name) => delete window[name]);
    document.body.innerHTML = '';
  });

  test('pays the chosen saved card with its own proof while the payment step is disabled', async () => {
    mockFastPaymentsAmount = '160.00';
    const { setup } = await mountBlock();
    el('#mp-amount').dataset.mpFastPaymentsBlocksAmount = '160.00';
    runtime.select(CARD);

    const response = await setup();

    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledWith(CARD.token);
    expect(response.type).toBe(RESPONSES.SUCCESS);
    expect(response.meta.paymentMethodData).toEqual(expect.objectContaining({
      external: 'preserved',
      'mercadopago_custom[checkout_type]': 'super_token',
      'mercadopago_custom[amount]': '160.00',
      'mercadopago_custom[payment_method_id]': CARD.id,
      'mercadopago_custom[payment_type_id]': 'credit_card',
      'mercadopago_custom[installments]': '1',
      'mercadopago_custom[authorized_pseudotoken]': CARD.token,
    }));
    expect(el('#mp-amount').value).toBe('150.00');
  });

  test('card A authorized, its checkout failed and card B ends without a proof: B is not sent with the proof of A', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    expect((await setup()).type).toBe(RESPONSES.SUCCESS);
    expect(el('#authorized_pseudotoken').value).toBe(CARD.token);

    runtime.select(OTHER_CARD);
    runtime.state.authorization = 'expired';
    const response = await setup();

    expect(runtime.authenticator.authorizePayment).toHaveBeenLastCalledWith(OTHER_CARD.token);
    expect(response).toEqual({ type: RESPONSES.ERROR, messageContext: 'payments', message: DEFAULT_ERROR_MESSAGE });
    expect(el('#authorized_pseudotoken').value).toBe('');
    expect(runtime.authenticator.setSuperTokenValidation).toHaveBeenLastCalledWith(false);
    expect(window.mpCustomCheckoutHandler.cardForm.removeLoadSpinner).toHaveBeenCalled();
    // A new Super Token session with the selection kept, as the server rejection used to trigger.
    expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(true);

    // The next submit authenticates again and is paid with card B's own proof.
    runtime.state.authorization = 'authorize';
    const next = await setup();
    expect(next.type).toBe(RESPONSES.SUCCESS);
    expect(next.meta.paymentMethodData['mercadopago_custom[authorized_pseudotoken]']).toBe(OTHER_CARD.token);
  });

  test('a rejection of the current attempt resets the list, as before', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'reject';

    expect(await setup()).toEqual({ type: RESPONSES.ERROR });
    expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(true);
    expect(runtime.trigger.setLastException).toHaveBeenCalledTimes(1);
  });

  test('no saved method selected still resets the list, as before', async () => {
    const { setup } = await mountBlock();

    expect(await setup()).toEqual({ type: RESPONSES.ERROR });
    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
    expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(false);
    expect(runtime.trigger.setLastException).toHaveBeenCalledTimes(1);
  });

  test('a late rejection after the block unmounts does not reset the shared runtime', async () => {
    const { setup, unmount } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const pending = setup();
    await drain();

    await unmount();
    view = null;
    runtime.state.rejectAuthorization();

    expect((await pending).type).toBe(RESPONSES.ERROR);
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(runtime.trigger.setLastException).not.toHaveBeenCalled();
    expect(window.mpSuperTokenErrorHandler.handleError).not.toHaveBeenCalled();
    expect(runtime.authenticator.setSuperTokenValidation).not.toHaveBeenCalledWith(false);
  });

  test('a late authorization after the block unmounts is dropped quietly', async () => {
    const { setup, unmount } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const pending = setup();
    await drain();

    await unmount();
    view = null;
    runtime.state.resolveAuthorization();

    expect(await pending).toEqual({ type: RESPONSES.ERROR });
    expect(runtime.authenticator.setSuperTokenValidation).not.toHaveBeenCalled();
  });

  describe('amount guard before authorization', () => {
    const expectRejectedWithoutAuthorization = (response) => {
      expect(response).toEqual({ type: RESPONSES.ERROR, messageContext: 'payments', message: DEFAULT_ERROR_MESSAGE });
      expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
      expect(runtime.authenticator.setSuperTokenValidation).toHaveBeenCalledWith(false);
      expect(runtime.trigger.resetSuperTokenOnError).toHaveBeenCalledWith(true);
    };

    test('without a server amount for the current cart the saved method is not authorized', async () => {
      mockFastPaymentsAmount = null;
      const { setup } = await mountBlock();
      runtime.select(CARD);

      expectRejectedWithoutAuthorization(await setup());
    });

    test('a submitted amount that differs from the server amount is not authorized', async () => {
      const { setup } = await mountBlock();
      el('#mp-amount').dataset.mpFastPaymentsBlocksAmount = '140.00';
      runtime.select(CARD);

      expectRejectedWithoutAuthorization(await setup());
    });

    test('an SDK amount that differs from the server amount is not authorized', async () => {
      const { setup } = await mountBlock();
      el('#mp-amount').dataset.mpFastPaymentsBlocksAmount = '150.00';
      runtime.authenticator.getAmountUsed = jest.fn(() => '140.00');
      runtime.select(CARD);

      expectRejectedWithoutAuthorization(await setup());
    });
  });

  test('a changed server amount invalidates a pending authorization before the form finishes reloading', async () => {
    const { setup, refreshQuote } = await mountBlock();
    el('#mp-amount').dataset.mpFastPaymentsBlocksAmount = '150.00';
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const pending = setup();
    await drain();

    await refreshQuote('160.00');
    expect(el('#mp-amount').dataset.mpFastPaymentsBlocksAmount).toBe('150.00');
    runtime.state.resolveAuthorization();

    expect(await pending).toEqual({ type: RESPONSES.ERROR });
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
  });

  test('a late rejection after a newer submit does not reset it, and the newer submit is paid', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const first = setup();
    await drain();
    const rejectFirst = runtime.state.rejectAuthorization;

    const second = setup();
    await drain();
    rejectFirst();
    expect((await first).type).toBe(RESPONSES.ERROR);
    expect(runtime.trigger.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(runtime.trigger.setLastException).not.toHaveBeenCalled();

    // The newer submit waited for the first authorization before calling the SDK.
    await drain();
    runtime.state.resolveAuthorization();
    const response = await second;
    expect(response.type).toBe(RESPONSES.SUCCESS);
    expect(response.meta.paymentMethodData['mercadopago_custom[authorized_pseudotoken]']).toBe(CARD.token);
  });

  test('a late proof of an earlier submit is not sent with a newer submit that ends without one', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const first = setup();
    await drain();
    const completeFirst = runtime.state.resolveAuthorization;

    const second = setup();
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(1);

    completeFirst();
    expect((await first).type).toBe(RESPONSES.ERROR);
    await drain();
    expect(runtime.authenticator.authorizePayment).toHaveBeenCalledTimes(2);
    runtime.state.resolveAuthorization({ proof: false });

    expect(await second).toEqual({ type: RESPONSES.ERROR, messageContext: 'payments', message: DEFAULT_ERROR_MESSAGE });
    expect(el('#authorized_pseudotoken').value).toBe('');
  });

  test('the buyer picks another card while the authorization runs: the late completion is not sent', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    runtime.state.authorization = 'pending';
    const pending = setup();
    await drain();

    runtime.select(OTHER_CARD);
    runtime.state.resolveAuthorization();

    expect(await pending).toEqual({ type: RESPONSES.ERROR });
  });

  test('field errors keep the WooCommerce validation outcome without an authorization', async () => {
    const { setup } = await mountBlock();
    runtime.select(CARD);
    mockHasValidationErrors.mockReturnValue(true);

    const response = await setup();

    expect(runtime.authenticator.authorizePayment).not.toHaveBeenCalled();
    expect(response.type).toBe(RESPONSES.SUCCESS);
    expect(runtime.methods.selectLastPaymentMethodChoosen).toHaveBeenCalled();
  });
});
