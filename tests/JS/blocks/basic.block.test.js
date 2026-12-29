/**
 * Unit tests for the Checkout Pro Blocks source (assets/js/blocks/basic.block.js): the regular
 * Checkout Pro block and its Fast Payments wiring (content, payment setup, 3DS and failure).
 *
 * The Fast Payments controller has its own suite (helpers/checkout-pro-fast-payments.helper.test.js),
 * so it is replaced here by a recording double. WordPress/WooCommerce packages are not installed,
 * so they are virtual modules backed by the real React renderer, as in pix.block.test.js.
 */
const React = require('react');
const { createRoot } = require('react-dom/client');
const { act } = require('react');

const fastPaymentsParams = {
  enabled: true,
  host: '<div id="mercadopago-utilities"><input type="hidden" name="mercadopago_custom[checkout_type]" value="super_token" /></div>',
  currency_ratio: 1,
  loading_text: 'Loading your payment methods',
  other_title: 'Other payment methods',
};
const mockSettings = {
  title: 'Checkout Pro',
  supports: ['products'],
  params: {
    content: '<div id="mp-checkout-pro-root">Checkout Pro</div>',
    icon: 'mp.png',
    fee_title: '',
    fast_payments: fastPaymentsParams,
  },
};
const mockRegisterPaymentMethod = jest.fn();
const mockExtensionCartUpdate = jest.fn();
const mockHasValidationErrors = jest.fn(() => false);
let mockAmount = { cart_total: '1234', amount: '12.34' };
const mockControllers = [];

jest.mock('@wordpress/element', () => require('react'), { virtual: true });
jest.mock('@wordpress/html-entities', () => ({ decodeEntities: (value) => value }), { virtual: true });
jest.mock('@wordpress/data', () => ({
  select: () => ({ hasValidationErrors: () => mockHasValidationErrors() }),
  useSelect: (get) => get(() => ({ getCartData: () => ({
    extensions: { mercadopago_fast_payments: mockAmount },
  }) })),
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
jest.mock('../../../assets/js/blocks/helpers/checkout-pro-fast-payments.helper', () => ({
  MPCheckoutProFastPaymentsBlocks: jest.fn().mockImplementation((options) => {
    const controller = {
      options,
      state: { handingOff: false },
      start: jest.fn(),
      destroy: jest.fn(),
      setAmount: jest.fn(),
      onFeesApplied: jest.fn(),
      setEmail: jest.fn(),
      shouldPayWithFastPayments: jest.fn(() => false),
      paymentMethodData: jest.fn(() => ({ 'mercadopago_custom[checkout_type]': 'super_token' })),
      onFastPaymentsSubmitted: jest.fn(),
      onCheckoutProSubmitted: jest.fn(),
      resetSubmission: jest.fn(),
      // The attempt binding has its own tests in the controller suite.
      beginAttempt: jest.fn(() => ({ synthetic: 'attempt' })),
      attemptAuthenticator: jest.fn((attempt, authenticator) => authenticator && { boundTo: attempt, authenticator }),
      hasAttemptProof: jest.fn(() => true),
      isCurrentAttempt: jest.fn(() => true),
      attemptErrorHandlers: jest.fn((attempt, triggerHandler, errorHandler) => ({
        triggerHandler: { boundTo: attempt, triggerHandler },
        errorHandler: { boundTo: attempt, errorHandler },
      })),
    };
    mockControllers.push(controller);
    return controller;
  }),
}));

const RESPONSES = { SUCCESS: 'success', ERROR: 'error', FAIL: 'fail' };

let paymentMethod;

beforeAll(() => {
  // The Blocks transform uses the classic JSX runtime (React.createElement).
  global.React = React;
  global.IS_REACT_ACT_ENVIRONMENT = true;
  require('../../../assets/js/blocks/basic.block.js');
  paymentMethod = mockRegisterPaymentMethod.mock.calls[0][0];
});

afterAll(() => {
  delete global.React;
  delete global.IS_REACT_ACT_ENVIRONMENT;
});

beforeEach(() => {
  mockAmount = { cart_total: '1234', amount: '12.34' };
  mockControllers.length = 0;
  mockHasValidationErrors.mockReturnValue(false);
  window.sendMetric = jest.fn();
  window.mpHiddenInputDataFromBlocksCheckout = { 'mercadopago_checkout_session[flow_id]': 'flow' };
});

afterEach(() => {
  [
    'sendMetric',
    'mpHiddenInputDataFromBlocksCheckout',
    'mpSuperTokenFinalizeBlocks',
    'mpSuperTokenPaymentMethods',
    'mpSuperTokenAuthenticator',
    'mpSuperTokenMetrics',
    'mpSuperTokenTriggerHandler',
    'mpSuperTokenErrorHandler',
    'mpCustomCheckoutHandler',
    'MPCheckoutErrorDispatcher',
  ].forEach((name) => delete window[name]);
  document.body.innerHTML = '';
});

function render(element, overrides = {}) {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  const props = {
    billing: { cartTotal: { value: 1234 }, currency: { minorUnit: 2 }, billingAddress: { email: 'buyer@example.test' } },
    eventRegistration: {
      onPaymentSetup: jest.fn(() => jest.fn()),
      onCheckoutSuccess: jest.fn(() => jest.fn()),
      onCheckoutFail: jest.fn(() => jest.fn()),
    },
    emitResponse: { responseTypes: RESPONSES, noticeContexts: { PAYMENTS: 'payments' } },
    ...overrides,
  };
  act(() => root.render(React.cloneElement(element, props)));

  return {
    container,
    props,
    controller: () => mockControllers[mockControllers.length - 1],
    paymentSetup: () => props.eventRegistration.onPaymentSetup.mock.calls[0][0],
    checkoutSuccess: () => props.eventRegistration.onCheckoutSuccess.mock.calls[0][0],
    checkoutFail: () => props.eventRegistration.onCheckoutFail.mock.calls[0][0],
    rerender: (next) => act(() => root.render(React.cloneElement(element, { ...props, ...next }))),
    unmount: () => act(() => root.unmount()),
  };
}

const checkoutProResponse = {
  type: RESPONSES.SUCCESS,
  meta: { paymentMethodData: { 'mercadopago_checkout_session[flow_id]': 'flow' } },
};

describe('Checkout Pro block with Fast Payments', () => {
  it('renders the loader, the Checkout Pro content and the Super Token host', () => {
    const view = render(paymentMethod.content);
    const blockRoot = view.container.querySelector('.mp-fp-cho-pro-blocks');

    // Announced through visually hidden text inside role="status".
    expect(blockRoot.querySelector('.mp-fp-cho-pro-loader[role="status"] .mp-fp-cho-pro-loader__text').textContent)
      .toBe('Loading your payment methods');
    expect(blockRoot.querySelector('.mp-fp-cho-pro-blocks__checkout-pro #mp-checkout-pro-root')).not.toBeNull();
    expect(blockRoot.querySelector('[data-fp-cho-pro-host] > #mp-checkout-super-token-root #mercadopago-utilities')).not.toBeNull();
    view.unmount();
  });

  it('starts the decision with the cart amount and e-mail, follows their changes and stops on unmount', () => {
    const view = render(paymentMethod.content);
    const controller = view.controller();

    expect(controller.options.root).toBe(view.container.querySelector('.mp-fp-cho-pro-blocks'));
    expect(controller.options.params).toBe(fastPaymentsParams);
    // The total still carries the previous row's fees until the cart update below answers.
    expect(controller.start).toHaveBeenCalledWith({ amount: '12.34', email: 'buyer@example.test', feesApplied: false });

    mockAmount = { cart_total: '1500', amount: '15.00' };
    view.rerender({
      billing: { cartTotal: { value: 1500 }, currency: { minorUnit: 2 }, billingAddress: { email: 'new@example.test' } },
    });
    expect(controller.setAmount).toHaveBeenLastCalledWith('15.00');
    expect(controller.setEmail).toHaveBeenLastCalledWith('new@example.test');

    view.unmount();
    expect(controller.destroy).toHaveBeenCalledTimes(1);
  });

  it('a cart total it cannot format is passed as no amount', () => {
    const view = render(paymentMethod.content, { billing: { cartTotal: { value: 12.5 }, currency: { minorUnit: 2 } } });

    expect(view.controller().start).toHaveBeenCalledWith({ amount: null, email: '', feesApplied: false });
    view.unmount();
  });

  it('hands the controller the cart total with this block\'s fees once the cart update answers', async () => {
    mockExtensionCartUpdate.mockResolvedValueOnce({
      totals: { total_price: '1100' },
      extensions: { mercadopago_fast_payments: { cart_total: '1100', amount: '11.00' } },
    });
    const view = render(paymentMethod.content);
    await act(async () => {});

    expect(mockExtensionCartUpdate).toHaveBeenCalledWith(expect.objectContaining({ data: { action: 'add', gateway: 'woo-mercado-pago-basic' } }));
    expect(view.controller().onFeesApplied).toHaveBeenCalledWith('11.00');
    view.unmount();
  });

  it('lets the decision go on with the latest amount when the cart update fails', async () => {
    mockExtensionCartUpdate.mockRejectedValueOnce(new Error('synthetic cart update failure'));
    const view = render(paymentMethod.content);
    await act(async () => {});

    expect(view.controller().onFeesApplied).toHaveBeenCalledWith(null);
    view.unmount();
  });

  it('keeps the Checkout Pro redirect when no saved method is chosen', async () => {
    const view = render(paymentMethod.content);

    await expect(view.paymentSetup()()).resolves.toEqual(checkoutProResponse);
    // Every submit starts without a saved-method payment in flight.
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    expect(view.controller().onCheckoutProSubmitted).toHaveBeenCalled();
    view.unmount();
  });

  it('refuses a submit without a choice in the payments notice and reports why it was refused', async () => {
    const view = render(paymentMethod.content);
    const controller = view.controller();
    // The row's refusal and message have their own tests in the controller suite.
    controller.submissionError = jest.fn(() => 'selection');
    controller.submissionErrorMessage = jest.fn(() => 'Select a payment method to complete your purchase.');
    controller.reportSubmissionBlocked = jest.fn();

    await expect(view.paymentSetup()()).resolves.toEqual({
      type: RESPONSES.ERROR,
      messageContext: 'payments',
      message: 'Select a payment method to complete your purchase.',
    });
    expect(controller.reportSubmissionBlocked).toHaveBeenCalledWith('selection');
    expect(controller.onCheckoutProSubmitted).not.toHaveBeenCalled();
    expect(controller.shouldPayWithFastPayments).not.toHaveBeenCalled();
    view.unmount();
  });

  it('pays a chosen saved method with the card block finalizer and sends the hidden fields', async () => {
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => ({ type: RESPONSES.SUCCESS }));
    window.mpSuperTokenPaymentMethods = { hideSuperTokenError: jest.fn() };
    window.mpSuperTokenAuthenticator = {};
    window.mpSuperTokenMetrics = {};
    window.mpSuperTokenTriggerHandler = {};
    window.mpSuperTokenErrorHandler = {};
    const view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);

    const response = await view.paymentSetup()();

    expect(response).toEqual({
      type: RESPONSES.SUCCESS,
      meta: {
        paymentMethodData: {
          'mercadopago_checkout_session[flow_id]': 'flow',
          'mercadopago_custom[checkout_type]': 'super_token',
        },
      },
    });
    const deps = window.mpSuperTokenFinalizeBlocks.mock.calls[0][0];
    const controller = view.controller();
    expect(deps.paymentMethods).toBe(window.mpSuperTokenPaymentMethods);
    // The runtime authenticator, bound to this submit's attempt, whose proof is checked before sending.
    expect(controller.beginAttempt).toHaveBeenCalledTimes(1);
    expect(controller.attemptAuthenticator).toHaveBeenCalledWith({ synthetic: 'attempt' }, window.mpSuperTokenAuthenticator);
    expect(deps.authenticator).toEqual({ boundTo: { synthetic: 'attempt' }, authenticator: window.mpSuperTokenAuthenticator });
    expect(controller.hasAttemptProof).toHaveBeenCalledWith({ synthetic: 'attempt' });
    expect(deps.metrics).toBe(window.mpSuperTokenMetrics);
    // The error effects are bound to the same attempt (the integration suite runs them for real).
    expect(controller.attemptErrorHandlers).toHaveBeenCalledWith(
      { synthetic: 'attempt' }, window.mpSuperTokenTriggerHandler, window.mpSuperTokenErrorHandler,
    );
    expect(deps.triggerHandler).toEqual({ boundTo: { synthetic: 'attempt' }, triggerHandler: window.mpSuperTokenTriggerHandler });
    expect(deps.errorHandler).toEqual({ boundTo: { synthetic: 'attempt' }, errorHandler: window.mpSuperTokenErrorHandler });
    expect(deps.emitResponse).toBe(view.props.emitResponse);
    expect(deps.hasValidationErrors()).toBe(false);
    expect(deps.removeLoader()).toBeUndefined();
    expect(window.mpSuperTokenPaymentMethods.hideSuperTokenError).toHaveBeenCalled();
    expect(view.controller().onFastPaymentsSubmitted).toHaveBeenCalled();
    expect(view.controller().onCheckoutProSubmitted).not.toHaveBeenCalled();
    view.unmount();
  });

  it('returns the finalizer error without submitting', async () => {
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => ({ type: RESPONSES.ERROR }));
    const view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);

    await expect(view.paymentSetup()()).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(view.controller().onFastPaymentsSubmitted).not.toHaveBeenCalled();
    view.unmount();
  });

  it('does not send the saved method when the buyer switches to other methods during the authorization', async () => {
    let view;
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => {
      view.controller().shouldPayWithFastPayments.mockReturnValue(false);
      return { type: RESPONSES.SUCCESS };
    });
    view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);

    await expect(view.paymentSetup()()).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(view.controller().onFastPaymentsSubmitted).not.toHaveBeenCalled();
    view.unmount();
  });

  it('does not send a saved method without the proof of this attempt (e.g. an expired simplified authentication)', async () => {
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => ({ type: RESPONSES.SUCCESS }));
    window.mpSuperTokenAuthenticator = { setSuperTokenValidation: jest.fn() };
    window.mpSuperTokenTriggerHandler = { resetSuperTokenOnError: jest.fn() };
    window.wc_mercadopago_custom_checkout_params = { error_messages: { default: 'Synthetic default payment error' } };
    const view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);
    view.controller().hasAttemptProof.mockReturnValue(false);

    await expect(view.paymentSetup()()).resolves.toEqual({
      type: RESPONSES.ERROR,
      messageContext: 'payments',
      message: 'Synthetic default payment error',
    });
    expect(window.mpSuperTokenAuthenticator.setSuperTokenValidation).toHaveBeenCalledWith(false);
    expect(window.mpSuperTokenTriggerHandler.resetSuperTokenOnError).toHaveBeenCalledWith(true);
    expect(view.controller().onFastPaymentsSubmitted).not.toHaveBeenCalled();
    delete window.wc_mercadopago_custom_checkout_params;
    view.unmount();
  });

  it('drops an obsolete attempt quietly, without touching the shared runtime', async () => {
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => ({ type: RESPONSES.SUCCESS }));
    window.mpSuperTokenAuthenticator = { setSuperTokenValidation: jest.fn() };
    const view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);
    view.controller().hasAttemptProof.mockReturnValue(false);
    view.controller().isCurrentAttempt.mockReturnValue(false);
    window.mpSuperTokenTriggerHandler = { resetSuperTokenOnError: jest.fn() };

    await expect(view.paymentSetup()()).resolves.toEqual({ type: RESPONSES.ERROR });
    expect(window.mpSuperTokenAuthenticator.setSuperTokenValidation).not.toHaveBeenCalled();
    expect(window.mpSuperTokenTriggerHandler.resetSuperTokenOnError).not.toHaveBeenCalled();
    expect(view.controller().onFastPaymentsSubmitted).not.toHaveBeenCalled();
    view.unmount();
  });

  it('does not count a submit that WooCommerce blocks on field validation', async () => {
    window.mpSuperTokenFinalizeBlocks = jest.fn(async () => ({ type: RESPONSES.SUCCESS }));
    mockHasValidationErrors.mockReturnValue(true);
    const view = render(paymentMethod.content);
    view.controller().shouldPayWithFastPayments.mockReturnValue(true);

    await view.paymentSetup()();
    expect(view.controller().onFastPaymentsSubmitted).not.toHaveBeenCalled();
    view.unmount();
  });

  it('runs the 3DS challenge of a saved-method payment, as the card block', async () => {
    window.mpCustomCheckoutHandler = { threeDSHandler: { load3DSFlow: jest.fn() } };
    const view = render(paymentMethod.content);
    view.controller().state.handingOff = true;

    const pending = view.checkoutSuccess()({
      processingResponse: { paymentStatus: 'success', paymentDetails: { three_ds_flow: true, last_four_digits: '4705' } },
    });
    expect(window.mpCustomCheckoutHandler.threeDSHandler.load3DSFlow).toHaveBeenCalledWith('4705');
    window.dispatchEvent(new CustomEvent('completed_3ds', { detail: {} }));

    await expect(pending).resolves.toEqual({ type: RESPONSES.SUCCESS });
    view.unmount();
  });

  it('fails the checkout when the 3DS challenge fails', async () => {
    window.mpCustomCheckoutHandler = { threeDSHandler: { load3DSFlow: jest.fn() } };
    const view = render(paymentMethod.content);
    view.controller().state.handingOff = true;

    const pending = view.checkoutSuccess()({
      processingResponse: { paymentDetails: { three_ds_flow: true, last_four_digits: '4705' } },
    });
    window.dispatchEvent(new CustomEvent('completed_3ds', { detail: { error: 'challenge failed' } }));

    await expect(pending).resolves.toEqual({ type: RESPONSES.FAIL, message: 'challenge failed', messageContext: 'payments' });
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    view.unmount();
  });

  it('fails the checkout when the buyer closes the 3DS modal', async () => {
    window.wc_mercadopago_custom_checkout_params = { threeDsText: { message_close: 'Challenge closed' } };
    window.mpCustomCheckoutHandler = {
      threeDSHandler: {
        load3DSFlow: jest.fn(() => {
          document.body.insertAdjacentHTML('beforeend', '<div id="mp-3ds-modal-container"><span id="mp-3ds-modal-close"></span></div>');
        }),
      },
    };
    const view = render(paymentMethod.content);
    view.controller().state.handingOff = true;

    const pending = view.checkoutSuccess()({
      processingResponse: { paymentDetails: { three_ds_flow: true, last_four_digits: '4705' } },
    });
    document.querySelector('#mp-3ds-modal-close').click();

    await expect(pending).resolves.toEqual({ type: RESPONSES.FAIL, message: 'Challenge closed', messageContext: 'payments' });
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    delete window.wc_mercadopago_custom_checkout_params;
    view.unmount();
  });

  it('fails the checkout instead of leaving the 3DS challenge pending when the card handler is missing', async () => {
    const view = render(paymentMethod.content);
    view.controller().state.handingOff = true;

    const response = await view.checkoutSuccess()({
      processingResponse: { paymentDetails: { three_ds_flow: true, last_four_digits: '4705' } },
    });

    expect(response).toEqual({ type: RESPONSES.FAIL, messageContext: 'payments' });
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    expect(window.sendMetric).toHaveBeenCalledWith('MP_CHO_PRO_FAST_PAYMENTS_3DS_UNAVAILABLE', 'blocks', 'mp_checkout_pro_fast_payments');
    view.unmount();
  });

  it('recovers the saved methods after a failed saved-method payment', () => {
    window.mpSuperTokenTriggerHandler = { resetSuperTokenOnError: jest.fn() };
    const view = render(paymentMethod.content);
    view.controller().state.handingOff = true;

    const response = view.checkoutFail()({
      processingResponse: { paymentStatus: 'failure', paymentDetails: { message: 'Payment rejected' } },
    });

    expect(response).toEqual({ type: RESPONSES.FAIL, messageContext: 'payments', message: 'Payment rejected' });
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    expect(window.mpSuperTokenTriggerHandler.resetSuperTokenOnError).toHaveBeenCalledWith(true);
    view.unmount();
  });
});

describe('Checkout Pro block without a Fast Payments payment', () => {
  it('a Checkout Pro success and failure keep their responses', async () => {
    window.MPCheckoutErrorDispatcher = { dispatchEventWhenBlocksCheckoutErrorOccurred: jest.fn() };
    const view = render(paymentMethod.content);

    await expect(view.checkoutSuccess()({ processingResponse: { paymentStatus: 'success' } }))
      .resolves.toEqual({ type: RESPONSES.SUCCESS });
    expect(window.sendMetric).toHaveBeenCalledWith('MP_BASIC_BLOCKS_SUCCESS', 'success', 'mp_checkout_blocks', { checkout_row: 'chopro', ab_variant: 'not_available' });

    expect(view.checkoutFail()({ processingResponse: { paymentStatus: 'failure' } }))
      .toEqual({ type: RESPONSES.FAIL, messageContext: 'payments' });
    expect(window.MPCheckoutErrorDispatcher.dispatchEventWhenBlocksCheckoutErrorOccurred).toHaveBeenCalled();
    // A failed Checkout Pro submit is no longer in flight: a late eligibility may swap the block again.
    expect(view.controller().resetSubmission).toHaveBeenCalled();
    view.unmount();
  });

  it('the editor preview renders only the Checkout Pro content', async () => {
    const view = render(paymentMethod.edit);

    expect(view.container.querySelector('#mp-checkout-pro-root')).not.toBeNull();
    expect(view.container.querySelector('.mp-fp-cho-pro-blocks')).toBeNull();
    expect(mockControllers).toHaveLength(0);
    await expect(view.paymentSetup()()).resolves.toEqual(checkoutProResponse);
    view.unmount();
  });

  it('with Fast Payments off the block is the regular Checkout Pro', () => {
    mockSettings.params.fast_payments = { enabled: false };
    mockRegisterPaymentMethod.mockClear();
    try {
      jest.isolateModules(() => {
        require('../../../assets/js/blocks/basic.block.js');
      });
      const view = render(mockRegisterPaymentMethod.mock.calls[0][0].content);

      expect(view.container.querySelector('#mp-checkout-pro-root')).not.toBeNull();
      expect(view.container.querySelector('.mp-fp-cho-pro-blocks')).toBeNull();
      view.unmount();
    } finally {
      mockSettings.params.fast_payments = fastPaymentsParams;
    }
  });

  it('registers the Checkout Pro method and its label', () => {
    expect(paymentMethod.name).toBe('woo-mercado-pago-basic');
    expect(paymentMethod.canMakePayment()).toBe(true);
    expect(paymentMethod.supports).toEqual({ features: ['products'] });

    const container = document.createElement('div');
    const root = createRoot(container);
    act(() => root.render(paymentMethod.label));
    expect(container.querySelector('img').getAttribute('src')).toBe('mp.png');
    act(() => root.unmount());
  });
});
