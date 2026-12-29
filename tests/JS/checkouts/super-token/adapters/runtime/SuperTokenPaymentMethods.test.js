const { SuperTokenPaymentMethods } = require('@super-token/adapters/runtime/SuperTokenPaymentMethods');
const { SuperTokenTriggerHandler } = require('@super-token/adapters/runtime/SuperTokenTriggerHandler');
const { SuperTokenEmailListener } = require('@super-token/adapters/runtime/SuperTokenEmailListener');
const { SuperTokenDebounce } = require('@super-token/adapters/runtime/SuperTokenDebounce');
const { CoreMonitorMetricsAdapter } = require('@super-token/adapters/platform/CoreMonitorMetricsAdapter');
const { setCheckoutTelemetryContext } = require('@super-token/adapters/platform/checkoutTelemetryContext');
const { LegacyRenderSession } = require('@super-token/adapters/session/LegacyRenderSession');
const { buildInteractiveRow } = require('@super-token/adapters/view/shared/interactiveRow');
const { buildCardRow } = require('@super-token/adapters/view/shared/cardRow');
const { buildSecurityCodeField } = require('@super-token/adapters/view/shared/securityCodeField');
const { syncCardInstallments } = require('@super-token/adapters/view/shared/installmentsDom');
const { buildViewDeps } = require('../view/fixtures');
const { loadFile } = require('../../../../helpers/load-file');
const path = require('path');

const buildParams = (overrides = {}) => ({
  yellow_wallet_path: 'yellow_wallet.png',
  yellow_money_path: 'yellow_money.png',
  white_card_path: 'white_card.png',
  payment_methods_list_text: 'Saved methods',
  payment_methods_list_alt_text: 'Saved methods list',
  last_digits_text: 'ending in',
  new_card_text: 'New card',
  account_money_text: 'Account money',
  account_money_wallet_with_investment_text: 'Wallet + investment',
  account_money_wallet_text: 'Wallet',
  account_money_investment_text: 'Investment',
  account_money_available_text: 'Available',
  interest_free_part_one_text: 'up to',
  interest_free_part_two_text: 'interest free',
  input_helper_message: {
    installments: {
      bank_interest_hint_text: 'bank interest',
      required: 'Select installments',
      interest_free_option_text: 'interest free',
    },
    securityCode: { invalid_type: 'Invalid CVV' },
  },
  input_title: { installments: 'Installments' },
  placeholders: { installments: 'Choose' },
  security_code_input_title_text: 'Security code',
  security_code_placeholder_text_3_digits: '123',
  security_code_placeholder_text_4_digits: '1234',
  security_code_tooltip_text_3_digits: '3-digit tooltip',
  security_code_tooltip_text_4_digits: '4-digit tooltip',
  site_id: 'MLB',
  currency: 'BRL',
  intl: 'pt-BR',
  mercado_pago_card_name: 'Mercado Pago card',
  mercado_pago_credit_card_name: 'Mercado Pago credit',
  consumer_credits_due_date: 'First due',
  mlb_installment_debit_auto_text: 'debit auto',
  interest_rate_mlb_text: 'rate',
  effective_total_cost_mlb_text: 'CET',
  iof_mlb_text: 'IOF',
  borrowed_amount_mlb_text: 'borrowed',
  per_month: 'per month',
  per_year: 'per year',
  cat_mlm_text: 'CAT',
  no_iva_text: 'no IVA',
  tna_mlm_text: 'TNA',
  system_amortization_mlm_text: 'amortization',
  cftea_mla_text: 'CFTEA',
  tna_mla_text: 'TNA MLA',
  tea_mla_text: 'TEA MLA',
  fixed_rate_text: 'fixed rate',
  mercadopago_privacy_policy: 'Privacy policy',
  new_mp_logo_path: 'new_mp_logo.png',
  mp_logo_blue_path: 'mp_blue.png',
  mp_logo_dark_path: 'mp_dark.png',
  saved_cards_title: 'Your cards',
  saved_card_title: 'Your card',
  mp_methods_title: 'MP methods',
  account_money_balance_text: 'Balance available',
  saved_payment_method_title: 'Saved method',
  current_user_email: 'buyer-test-user',
  months_abbreviated: { jan: 'jan' },
  payment_methods_thumbnails: {},
  payment_methods_order: 'cards_first',
  update_security_code_with_retry_error_text: 'CVV retry text',
  update_security_code_no_retry_error_text: 'CVV no-retry text',
  authorize_payment_method_with_retry_error_text: 'Auth retry text',
  authorize_payment_method_no_retry_error_text: 'Auth no-retry text',
  select_payment_method_error_text: 'Select error text',
  ...overrides,
});

const buildMlcErrorParams = () =>
  buildParams({
    site_id: 'MLC',
    update_security_code_with_retry_error_text:
      'No se pudo hacer el pago. Intenta de nuevo o paga con otro medio.',
    update_security_code_no_retry_error_text:
      'No se pudo hacer el pago. Por favor, paga con otro medio.',
    authorize_payment_method_with_retry_error_text:
      'No fue posible validar tu identidad. Intenta de nuevo o paga con otro medio.',
    authorize_payment_method_no_retry_error_text:
      'No fue posible validar tu identidad. Por favor, paga con otro medio.',
    select_payment_method_error_text:
      'Selecciona un medio de pago para finalizar tu compra.',
  });

const buildMetrics = (overrides = {}) => ({
  sendMetric: jest.fn(),
  registerSelectPaymentMethod: jest.fn(),
  getPaymentMethodLoadingTime: jest.fn(),
  fetchPaymentMethodSuccess: jest.fn(),
  hasEscNotExists: jest.fn(),
  fetchPaymentMethodSkipped: jest.fn(),
  fetchPaymentMethodTimeout: jest.fn(),
  getPaymentMethodFail: jest.fn(),
  errorToMountCVVField: jest.fn(),
  updateSecurityCodeGetCardIdSuccess: jest.fn(),
  updateSecurityCodeCardTokenCreated: jest.fn(),
  updateSecurityCodePseudotokenUpdated: jest.fn(),
  updateSecurityCodeSuccess: jest.fn(),
  errorToUpdateSecurityCode: jest.fn(),
  errorToExcludeRecaptchaFromPreValidation: jest.fn(),
  captchaFieldToggledOnPreValidation: jest.fn(),
  errorToSubmitWithoutInstallmentSelected: jest.fn(),
  getSdkInstanceId: jest.fn().mockReturnValue('sdk-instance-1'),
  errorToRenderAccountPaymentMethods: jest.fn(),
  ...overrides,
});

const buildSdkField = () => {
  const handlers = {};
  const field = {
    handlers,
    // Like the SDK, a successful mount appends the field iframe to its host.
    mount: jest.fn((hostId) => {
      document.getElementById(hostId)?.appendChild(document.createElement('iframe'));
      return field;
    }),
    on: jest.fn((event, cb) => {
      handlers[event] = cb;
      return field;
    }),
    update: jest.fn(() => field),
    unmount: jest.fn(),
    focus: jest.fn(),
    blur: jest.fn(),
  };
  return field;
};

const buildSdk = (overrides = {}) => ({
  getAccountPaymentMethod: jest.fn(),
  getAccountPaymentMethods: jest.fn(),
  getCardId: jest.fn(),
  updatePseudotoken: jest.fn().mockResolvedValue(undefined),
  fields: {
    create: jest.fn(),
    createCardToken: jest.fn(),
  },
  ...overrides,
});

const buildEmailListener = (overrides = {}) => ({
  isValid: jest.fn().mockReturnValue(true),
  getEmail: jest.fn().mockReturnValue('buyer-test-user'),
  onEmailChange: jest.fn(),
  ...overrides,
});

const buildVariantView = (overrides = {}) => ({
  renderSavedPaymentMethods: jest.fn(),
  decorateSelection: jest.fn(),
  clearSelectionDecoration: jest.fn(),
  reset: jest.fn(),
  ...overrides,
});

const build = ({
  sdk = buildSdk(),
  metrics = buildMetrics(),
  params = buildParams(),
  renderSavedMethods = jest.fn(),
  emailListener = buildEmailListener(),
  variantView = buildVariantView(),
  isCheckoutActive = () => true,
} = {}) => {
  const controller = new SuperTokenPaymentMethods(sdk, metrics, params, renderSavedMethods, isCheckoutActive, emailListener, variantView);
  return { controller, sdk, metrics, params, renderSavedMethods, emailListener, variantView };
};

const creditCard = (overrides = {}) => ({
  id: 'visa',
  token: 'tok_visa',
  name: 'Visa',
  thumbnail: 'visa.png',
  type: 'credit_card',
  card: { card_number: { last_four_digits: '1234' } },
  issuer: { name: 'Visa Bank' },
  security_code_settings: { mode: 'mandatory', length: 3 },
  has_esc: true,
  installments: [],
  ...overrides,
});

const accountMoney = (overrides = {}) => ({
  id: 'account_money',
  token: 'tok_am',
  name: 'Account money',
  thumbnail: 'am.png',
  type: 'account_money',
  has_account_money: true,
  has_account_money_invested: false,
  ...overrides,
});

describe('SuperTokenPaymentMethods', () => {
  beforeAll(() => {
    // jsdom does not implement scrollIntoView; the notice-render primitive calls it.
    window.HTMLElement.prototype.scrollIntoView = jest.fn();
  });

  afterEach(() => {
    document.body.innerHTML = '';
    delete window.jQuery;
    delete window.mpEventHandler;
    delete window.MPCheckoutFieldsDispatcher;
    delete window.sendMetric;
    delete window.mpCustomCheckoutHandler;
    delete window.mpFastPaymentsGetTelemetryContext;
  });

  describe('inactive card checkout regression', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    const setupFlow = (surface, initialEmail = '') => {
      const form = document.createElement('form');
      if (surface === 'order_pay') form.id = 'order_review';
      else form.name = 'checkout';
      form.innerHTML = `
        <input id="billing_email" type="email">
        <input type="radio" name="payment_method" id="payment_method_woo-mercado-pago-custom"
          value="woo-mercado-pago-custom" checked>
        <input type="radio" name="payment_method" id="payment_method_woo-mercado-pago-pix"
          value="woo-mercado-pago-pix">
        <div class="payment_box payment_method_woo-mercado-pago-custom">
          <input id="mp_checkout_type" value="custom">
        </div>`;
      document.body.append(form);
      const email = form.querySelector('#billing_email');
      email.value = initialEmail;
      const card = form.querySelector('#payment_method_woo-mercado-pago-custom');
      const pix = form.querySelector('#payment_method_woo-mercado-pago-pix');
      const root = form.querySelector('.payment_box');
      if (surface === 'blocks') {
        card.id = 'radio-control-wc-payment-method-options-woo-mercado-pago-custom';
        root.id = `${card.id}__content`;
        root.className = '';
      }
      // Only the jQuery/platform boundary is substituted. The actual listener, debounce,
      // reset, load-generation guard and presentation controller execute together.
      const listener = new SuperTokenEmailListener(new SuperTokenDebounce(), (target) => ({
        val: () => document.querySelector(target)?.value,
        on: (event, selector, callback) => {
          const delegated = (inputEvent) => {
            if (inputEvent.target.matches(selector)) callback(inputEvent);
          };
          form.addEventListener(event, delegated);
        },
      }));
      let handler;
      const metrics = buildMetrics({ sendStaleCacheMetrics: jest.fn().mockResolvedValue(undefined) });
      const { controller } = build({
        metrics,
        emailListener: listener,
        isCheckoutActive: () => handler.customCheckoutIsActive() === true,
        renderSavedMethods: (container, methods) => {
          methods.forEach((method) => {
            const row = document.createElement('article');
            row.tabIndex = 0;
            row.className = 'mp-super-token-payment-method';
            row.textContent = method.name;
            container.append(row);
          });
        },
      });
      const authenticator = {
        getAmountUsed: () => null,
        getEmailUsed: () => null,
        formatAmount: (amount) => amount,
        reset: jest.fn(),
        setSuperTokenValidation: jest.fn(),
        getAccountPaymentMethods: jest.fn().mockResolvedValue([creditCard({ name: 'Current buyer card' })]),
      };
      handler = new SuperTokenTriggerHandler(
        authenticator, listener, controller, { handleError: jest.fn() }, metrics, '',
      );
      const selectPix = () => {
        pix.checked = true;
        root.style.display = 'none';
        email.focus();
      };
      const selectCard = async () => {
        card.checked = true;
        root.style.display = 'block';
        await handler.loadSuperToken('10.00');
      };
      return { handler, controller, authenticator, email, card, pix, root, selectPix, selectCard };
    };

    it.each(['classic', 'order_pay', 'blocks'])(
      'Given card without e-mail then Pix in %s, When e-mail is typed, Then only the active gateway is presented and returning to card uses the current methods',
      async (surface) => {
        const flow = setupFlow(surface);
        await flow.handler.loadSuperToken('10.00');
        expect(flow.authenticator.getAccountPaymentMethods).not.toHaveBeenCalled();
        flow.selectPix();
        flow.email.value = 'current@example.com';
        flow.email.dispatchEvent(new Event('input', { bubbles: true }));
        await jest.advanceTimersByTimeAsync(3000);

        expect(flow.pix.checked).toBe(true);
        expect(flow.card.checked).toBe(false);
        expect(flow.root.style.display).toBe('none');
        expect(flow.root.querySelector('article')).toBeNull();
        expect(flow.root.classList.contains('mp-super-token-payment-methods-list')).toBe(false);
        expect(document.activeElement).toBe(flow.email);
        expect(flow.controller.getStoredPaymentMethods()[0].name).toBe('Current buyer card');
        expect(flow.authenticator.setSuperTokenValidation).toHaveBeenCalledWith(false);

        await flow.selectCard();

        expect(flow.root.querySelector('article').textContent).toBe('Current buyer card');
        expect(document.activeElement).toBe(flow.root.querySelector('article'));
        expect(flow.authenticator.getAccountPaymentMethods).toHaveBeenCalledTimes(1);
      },
    );

    it('Given an in-flight card fetch, When Pix is selected before it completes, Then the late response cannot render or focus the card box', async () => {
      const flow = setupFlow('classic', 'current@example.com');
      let complete;
      flow.authenticator.getAccountPaymentMethods.mockReturnValue(new Promise((resolve) => { complete = resolve; }));
      const pending = flow.handler.loadSuperToken('10.00');
      flow.selectPix();

      complete([creditCard()]);
      await pending;

      expect(flow.root.querySelector('article')).toBeNull();
      expect(document.activeElement).toBe(flow.email);
      expect(flow.pix.checked).toBe(true);
      await flow.selectCard();
      expect(flow.root.querySelector('article')).not.toBeNull();
    });

    it('Given methods from a previous buyer, When e-mail changes with Pix active, Then old methods are cleared and only the new buyer appears on returning', async () => {
      const flow = setupFlow('classic', 'previous@example.com');
      flow.authenticator.getAccountPaymentMethods.mockResolvedValueOnce([creditCard({ name: 'Previous buyer card' })]);
      await flow.handler.loadSuperToken('10.00');
      expect(flow.root.textContent).toContain('Previous buyer card');
      flow.selectPix();
      flow.email.value = 'current@example.com';
      flow.email.dispatchEvent(new Event('input', { bubbles: true }));
      await jest.advanceTimersByTimeAsync(3000);

      expect(flow.root.textContent).not.toContain('Previous buyer card');
      expect(flow.root.querySelector('article')).toBeNull();
      expect(document.activeElement).toBe(flow.email);
      expect(flow.authenticator.reset).toHaveBeenCalled();
      expect(flow.authenticator.getAccountPaymentMethods).toHaveBeenLastCalledWith('10.00', 'current@example.com');
      await flow.selectCard();
      expect(flow.root.textContent).toContain('Current buyer card');
      expect(flow.root.textContent).not.toContain('Previous buyer card');
    });

    it('Given an already rendered but inactive card box, When focus is requested, Then the current input keeps focus', () => {
      const flow = setupFlow('classic');
      const row = document.createElement('article');
      row.tabIndex = 0;
      flow.root.append(row);
      flow.selectPix();
      flow.controller.focusFirstPaymentMethod();
      expect(document.activeElement).toBe(flow.email);
    });
  });

  describe('state accessors', () => {
    it('Given a super token, When stored, Then it is read back', () => {
      const { controller } = build();

      controller.setSuperToken('ST_1');

      expect(controller.getSuperToken()).toBe('ST_1');
    });

    it('Given an amount, When stored, Then it is read back', () => {
      const { controller } = build();

      controller.storeAmount('10.00');

      expect(controller.getAmount()).toBe('10.00');
    });

    it('Given methods stored in memory, When queried, Then presence and contents are reported', () => {
      const { controller } = build();
      const methods = [creditCard()];

      controller.storePaymentMethodsInMemory(methods);

      expect(controller.getStoredPaymentMethods()).toBe(methods);
      expect(controller.hasStoredPaymentMethods()).toBe(true);
    });

    it('Given an active method, When stored and cleared, Then active and last-chosen track the legacy rules', () => {
      const { controller } = build();
      const card = creditCard();

      controller.storeActivePaymentMethod(card);
      expect(controller.getActivePaymentMethod()).toBe(card);
      expect(controller.getLastPaymentMethodChoosen()).toBe(card);

      controller.clearActivePaymentMethod();
      expect(controller.getActivePaymentMethod()).toBeNull();
      expect(controller.getLastPaymentMethodChoosen()).toBe(card);
    });

    it('Given remembered selections, When the amount-change state is cleared, Then no stale selection can be restored', () => {
      const { controller } = build();
      const card = creditCard();
      controller.storeActivePaymentMethod(card);
      controller.storeSelectedPreloadedPaymentMethod(card);

      controller.clearRememberedSelections();

      expect(controller.getActivePaymentMethod()).toBe(card);
      expect(controller.getLastPaymentMethodChoosen()).toBeNull();
      expect(controller.getSelectedPreloadedPaymentMethod()).toBeNull();
    });
  });

  describe('selectedSupertokenMethodEvent', () => {
    it('Given the checkout input, When selecting a new card, Then the real event includes its checkout type', () => {
      document.body.innerHTML = '<input id="mp_checkout_type" value="custom">';
      const { controller } = build();

      const event = controller.selectedSupertokenMethodEvent(true);

      expect(event).toBeInstanceOf(CustomEvent);
      expect(event.type).toBe('supertoken_payment_method_selected');
      expect(event.detail).toEqual({ new_card_selected: true, checkout_type: 'custom' });
    });

    it('Given no checkout input, When selecting a saved method, Then the real event has an undefined checkout type', () => {
      const { controller } = build();

      const event = controller.selectedSupertokenMethodEvent(false);

      expect(event).toBeInstanceOf(CustomEvent);
      expect(event.type).toBe('supertoken_payment_method_selected');
      expect(event.detail).toEqual({ new_card_selected: false, checkout_type: undefined });
    });
  });

  describe('paymentMethodIdentifier', () => {
    it('Given a card, When identified, Then it combines id and last four digits', () => {
      const { controller } = build();

      expect(controller.paymentMethodIdentifier(creditCard())).toBe('visa1234');
    });

    it('Given null, When identified, Then it returns an empty string', () => {
      const { controller } = build();

      expect(controller.paymentMethodIdentifier(null)).toBe('');
    });

    it('Given account money without a card, When identified, Then it returns just the id', () => {
      const { controller } = build();

      expect(controller.paymentMethodIdentifier(accountMoney())).toBe('account_money');
    });
  });

  describe('convertErrorCodeToErrorMessage', () => {
    it('Given a mapped code within retry budget, When converted, Then it returns the with-retry copy', () => {
      const { controller } = build();

      expect(controller.convertErrorCodeToErrorMessage('UPDATE_SECURITY_CODE_ERROR')).toBe('CVV retry text');
    });

    it('Given the retry budget is exhausted, When converted, Then it returns the no-retry copy and reports the limit metric', () => {
      const { controller, metrics } = build();

      controller.convertErrorCodeToErrorMessage('UPDATE_SECURITY_CODE_ERROR');
      controller.convertErrorCodeToErrorMessage('UPDATE_SECURITY_CODE_ERROR');
      const message = controller.convertErrorCodeToErrorMessage('UPDATE_SECURITY_CODE_ERROR');

      expect(message).toBe('CVV no-retry text');
      expect(metrics.sendMetric).toHaveBeenCalledWith(
        'super_token_retry_limit_reached',
        'UPDATE_SECURITY_CODE_ERROR',
        '',
      );
    });

    it('Given an unmapped code, When converted, Then it returns the generic copy', () => {
      const { controller } = build();

      expect(controller.convertErrorCodeToErrorMessage('SOMETHING_ELSE')).toBe('CVV retry text');
    });

    describe('MLC neutral Spanish error copy', () => {
      it.each([
        [
          'UPDATE_SECURITY_CODE_ERROR',
          1,
          'No se pudo hacer el pago. Intenta de nuevo o paga con otro medio.',
        ],
        [
          'UPDATE_SECURITY_CODE_ERROR',
          3,
          'No se pudo hacer el pago. Por favor, paga con otro medio.',
        ],
        [
          'AUTHORIZE_PAYMENT_METHOD_ERROR',
          1,
          'No fue posible validar tu identidad. Intenta de nuevo o paga con otro medio.',
        ],
        [
          'AUTHORIZE_PAYMENT_METHOD_ERROR',
          3,
          'No fue posible validar tu identidad. Por favor, paga con otro medio.',
        ],
        [
          'AUTHORIZE_PAYMENT_METHOD_USER_CANCELLED',
          1,
          'No fue posible validar tu identidad. Intenta de nuevo o paga con otro medio.',
        ],
        [
          'SELECT_PAYMENT_METHOD_ERROR',
          1,
          'Selecciona un medio de pago para finalizar tu compra.',
        ],
      ])(
        'Given %s on attempt %s, When the MLC runtime controller converts it, Then it returns the neutral Spanish message',
        (errorCode, attempt, expected) => {
          const { controller } = build({ params: buildMlcErrorParams() });

          for (let currentAttempt = 1; currentAttempt < attempt; currentAttempt += 1) {
            controller.convertErrorCodeToErrorMessage(errorCode);
          }

          expect(controller.convertErrorCodeToErrorMessage(errorCode)).toBe(expected);
        },
      );
    });
  });

  describe('security code reference flags', () => {
    it('Given a reference set true then false, When verified, Then it tracks the last write', () => {
      const { controller } = build();
      const card = creditCard();

      controller.setSecurityCodeReferenceTrue(card);
      expect(controller.verifyIsSecurityCodeReferenceTrue(card)).toBe(true);

      controller.setSecurityCodeReferenceFalse(card);
      expect(controller.verifyIsSecurityCodeReferenceTrue(card)).toBe(false);
    });
  });

  describe('checkout type + error surface primitives', () => {
    it('Given saved methods are active, When reset, Then conventional checkout is restored', () => {
      document.body.innerHTML = '<input id="mp_checkout_type" value="super_token" />';
      const { controller } = build();
      controller.storePaymentMethodsInMemory([creditCard()]);

      controller.reset();

      expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
      expect(controller.hasStoredPaymentMethods()).toBe(false);
    });

    it('Given the checkout type field, When set, Then its value is updated', () => {
      document.body.innerHTML = '<input id="mp_checkout_type" value="custom" />';
      const { controller } = build();

      controller.setCheckoutType('super_token');

      expect(document.querySelector('#mp_checkout_type').value).toBe('super_token');
    });

    it('Given a payment methods list, When an error is shown then hidden, Then the notice is added and removed', () => {
      document.body.innerHTML = '<div class="mp-super-token-payment-methods-list"></div>';
      const { controller } = build();

      controller.showSuperTokenError('boom');
      expect(document.querySelector('#mp-fast-payments-error')).not.toBeNull();

      controller.hideSuperTokenError();
      expect(document.querySelector('#mp-fast-payments-error')).toBeNull();
    });

    it('Given a checkout error notice, When queried, Then hasCheckoutError is true', () => {
      document.body.innerHTML = '<andes-notice id="mp-fast-payments-error"></andes-notice>';
      const { controller } = build();

      expect(controller.hasCheckoutError()).toBe(true);
    });
  });

  describe('onSelectSuperTokenPaymentMethod (SelectSavedPaymentMethod delegation)', () => {
    const renderSelectableMethod = (paymentMethod, controller) => {
      document.body.innerHTML = `
        <input id="mp_checkout_type" value="custom" />
        <input id="paymentMethodId" />
        <input id="paymentTypeId" />
        <input id="cardTokenId" />
      `;
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(paymentMethod);
      element.classList.add('mp-super-token-payment-method');
      element.dataset.type = paymentMethod.type;
      document.body.appendChild(element);
      return element;
    };

    it.each(['click', 'Enter', 'Space'])('confirms the active method in its new row on %s without repeating payment selection', async (gesture) => {
      const { controller, metrics } = build();
      const method = accountMoney();
      renderSelectableMethod(method, controller).remove();
      const row = buildInteractiveRow(method, buildViewDeps(), {
        mercadoPagoCreditCard: () => null, accountMoneyRowClasses: () => [],
      }, new LegacyRenderSession(controller));
      const custom = document.createElement('div');
      const pro = document.createElement('div');
      pro.className = 'mp-fp-cho-pro-host';
      custom.append(row);
      document.body.append(custom, pro);
      const selected = [];
      const confirmed = [];
      const onSelected = (event) => selected.push(event.detail);
      const onConfirmed = (event) => confirmed.push(event.detail);
      document.addEventListener('mp_super_token_payment_method_selected', onSelected);
      document.addEventListener('mp_super_token_payment_method_confirmed', onConfirmed);
      try {
        row.click();
        await Promise.resolve();
        expect(selected).toHaveLength(1);
        expect(selected[0].checkout_row).toBe('chocustom');
        pro.append(row);
        if (gesture === 'click') row.click();
        else row.dispatchEvent(new KeyboardEvent('keydown', { code: gesture, key: gesture === 'Enter' ? 'Enter' : ' ', cancelable: true }));
        await Promise.resolve();
        expect(confirmed).toEqual([{
          payment_method: 'account_money', checkout_row: 'chopro', payment_method_element_id: row.id,
        }]);
        expect(selected).toHaveLength(1);
        expect(metrics.registerSelectPaymentMethod).toHaveBeenCalledTimes(1);
        expect(document.getElementById('cardTokenId').value).toBe(method.token);

        await controller.onSelectSuperTokenPaymentMethod(row, method);
        controller.selectLastPaymentMethodChoosen();
        expect(confirmed).toHaveLength(1);
        expect(selected).toHaveLength(1);
      } finally {
        document.removeEventListener('mp_super_token_payment_method_selected', onSelected);
        document.removeEventListener('mp_super_token_payment_method_confirmed', onConfirmed);
      }
    });

    it.each(['chopro', 'chocustom'])('emits the real option owner (%s) and full method suffix despite opposite page context', async (row) => {
      const { controller } = build();
      const method = creditCard({ has_esc: false, security_code_settings: { mode: 'optional', length: 3 } });
      const element = renderSelectableMethod(method, controller);
      const host = document.createElement('div');
      if (row === 'chopro') host.className = 'mp-fp-cho-pro-host';
      document.body.appendChild(host);
      host.appendChild(element);
      window.mpFastPaymentsGetTelemetryContext = () => ({ checkout_row: row === 'chopro' ? 'chocustom' : 'chopro' });
      const events = [];
      const listener = (event) => events.push(event.detail);
      document.addEventListener('mp_super_token_payment_method_selected', listener);
      try {
        await controller.onSelectSuperTokenPaymentMethod(element, method);
        expect(events).toEqual([{
          payment_method: 'visa credit_card 1234',
          checkout_row: row,
          payment_method_element_id: element.id,
        }]);
        expect(element.getAttribute('aria-selected')).toBe('true');
      } finally {
        document.removeEventListener('mp_super_token_payment_method_selected', listener);
      }
    });

    it('Given an unselected method, When selected, Then the use case runs the selection sequence over the instance', async () => {
      const { controller, metrics } = build();
      const method = accountMoney();
      const element = renderSelectableMethod(method, controller);

      await controller.onSelectSuperTokenPaymentMethod(element, method);

      expect(metrics.sendMetric).toHaveBeenCalledWith('super_token_withdraw', 'false', '');
      expect(metrics.registerSelectPaymentMethod).toHaveBeenCalledWith('account_money');
      expect(metrics.fetchPaymentMethodSkipped).toHaveBeenCalledWith('account_money', 'not_card');
      expect(element.classList.contains('mp-super-token-payment-method__selected')).toBe(true);
      expect(document.querySelector('#mp_checkout_type').value).toBe('super_token');
      expect(document.getElementById('paymentMethodId').value).toBe('account_money');
    });

    it('Given an already-selected method, When selected again, Then the use case short-circuits without emitting metrics', async () => {
      const { controller, metrics } = build();
      const method = accountMoney();
      const element = renderSelectableMethod(method, controller);
      element.classList.add('mp-super-token-payment-method__selected');

      await controller.onSelectSuperTokenPaymentMethod(element, method);

      expect(metrics.sendMetric).not.toHaveBeenCalled();
      expect(metrics.registerSelectPaymentMethod).not.toHaveBeenCalled();
    });

    it('Given an ESC lookup in flight, When the checkout resets, Then the saved card cannot mount its CVV field', async () => {
      let resolveFetch;
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn(() => new Promise((resolve) => { resolveFetch = resolve; })),
      });
      const { controller } = build({ sdk });
      const card = creditCard();
      const element = renderSelectableMethod(card, controller);
      const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField');

      const pendingSelection = controller.onSelectSuperTokenPaymentMethod(element, card);
      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

      controller.reset();
      resolveFetch({ data: creditCard() });
      await pendingSelection;

      expect(mountSecurityCodeField).not.toHaveBeenCalled();
      expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
    });

    it('Given an ESC lookup in flight, When it rejects after reset, Then the conventional card form stays available', async () => {
      let rejectFetch;
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn(() => new Promise((_, reject) => { rejectFetch = reject; })),
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      const element = renderSelectableMethod(card, controller);
      const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField');
      const unmountCardForm = jest.spyOn(controller, 'unmountCardForm');

      const pendingSelection = controller.onSelectSuperTokenPaymentMethod(element, card);
      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

      controller.reset();
      rejectFetch(new Error('SDK lookup failed'));
      await pendingSelection;

      expect(mountSecurityCodeField).not.toHaveBeenCalled();
      expect(unmountCardForm).not.toHaveBeenCalled();
      expect(metrics.getPaymentMethodFail).not.toHaveBeenCalled();
      expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
    });

    it('Given an ESC lookup in flight, When it times out after reset, Then the conventional card form stays available', async () => {
      jest.useFakeTimers();

      try {
        const sdk = buildSdk({ getAccountPaymentMethod: jest.fn(() => new Promise(() => {})) });
        const { controller, metrics } = build({ sdk });
        const card = creditCard();
        const element = renderSelectableMethod(card, controller);
        const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField');
        const unmountCardForm = jest.spyOn(controller, 'unmountCardForm');

        const pendingSelection = controller.onSelectSuperTokenPaymentMethod(element, card);
        expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

        controller.reset();
        await jest.advanceTimersByTimeAsync(5000);
        await pendingSelection;

        expect(mountSecurityCodeField).not.toHaveBeenCalled();
        expect(unmountCardForm).not.toHaveBeenCalled();
        expect(metrics.fetchPaymentMethodTimeout).not.toHaveBeenCalled();
        expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
      } finally {
        jest.useRealTimers();
      }
    });

    it('Given an ESC lookup in flight, When the buyer selects a method without an ESC lookup, Then the earlier card cannot become active or mount its CVV field', async () => {
      let resolveFetch;
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn(() => new Promise((resolve) => { resolveFetch = resolve; })),
      });
      const { controller } = build({ sdk });
      const card = creditCard();
      const cardElement = renderSelectableMethod(card, controller);
      const method = accountMoney();
      const methodElement = document.createElement('article');
      methodElement.id = controller.paymentMethodIdentifier(method);
      methodElement.classList.add('mp-super-token-payment-method');
      document.body.appendChild(methodElement);
      const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});

      const pendingSelection = controller.onSelectSuperTokenPaymentMethod(cardElement, card);
      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

      await controller.onSelectSuperTokenPaymentMethod(methodElement, method);
      resolveFetch({ data: creditCard() });
      await pendingSelection;

      expect(mountSecurityCodeField).toHaveBeenCalledTimes(1);
      expect(mountSecurityCodeField).toHaveBeenCalledWith(method);
      expect(controller.getActivePaymentMethod()).toBe(method);
    });

    it('Given an ESC lookup in flight, When the buyer selects a new card, Then the saved card cannot mount its CVV field over the card form', async () => {
      jest.useFakeTimers();

      try {
        let resolveFetch;
        const sdk = buildSdk({
          getAccountPaymentMethod: jest.fn(() => new Promise((resolve) => { resolveFetch = resolve; })),
        });
        const { controller } = build({ sdk });
        const card = creditCard();
        const element = renderSelectableMethod(card, controller);
        const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});
        jest.spyOn(controller, 'mountCardForm').mockImplementation(() => {});
        jest.spyOn(controller, 'unmountCardForm').mockImplementation(() => {});

        const pendingSelection = controller.onSelectSuperTokenPaymentMethod(element, card);
        expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

        controller.onSelectNewCardPaymentMethod();
        resolveFetch({ data: creditCard() });
        await pendingSelection;
        await jest.advanceTimersByTimeAsync(50);

        expect(mountSecurityCodeField).not.toHaveBeenCalled();
        expect(controller.getActivePaymentMethod()).toEqual({ id: 'new_card' });
        expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
      } finally {
        jest.useRealTimers();
      }
    });

    it('Given an ESC lookup discarded after a switch, When the buyer selects the card again, Then the card is looked up again', async () => {
      let resolveFirstFetch;
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn()
          .mockImplementationOnce(() => new Promise((resolve) => { resolveFirstFetch = resolve; }))
          .mockResolvedValueOnce({ data: creditCard() }),
      });
      const { controller } = build({ sdk });
      const card = creditCard();
      const cardElement = renderSelectableMethod(card, controller);
      const method = accountMoney();
      const methodElement = document.createElement('article');
      methodElement.id = controller.paymentMethodIdentifier(method);
      methodElement.classList.add('mp-super-token-payment-method');
      document.body.appendChild(methodElement);
      jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});

      const pendingSelection = controller.onSelectSuperTokenPaymentMethod(cardElement, card);
      await controller.onSelectSuperTokenPaymentMethod(methodElement, method);
      resolveFirstFetch({ data: creditCard() });
      await pendingSelection;

      expect(cardElement.hasAttribute('data-cvv-is-required-double-check')).toBe(false);

      await controller.onSelectSuperTokenPaymentMethod(cardElement, card);

      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(2);
      expect(cardElement.hasAttribute('data-cvv-is-required-double-check')).toBe(true);
    });

    it('Given an accepted ESC lookup, When the buyer switches away and selects the card again, Then the card is not looked up again', async () => {
      const sdk = buildSdk({ getAccountPaymentMethod: jest.fn().mockResolvedValue({ data: creditCard() }) });
      const { controller } = build({ sdk });
      const card = creditCard();
      const cardElement = renderSelectableMethod(card, controller);
      const method = accountMoney();
      const methodElement = document.createElement('article');
      methodElement.id = controller.paymentMethodIdentifier(method);
      methodElement.classList.add('mp-super-token-payment-method');
      document.body.appendChild(methodElement);
      jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});

      await controller.onSelectSuperTokenPaymentMethod(cardElement, card);
      await controller.onSelectSuperTokenPaymentMethod(methodElement, method);
      await controller.onSelectSuperTokenPaymentMethod(cardElement, card);

      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);
      expect(cardElement.hasAttribute('data-cvv-is-required-double-check')).toBe(true);
    });

    it('Given an ESC lookup in flight, When it rejects after the buyer selects a method without an ESC lookup, Then the earlier card cannot become active or mount its CVV field', async () => {
      let rejectFetch;
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn(() => new Promise((_, reject) => { rejectFetch = reject; })),
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      const cardElement = renderSelectableMethod(card, controller);
      const method = accountMoney();
      const methodElement = document.createElement('article');
      methodElement.id = controller.paymentMethodIdentifier(method);
      methodElement.classList.add('mp-super-token-payment-method');
      document.body.appendChild(methodElement);
      const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});

      const pendingSelection = controller.onSelectSuperTokenPaymentMethod(cardElement, card);
      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

      await controller.onSelectSuperTokenPaymentMethod(methodElement, method);
      rejectFetch(new Error('SDK lookup failed'));
      await pendingSelection;

      expect(mountSecurityCodeField).toHaveBeenCalledTimes(1);
      expect(mountSecurityCodeField).toHaveBeenCalledWith(method);
      expect(metrics.getPaymentMethodFail).not.toHaveBeenCalled();
      expect(controller.getActivePaymentMethod()).toBe(method);
    });

    it('Given an ESC lookup in flight, When it rejects after the buyer selects a new card, Then the saved card cannot mount its CVV field over the card form', async () => {
      jest.useFakeTimers();

      try {
        let rejectFetch;
        const sdk = buildSdk({
          getAccountPaymentMethod: jest.fn(() => new Promise((_, reject) => { rejectFetch = reject; })),
        });
        const { controller, metrics } = build({ sdk });
        const card = creditCard();
        const element = renderSelectableMethod(card, controller);
        const mountSecurityCodeField = jest.spyOn(controller, 'mountSecurityCodeField').mockImplementation(() => {});
        jest.spyOn(controller, 'mountCardForm').mockImplementation(() => {});
        jest.spyOn(controller, 'unmountCardForm').mockImplementation(() => {});

        const pendingSelection = controller.onSelectSuperTokenPaymentMethod(element, card);
        expect(sdk.getAccountPaymentMethod).toHaveBeenCalledTimes(1);

        controller.onSelectNewCardPaymentMethod();
        rejectFetch(new Error('SDK lookup failed'));
        await pendingSelection;
        await jest.advanceTimersByTimeAsync(50);

        expect(mountSecurityCodeField).not.toHaveBeenCalled();
        expect(metrics.getPaymentMethodFail).not.toHaveBeenCalled();
        expect(controller.getActivePaymentMethod()).toEqual({ id: 'new_card' });
        expect(document.querySelector('#mp_checkout_type').value).toBe('custom');
      } finally {
        jest.useRealTimers();
      }
    });
  });

  describe('handleWithEscPaymentMethod', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    const buildElement = () => {
      const element = document.createElement('article');
      document.body.appendChild(element);
      return element;
    };

    it('Given an ESC card requiring a fresh fetch, When handled, Then it fetches, updates the list and reports success', async () => {
      const updated = creditCard({ security_code_settings: { mode: 'not_required', length: 3 } });
      const sdk = buildSdk({ getAccountPaymentMethod: jest.fn().mockResolvedValue({ data: updated }) });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      controller.storePaymentMethodsInMemory([card]);
      const element = buildElement();

      const result = await controller.handleWithEscPaymentMethod(card, element);

      expect(sdk.getAccountPaymentMethod).toHaveBeenCalledWith(null, 'tok_visa');
      expect(result).toBe(updated);
      expect(controller.getStoredPaymentMethods()[0]).toBe(updated);
      expect(metrics.fetchPaymentMethodSuccess).toHaveBeenCalledWith('visa1234', false);
    });

    it('Given the ESC selection generation changes mid-fetch, When handled, Then the stale result is dropped', async () => {
      const sdk = buildSdk({
        getAccountPaymentMethod: jest.fn().mockImplementation(() => {
          controller.escSelectionGeneration++;
          return Promise.resolve({ data: creditCard() });
        }),
      });
      const { controller } = build({ sdk });
      const card = creditCard();
      const element = buildElement();

      const result = await controller.handleWithEscPaymentMethod(card, element);

      expect(result).toBeNull();
    });

    it('Given a card with unknown ESC state, When handled, Then it reports the missing-ESC metric and keeps the method', async () => {
      const { controller, metrics } = build();
      const card = creditCard({ has_esc: undefined });
      const element = buildElement();

      const result = await controller.handleWithEscPaymentMethod(card, element);

      expect(metrics.hasEscNotExists).toHaveBeenCalledWith('visa1234');
      expect(result).toBe(card);
    });

    it('Given a non-card method, When handled, Then it reports the skip reason and keeps the method', async () => {
      const { controller, metrics } = build();
      const method = accountMoney();
      const element = buildElement();

      const result = await controller.handleWithEscPaymentMethod(method, element);

      expect(metrics.fetchPaymentMethodSkipped).toHaveBeenCalledWith('account_money', 'not_card');
      expect(result).toBe(method);
    });

    it('Given the fetch times out, When handled, Then it reports the timeout and failure metrics', async () => {
      const sdk = buildSdk({ getAccountPaymentMethod: jest.fn(() => new Promise(() => {})) });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      const element = buildElement();

      const pending = controller.handleWithEscPaymentMethod(card, element);
      await jest.advanceTimersByTimeAsync(5000);
      const result = await pending;

      expect(metrics.fetchPaymentMethodTimeout).toHaveBeenCalledWith('visa1234');
      expect(metrics.getPaymentMethodFail).toHaveBeenCalled();
      expect(result).toBe(card);
    });
  });

  describe('updateSecurityCode', () => {
    it.each([
      ['<form class="checkout"><div id="order_review"></div></form>', 'classic'],
      ['<form id="order_review"></form>', 'order_pay'],
    ])('identifies the checkout layout for %s', async (checkout, layout) => {
      document.body.innerHTML = checkout;
      const sdk = buildSdk();
      sdk.getCardId.mockResolvedValue({ card_id: 'CARD_1' });
      sdk.fields.createCardToken.mockResolvedValue({ id: 'CT_1' });
      const { controller, metrics } = build({ sdk });
      controller.storeActivePaymentMethod(creditCard());

      await controller.updateSecurityCode();

      expect(metrics.sendMetric).toHaveBeenCalledWith(
        'super_token_cvv_update_attempt', 'success',
        `${layout}__update_pseudotoken__none__present__unobserved__missing__unknown`,
      );
    });

    it('Given an active CVV-required method, When updated, Then it runs the SDK pipeline and reports each step', async () => {
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'CARD_1' }),
        fields: {
          create: jest.fn(),
          createCardToken: jest.fn().mockResolvedValue({ id: 'CT_1' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      controller.setSuperToken('ST_1');
      controller.storeActivePaymentMethod(creditCard());

      await controller.updateSecurityCode();

      expect(sdk.getCardId).toHaveBeenCalledWith('ST_1', 'tok_visa');
      expect(sdk.updatePseudotoken).toHaveBeenCalledWith('ST_1', 'tok_visa', 'CT_1');
      expect(metrics.updateSecurityCodeSuccess).toHaveBeenCalledTimes(1);
      expect(metrics.sendMetric).toHaveBeenCalledWith(
        'super_token_cvv_update_attempt', 'success',
        'classic__update_pseudotoken__none__present__unobserved__missing__unknown',
      );
    });

    it('Given the SDK pipeline fails, When updated, Then it reports the error and throws the mapped code', async () => {
      const sdk = buildSdk({ getCardId: jest.fn().mockRejectedValue(new Error('sdk down')) });
      const { controller, metrics } = build({ sdk });
      controller.setSuperToken('ST_1');
      controller.storeActivePaymentMethod(creditCard());

      await expect(controller.updateSecurityCode()).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');
      expect(metrics.errorToUpdateSecurityCode).toHaveBeenCalled();
      expect(metrics.sendMetric).toHaveBeenCalledWith(
        'super_token_cvv_update_attempt', 'failure',
        'classic__get_card_id__other_error__not_checked__unobserved__missing__unknown',
      );
    });

    it('reports a missing card ID and a 221 without replacing the SDK call or exposing its message', async () => {
      const sdkError = [{ code: '221', message: 'Unexpected SDK content' }];
      const sdk = buildSdk({ getCardId: jest.fn().mockResolvedValue({}) });
      sdk.fields.createCardToken.mockRejectedValue(sdkError);
      const { controller, metrics } = build({ sdk });
      controller.storeActivePaymentMethod(creditCard());

      await expect(controller.updateSecurityCode()).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      expect(sdk.fields.createCardToken).toHaveBeenCalledWith({ cardId: undefined });
      expect(metrics.sendMetric.mock.calls).toEqual([[
        'super_token_cvv_update_attempt', 'failure',
        'classic__create_card_token__cardholder_name_required_221__missing__unobserved__missing__unknown',
      ]]);
      expect(metrics.errorToUpdateSecurityCode).toHaveBeenCalledWith(sdkError, expect.any(Object));
    });

    it('reports a failure after token creation and preserves the payment error if telemetry throws', async () => {
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'CARD_1' }),
        updatePseudotoken: jest.fn().mockRejectedValue(new Error('SDK error')),
      });
      sdk.fields.createCardToken.mockResolvedValue({ id: 'CT_1' });
      const metrics = buildMetrics({ sendMetric: jest.fn(() => { throw new Error('transport failed'); }) });
      const { controller } = build({ sdk, metrics });
      controller.storeActivePaymentMethod(creditCard());

      await expect(controller.updateSecurityCode()).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      expect(metrics.sendMetric).toHaveBeenCalledTimes(1);
      expect(metrics.sendMetric).toHaveBeenCalledWith(
        'super_token_cvv_update_attempt', 'failure',
        'classic__update_pseudotoken__other_error__present__unobserved__missing__unknown',
      );
      expect(metrics.updateSecurityCodeCardTokenCreated).toHaveBeenCalledTimes(1);
      expect(metrics.updateSecurityCodePseudotokenUpdated).not.toHaveBeenCalled();
    });

    it('Given no active method, When updated, Then it does nothing', async () => {
      const sdk = buildSdk({ getCardId: jest.fn() });
      const { controller, metrics } = build({ sdk });

      await controller.updateSecurityCode();

      expect(sdk.getCardId).not.toHaveBeenCalled();
      expect(metrics.sendMetric).not.toHaveBeenCalled();
    });
  });

  describe('toggleSecurityCodeErrorMessage', () => {
    const missingChildren = [
      ['label', 'label'],
      ['input wrapper', '.mp-super-token-security-code-input'],
      ['error message', '#mp-super-token-security-code-error-message'],
      ['helper and its nested message', '#mp-input-with-tooltip-helper-error'],
      ['all children', null],
    ];

    const renderSecurityCode = (card) => {
      const container = buildSecurityCodeField(card, buildViewDeps());
      document.body.appendChild(container);
      return container;
    };

    const removeChildren = (container, selector) => {
      if (selector) container.querySelector(selector).remove();
      else container.replaceChildren();
    };

    const expectErrorState = (container, hasError) => {
      [container, ...container.querySelectorAll('label, .mp-super-token-security-code-input')]
        .forEach((element) => expect(element.classList.contains('error')).toBe(hasError));
      const helper = container.querySelector('#mp-input-with-tooltip-helper-error');
      const message = container.querySelector('#mp-super-token-security-code-error-message');
      if (helper) expect(helper.style.display).toBe(hasError ? 'flex' : 'none');
      if (message) expect(message.textContent).toBe(hasError ? 'Invalid CVV' : '');
    };

    it('shows and clears a translated CVV error when all rendered children exist', () => {
      const { controller } = build();
      const card = creditCard();
      const container = buildSecurityCodeField(card, buildViewDeps());
      document.body.appendChild(container);
      const label = container.querySelector('label');
      const input = container.querySelector('.mp-super-token-security-code-input');
      const helper = container.querySelector('#mp-input-with-tooltip-helper-error');
      const message = container.querySelector('#mp-super-token-security-code-error-message');

      controller.toggleSecurityCodeErrorMessage('invalid_type', card);

      [container, label, input].forEach((element) => expect(element.classList.contains('error')).toBe(true));
      expect(message.textContent).toBe('Invalid CVV');
      expect(helper.getAttribute('aria-label')).toBe('Invalid CVV');
      expect(helper.style.display).toBe('flex');

      controller.toggleSecurityCodeErrorMessage('', card);

      [container, label, input].forEach((element) => expect(element.classList.contains('error')).toBe(false));
      expect(message.textContent).toBe('');
      expect(helper.style.display).toBe('none');
    });

    it.each(missingChildren)('shows an error on remaining elements without the %s', (_name, selector) => {
      const { controller } = build();
      const card = creditCard();
      const container = renderSecurityCode(card);
      removeChildren(container, selector);

      expect(() => controller.toggleSecurityCodeErrorMessage('invalid_type', card)).not.toThrow();

      expectErrorState(container, true);
    });

    it.each(missingChildren)('clears a previous error without the %s', (_name, selector) => {
      const { controller } = build();
      const card = creditCard();
      const container = renderSecurityCode(card);
      controller.toggleSecurityCodeErrorMessage('invalid_type', card);
      removeChildren(container, selector);

      expect(() => controller.toggleSecurityCodeErrorMessage('', card)).not.toThrow();

      expectErrorState(container, false);
    });

    it.each(['invalid_type', ''])('handles a missing container with message %j', (errorMessage) => {
      const { controller } = build();

      expect(() => controller.toggleSecurityCodeErrorMessage(errorMessage, creditCard())).not.toThrow();
    });

    it('keeps an unmapped SDK message as text and preserves unrelated merchant styling', () => {
      const { controller } = build();
      const card = creditCard();
      const container = renderSecurityCode(card);
      const helper = container.querySelector('#mp-input-with-tooltip-helper-error');
      const message = container.querySelector('#mp-super-token-security-code-error-message');
      container.classList.add('merchant-cvv');
      helper.style.color = 'blue';
      const sdkMessage = '<strong>Invalid CVV</strong>';

      controller.toggleSecurityCodeErrorMessage(sdkMessage, card);

      expect(message.textContent).toBe(sdkMessage);
      expect(message.querySelector('strong')).toBeNull();
      expect(helper.getAttribute('aria-label')).toBe(sdkMessage);
      controller.toggleSecurityCodeErrorMessage('', card);
      expect(container.classList.contains('merchant-cvv')).toBe(true);
      expect(helper.style.color).toBe('blue');
    });

    describe('SDK validity and forced validation', () => {
      beforeEach(() => jest.useFakeTimers());
      afterEach(() => jest.useRealTimers());

      const validCvv = { errorMessages: [] };
      const invalidCvv = { errorMessages: [{ cause: 'invalid_type' }] };

      const prepareSelectedCvvCard = () => {
        const createField = jest.fn();
        const sdk = buildSdk({ fields: { create: createField, createCardToken: jest.fn() } });
        const { controller } = build({ sdk });
        const card = creditCard();
        const row = document.createElement('article');
        row.id = controller.paymentMethodIdentifier(card);
        const container = buildSecurityCodeField(card, buildViewDeps());
        row.appendChild(container);
        document.body.appendChild(row);
        controller.storeActivePaymentMethod(card);

        const mountField = () => {
          const field = buildSdkField();
          const iframe = document.createElement('iframe');
          field.mount.mockImplementation((hostId) => {
            document.getElementById(hostId).appendChild(iframe);
            return field;
          });
          field.unmount.mockImplementation(() => iframe.remove());
          createField.mockReturnValueOnce(field);
          controller.mountSecurityCodeField(card);
          jest.advanceTimersByTime(200);
          return { field, iframe };
        };
        return { controller, card, container, mountField };
      };

      it.each(missingChildren.filter(([_name, selector]) => selector && selector !== '.mp-super-token-security-code-input'))('processes invalid and valid callbacks after removing the %s', (_name, selector) => {
        const { controller, card, container, mountField } = prepareSelectedCvvCard();
        const { field, iframe } = mountField();
        field.handlers.ready();
        field.handlers.validityChange(invalidCvv);
        removeChildren(container, selector);

        expect(() => field.handlers.validityChange(invalidCvv)).not.toThrow();
        expect(controller.verifyIsSecurityCodeReferenceTrue(card)).toBe(false);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        expectErrorState(container, true);
        expect(() => field.handlers.validityChange(validCvv)).not.toThrow();
        expect(controller.verifyIsSecurityCodeReferenceTrue(card)).toBe(true);
        expectErrorState(container, false);
        expect(container.querySelector('iframe')).toBe(iframe);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);
      });

      it('keeps the selection invalid and preserves feedback after the CVV wrapper is removed', () => {
        const { controller, container, mountField } = prepareSelectedCvvCard();
        const { field, iframe } = mountField();
        field.handlers.ready();
        field.handlers.validityChange(invalidCvv);
        expectErrorState(container, true);

        container.querySelector('.mp-super-token-security-code-input').remove();
        field.handlers.validityChange(validCvv);

        expect(iframe.isConnected).toBe(false);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        expectErrorState(container, true);
      });

      it('rejects the previous validity when its iframe is replaced inside the same wrapper', () => {
        const { controller, container, mountField } = prepareSelectedCvvCard();
        const { field, iframe } = mountField();
        field.handlers.ready();
        field.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);

        const replacement = document.createElement('iframe');
        iframe.replaceWith(replacement);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        field.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        field.handlers.validityChange(invalidCvv);

        expect(container.querySelector('iframe')).toBe(replacement);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        expectErrorState(container, false);
      });

      it('releases the pending CVV field when switching cards before ready', async () => {
        document.body.innerHTML = `
          <input id="mp_checkout_type" value="custom" />
          <input id="paymentMethodId" />
          <input id="paymentTypeId" />
          <input id="cardTokenId" />
          <input id="cardInstallments" value="1" />
        `;
        const previousField = buildSdkField();
        const currentField = buildSdkField();
        const previousIframe = document.createElement('iframe');
        const currentIframe = document.createElement('iframe');
        previousField.mount.mockImplementation((hostId) => {
          document.getElementById(hostId).appendChild(previousIframe);
          return previousField;
        });
        previousField.unmount.mockImplementation(() => previousIframe.remove());
        currentField.mount.mockImplementation((hostId) => {
          document.getElementById(hostId).appendChild(currentIframe);
          return currentField;
        });
        const sdk = buildSdk();
        sdk.fields.create.mockReturnValueOnce(previousField).mockImplementationOnce(() => {
          if (previousIframe.isConnected) throw new Error('The field securityCode has already been created');
          return currentField;
        });
        const { controller } = build({ sdk });
        const previousCard = creditCard({ type: 'debit_card', has_esc: false });
        const currentCard = creditCard({ id: 'master', token: 'tok_master', type: 'debit_card' });
        let resolveCurrentCard;
        sdk.getAccountPaymentMethod.mockReturnValueOnce(new Promise((resolve) => {
          resolveCurrentCard = resolve;
        }));
        const renderRow = (card) => {
          const row = document.createElement('article');
          row.id = controller.paymentMethodIdentifier(card);
          row.appendChild(buildSecurityCodeField(card, buildViewDeps()));
          document.body.appendChild(row);
          return row;
        };
        const previousRow = renderRow(previousCard);
        const currentRow = renderRow(currentCard);

        await controller.onSelectSuperTokenPaymentMethod(previousRow, previousCard);
        jest.advanceTimersByTime(200);
        expect(previousIframe.isConnected).toBe(true);
        expect(previousField.update).not.toHaveBeenCalled();

        const pendingSelection = controller.onSelectSuperTokenPaymentMethod(currentRow, currentCard);
        expect(previousField.unmount).toHaveBeenCalledTimes(1);
        expect(previousIframe.isConnected).toBe(false);
        expect(currentRow.querySelector('iframe')).toBeNull();

        resolveCurrentCard({ data: currentCard });
        await pendingSelection;
        jest.advanceTimersByTime(200);
        expect(currentRow.querySelector('iframe')).toBe(currentIframe);

        previousField.handlers.ready();
        previousField.handlers.validityChange(validCvv);
        currentField.handlers.validityChange(validCvv);
        expect(previousField.update).not.toHaveBeenCalled();
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);

        currentField.handlers.ready();
        currentField.handlers.validityChange(invalidCvv);
        const currentContainer = currentRow.querySelector('.mp-super-token-security-code-container');
        expectErrorState(currentContainer, true);
        previousField.handlers.validityChange(validCvv);
        expectErrorState(currentContainer, true);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);

        currentField.handlers.validityChange(validCvv);
        expectErrorState(currentContainer, false);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);
      });

      it('mounts the next card after a CVV field that failed to mount', async () => {
        document.body.innerHTML = `
          <input id="mp_checkout_type" value="custom" />
          <input id="paymentMethodId" />
          <input id="paymentTypeId" />
          <input id="cardTokenId" />
          <input id="cardInstallments" value="1" />
        `;
        const failedField = buildSdkField();
        const currentField = buildSdkField();
        const currentIframe = document.createElement('iframe');
        // Like the SDK, a failed mount still returns the field and later refuses to unmount it.
        failedField.mount.mockImplementation(() => failedField);
        failedField.unmount.mockImplementation(() => {
          throw new Error("Field 'securityCode' already unmounted");
        });
        currentField.mount.mockImplementation((hostId) => {
          document.getElementById(hostId).appendChild(currentIframe);
          return currentField;
        });
        const sdk = buildSdk();
        sdk.fields.create.mockReturnValueOnce(failedField).mockReturnValueOnce(currentField);
        sdk.getAccountPaymentMethod.mockResolvedValueOnce({ data: creditCard({ id: 'master', token: 'tok_master', type: 'debit_card' }) });
        const { controller } = build({ sdk });
        const failedCard = creditCard({ type: 'debit_card', has_esc: false });
        const currentCard = creditCard({ id: 'master', token: 'tok_master', type: 'debit_card' });
        const renderRow = (card) => {
          const row = document.createElement('article');
          row.id = controller.paymentMethodIdentifier(card);
          row.appendChild(buildSecurityCodeField(card, buildViewDeps()));
          document.body.appendChild(row);
          return row;
        };
        const failedRow = renderRow(failedCard);
        const currentRow = renderRow(currentCard);

        await controller.onSelectSuperTokenPaymentMethod(failedRow, failedCard);
        jest.advanceTimersByTime(200);
        expect(failedField.mount).toHaveBeenCalledTimes(1);
        expect(failedRow.querySelector('iframe')).toBeNull();

        await expect(controller.onSelectSuperTokenPaymentMethod(currentRow, currentCard)).resolves.not.toThrow();
        jest.advanceTimersByTime(200);
        expect(failedField.unmount).not.toHaveBeenCalled();
        expect(currentRow.querySelector('iframe')).toBe(currentIframe);

        currentField.handlers.ready();
        currentField.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);
      });

      it('ignores callbacks from the previous mount of the same card', () => {
        const { controller, container, mountField } = prepareSelectedCvvCard();
        const previous = mountField();
        previous.field.handlers.ready();

        const current = mountField();
        previous.field.handlers.ready();
        current.field.handlers.ready();
        current.field.handlers.validityChange(invalidCvv);
        expectErrorState(container, true);

        previous.field.handlers.validityChange(validCvv);
        expect(previous.field.unmount).toHaveBeenCalledTimes(1);
        expect(previous.field.update).toHaveBeenCalledTimes(1);
        expect(current.field.update).toHaveBeenCalledTimes(1);
        expect(container.querySelector('iframe')).toBe(current.iframe);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        expectErrorState(container, true);

        current.field.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);
        expectErrorState(container, false);
      });

      it('invalidates an explicitly unmounted field even while the SDK iframe is still connected', () => {
        const { controller, container, mountField } = prepareSelectedCvvCard();
        const { field, iframe } = mountField();
        field.handlers.ready();
        field.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);

        field.unmount.mockImplementationOnce(() => {});
        controller.unmountActiveSecurityCodeInstance();
        field.handlers.validityChange(validCvv);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        field.handlers.validityChange(invalidCvv);

        expect(field.unmount).toHaveBeenCalledTimes(1);
        expect(iframe.isConnected).toBe(true);
        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
        expectErrorState(container, false);
      });

      it.each([false, true])('forces error feedback with a partial DOM and active SDK instance=%s', (hasInstance) => {
        const { controller } = build();
        const card = creditCard();
        const container = renderSecurityCode(card);
        container.querySelector('label').remove();
        const field = buildSdkField();
        if (hasInstance) controller.storeActiveSecurityCodeInstance(field);

        expect(() => {
          controller.forceSecurityCodeValidation(card);
          jest.advanceTimersByTime(150);
        }).not.toThrow();

        expectErrorState(container, true);
        if (hasInstance) {
          expect(field.focus).toHaveBeenCalledTimes(1);
          expect(field.blur).toHaveBeenCalledTimes(1);
        }
      });
    });
  });

  describe('mountSecurityCodeField', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    const renderCvvContainer = (token) => {
      document.body.innerHTML = `
        <div id="mp-super-token-security-code-container-${token}">
          <label class="mp-super-token-security-code-label"></label>
          <div id="mp-super-token-security-code-input-${token}" class="mp-super-token-security-code-input"></div>
          <span class="mp-super-token-security-code-tooltip"></span>
          <div id="mp-input-with-tooltip-helper-error"></div>
          <span id="mp-super-token-security-code-error-message"></span>
        </div>
      `;
    };

    it.each(['classic', 'blocks', 'order_pay'])('recovers one CVV field for a retry in %s', async (layout) => {
      const field = buildSdkField();
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'fixture-card-id' }),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      if (layout === 'order_pay') {
        document.body.insertAdjacentHTML('beforeend', '<form id="order_review"></form>');
      }
      const oldForm = {
        formMounted: true,
        form: { unmount: jest.fn(() => { throw new Error('MercadoPago.js - CardForm is not mounted'); }) },
      };
      if (layout !== 'blocks') window.mpCustomCheckoutHandler = { cardForm: oldForm };

      controller.storeActivePaymentMethod(card);
      await controller.updateSecurityCode(layout === 'order_pay' ? undefined : layout);
      controller.clearActivePaymentMethod();
      controller.observeCvvRecovery(card);
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });
      await controller.updateSecurityCode(layout === 'order_pay' ? undefined : layout);
      jest.advanceTimersByTime(15000);

      if (layout !== 'blocks') expect(oldForm.formMounted).toBe(false);
      expect(sdk.fields.create).toHaveBeenCalledTimes(1);
      expect(document.querySelectorAll(`#mp-super-token-security-code-input-${card.token} iframe`)).toHaveLength(1);
      expect(sdk.updatePseudotoken).toHaveBeenCalledTimes(2);
      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_recovery'))
        .toEqual([['super_token_cvv_recovery', '1', layout, 'ready']]);
    });

    it.each([
      ['another card', creditCard({ token: 'other_card', card: { card_number: { last_four_digits: '9876' } } })],
      ['the same card with optional CVV', creditCard({ security_code_settings: { mode: 'optional', length: 3 } })],
    ])('ends CVV recovery when the buyer returns to %s', (_scenario, method) => {
      const { controller, metrics, sdk } = build();
      const card = creditCard();

      controller.observeCvvRecovery(card);
      controller.storeActivePaymentMethod(method);
      jest.advanceTimersByTime(15000);

      expect(sdk.fields.create).not.toHaveBeenCalled();
      expect(metrics.sendMetric.mock.calls.some(([name]) => name === 'super_token_cvv_recovery')).toBe(false);
    });

    it('reports a missing CVV field once when the retry cannot restore the saved card', () => {
      const { controller, metrics } = build();
      const card = creditCard();
      const context = { checkout_row: 'chopro' };
      setCheckoutTelemetryContext(context);
      try {
        controller.observeCvvRecovery(card);
        jest.advanceTimersByTime(30000);
      } finally {
        setCheckoutTelemetryContext({ checkout_row: 'chocustom' });
      }

      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_recovery'))
        .toEqual([['super_token_cvv_recovery', '1', 'classic', 'field_missing']]);
    });

    it.each([
      ['same secure iframe and new conventional form', false, 'same__appeared'],
      ['replaced secure iframe and new conventional form', true, 'changed__appeared'],
    ])('reports the same attempt after CVV validation with %s', async (_scenario, replaceCvv, expected) => {
      const field = buildSdkField();
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'CARD_1' }),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockRejectedValue(
            ['cardNumber', 'expirationMonth', 'securityCode'].map(field => ({
              field, details: { reason: 'empty_value' },
            })),
          ),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      const cvvHost = document.getElementById(`mp-super-token-security-code-input-${card.token}`);
      cvvHost.appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });

      if (replaceCvv) cvvHost.replaceChildren(document.createElement('iframe'));
      document.body.insertAdjacentHTML('beforeend', '<div id="form-checkout__cardNumber-container"><iframe></iframe></div>');
      field.handlers.validityChange({ errorMessages: [] });
      await expect(controller.updateSecurityCode()).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      const attemptEvents = metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_update_attempt');
      expect(attemptEvents).toEqual([[
        'super_token_cvv_update_attempt', 'failure',
        `classic__create_card_token__number_expiration_cvv_empty__present__valid__${expected}`,
      ]]);
    });

    it('uses the revalidated CVV as the baseline when the new-card form appeared while CVV was invalid', async () => {
      const field = buildSdkField();
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'fixture-card-id' }),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockRejectedValue(
            ['cardNumber', 'expirationMonth', 'securityCode'].map(name => ({
              field: name, details: { reason: 'empty_value' },
            })),
          ),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      document.getElementById(`mp-super-token-security-code-input-${card.token}`)
        .appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();

      field.handlers.validityChange({ errorMessages: [] });
      field.handlers.validityChange({ errorMessages: [{ cause: 'invalid_type' }] });
      document.body.insertAdjacentHTML('beforeend', '<div id="form-checkout__cardNumber-container"><iframe></iframe></div>');
      field.handlers.validityChange({ errorMessages: [] });
      await expect(controller.updateSecurityCode()).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_update_attempt')).toEqual([[
        'super_token_cvv_update_attempt', 'failure',
        'classic__create_card_token__number_expiration_cvv_empty__present__valid__same__unchanged',
      ]]);
    });

    it('sends one bounded Core Monitor event if the conventional form is replaced while card lookup is pending', async () => {
      const previousFetch = global.fetch;
      global.fetch = jest.fn().mockResolvedValue({});
      const field = buildSdkField();
      let completeLookup;
      const sdk = buildSdk({
        getSDKInstanceId: () => 'fixture-sdk',
        getCardId: jest.fn(() => new Promise(resolve => { completeLookup = resolve; })),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const params = buildParams({ plugin_version: '8.9.7', cust_id: 'fixture-seller' });
      const metrics = new CoreMonitorMetricsAdapter(sdk, '1.2.16', params);
      const { controller } = build({ sdk, metrics });
      const card = creditCard();

      try {
        renderCvvContainer(card.token);
        document.getElementById(`mp-super-token-security-code-input-${card.token}`)
          .appendChild(document.createElement('iframe'));
        document.body.insertAdjacentHTML('beforeend', '<div id="form-checkout__cardNumber-container"><iframe></iframe></div>');
        controller.storeActivePaymentMethod(card);
        controller.mountSecurityCodeField(card);
        jest.advanceTimersByTime(200);
        field.handlers.ready();
        field.handlers.validityChange({ errorMessages: [] });

        const attempt = controller.updateSecurityCode();
        document.getElementById('form-checkout__cardNumber-container').replaceChildren(document.createElement('iframe'));
        completeLookup({ card_id: 'fixture-card-id' });
        await attempt;

        const events = global.fetch.mock.calls
          .filter(([url]) => url.endsWith('/super_token_cvv_update_attempt'))
          .map(([, options]) => JSON.parse(options.body));
        expect(events).toEqual([expect.objectContaining({
          value: 'success',
          message: 'classic__update_pseudotoken__none__present__valid__same__replaced',
          plugin_version: '8.9.7',
          details: expect.objectContaining({ js_version: '1.2.16', cust_id: 'fixture-seller' }),
        })]);
        expect(JSON.stringify(events)).not.toMatch(/fixture-card|tok_visa/);
      } finally {
        global.fetch = previousFetch;
      }
    });

    it.each([
      ['selecting a new card', controller => controller.onSelectNewCardPaymentMethod()],
      ['resetting checkout', controller => controller.reset()],
    ])('discards the old CVV snapshot after %s during card lookup', async (_scenario, invalidateSelection) => {
      const field = buildSdkField();
      let completeLookup;
      const sdk = buildSdk({
        getCardId: jest.fn(() => new Promise(resolve => { completeLookup = resolve; })),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      document.getElementById(`mp-super-token-security-code-input-${card.token}`)
        .appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });

      const attempt = controller.updateSecurityCode();
      invalidateSelection(controller);
      // A later selection can reuse the same saved-card token.
      controller.storeActivePaymentMethod(card);
      completeLookup({ card_id: 'fixture-card-id' });
      await attempt;

      const attemptEvents = metrics.sendMetric.mock.calls
        .filter(([name]) => name === 'super_token_cvv_update_attempt');
      expect(attemptEvents).toEqual([[
        'super_token_cvv_update_attempt', 'success',
        'classic__update_pseudotoken__none__present__unobserved__unknown__unknown',
      ]]);
    });

    it.each([
      ['preserved selection', false, 'valid__same__missing'],
      ['changed selection', true, 'unobserved__unknown__unknown'],
    ])('reports a rejected card lookup with %s', async (_scenario, switchCard, observation) => {
      const field = buildSdkField();
      let rejectLookup;
      const sdk = buildSdk({
        getCardId: jest.fn(() => new Promise((_resolve, reject) => { rejectLookup = reject; })),
        fields: { create: jest.fn(() => field), createCardToken: jest.fn() },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      document.getElementById(`mp-super-token-security-code-input-${card.token}`)
        .appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });

      const attempt = controller.updateSecurityCode();
      if (switchCard) controller.onSelectNewCardPaymentMethod();
      rejectLookup(new Error('Card lookup failed'));
      await expect(attempt).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      expect(sdk.fields.createCardToken).not.toHaveBeenCalled();
      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_update_attempt')).toEqual([[
        'super_token_cvv_update_attempt', 'failure',
        `classic__get_card_id__other_error__not_checked__${observation}`,
      ]]);
    });

    it.each([
      ['resolves', 'success', 'update_pseudotoken__none__present'],
      ['rejects', 'failure', 'get_card_id__other_error__not_checked'],
    ])('reports an unknown observation when Blocks unmounts the CVV field and the card lookup %s', async (outcome, value, stage) => {
      const field = buildSdkField();
      let settleLookup;
      const sdk = buildSdk({
        getCardId: jest.fn(() => new Promise((resolve, reject) => {
          settleLookup = () => (outcome === 'resolves' ? resolve({ card_id: 'fixture-card-id' }) : reject(new Error('lookup')));
        })),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      const host = document.getElementById(`mp-super-token-security-code-input-${card.token}`);
      host.appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });

      const attempt = controller.updateSecurityCode();
      controller.unmountActiveSecurityCodeInstance();
      host.replaceChildren();
      settleLookup();
      if (outcome === 'resolves') await attempt;
      else await expect(attempt).rejects.toThrow('UPDATE_SECURITY_CODE_ERROR');

      expect(field.unmount).toHaveBeenCalledTimes(1);
      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_update_attempt')).toEqual([[
        'super_token_cvv_update_attempt', value,
        `classic__${stage}__unobserved__unknown__unknown`,
      ]]);
    });

    it('keeps the CVV snapshot when the same selection remounts its field, so the replaced iframe stays visible', async () => {
      const field = buildSdkField();
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'fixture-card-id' }),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      const host = document.getElementById(`mp-super-token-security-code-input-${card.token}`);
      host.appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);
      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);
      field.handlers.ready();
      field.handlers.validityChange({ errorMessages: [] });

      controller.mountSecurityCodeField(card);
      host.replaceChildren(document.createElement('iframe'));
      await controller.updateSecurityCode();

      expect(metrics.sendMetric.mock.calls.filter(([name]) => name === 'super_token_cvv_update_attempt')).toEqual([[
        'super_token_cvv_update_attempt', 'success',
        'classic__update_pseudotoken__none__present__valid__changed__missing',
      ]]);
    });

    it('labels the attempt with the finalizing checkout when the Blocks registry is filled', async () => {
      window.wc = { wcBlocksRegistry: { getPaymentMethods: () => ({ 'another-gateway': {} }) } };
      const field = buildSdkField();
      const sdk = buildSdk({
        getCardId: jest.fn().mockResolvedValue({ card_id: 'fixture-card-id' }),
        fields: {
          create: jest.fn(() => field),
          createCardToken: jest.fn().mockResolvedValue({ id: 'fixture-card-token' }),
        },
      });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      controller.storeActivePaymentMethod(card);

      try {
        await controller.updateSecurityCode('classic');
        await controller.updateSecurityCode();
      } finally {
        delete window.wc;
      }

      expect(metrics.sendMetric.mock.calls
        .filter(([name]) => name === 'super_token_cvv_update_attempt')
        .map(([, , message]) => message.split('__')[0])).toEqual(['classic', 'blocks']);
    });

    it('attributes a CVV interaction to the connected field after rehosting, while late mount results keep their original context', () => {
      const previousFetch = global.fetch;
      global.fetch = jest.fn().mockResolvedValue({});
      const field = buildSdkField();
      const sdk = buildSdk({ fields: { create: jest.fn(() => field), createCardToken: jest.fn() } });
      const params = buildParams({ plugin_version: '8.10.3', platform_version: '10.3.0', cust_id: 'fixture' });
      const metrics = new CoreMonitorMetricsAdapter(sdk, '1.2.14', params);
      const { controller } = build({ sdk, params, metrics });
      const card = creditCard();
      renderCvvContainer(card.token);
      const container = document.body.firstElementChild;
      const proHost = document.createElement('div');
      proHost.className = 'mp-fp-cho-pro-host';
      document.body.appendChild(proHost);
      proHost.appendChild(container);
      setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
      const payloads = (name) => global.fetch.mock.calls
        .filter(([url]) => url.endsWith(`/${name}`))
        .map(([, options]) => JSON.parse(options.body).details);
      try {
        controller.mountSecurityCodeField(card);
        jest.advanceTimersByTime(200);
        document.body.appendChild(container);
        // Deliberately keep the page row contrary to the field's actual owner.
        setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_A' });
        field.handlers.validityChange({ errorMessages: [] });
        expect(payloads('super_token_cvv_filled')).toEqual([
          expect.objectContaining({ checkout_row: 'chocustom', ab_variant: 'cho_pro_A' }),
        ]);

        field.handlers.ready();
        expect(payloads('super_token_cvv_field_ready')).toEqual([
          expect.objectContaining({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' }),
        ]);
        container.remove();
        setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'cho_pro_A' });
        field.handlers.validityChange({ errorMessages: [] });
        expect(payloads('super_token_cvv_filled').at(-1)).toMatchObject({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
      } finally {
        global.fetch = previousFetch;
        setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'not_available' });
      }
    });

    it.each(['chopro', 'chocustom'])('dispatches real CVV events for %s, following connected rehosting and preserving detached origin', (row) => {
      const field = buildSdkField();
      const sdk = buildSdk({ fields: { create: jest.fn(() => field), createCardToken: jest.fn() } });
      const { controller } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      const container = document.body.firstElementChild;
      const host = document.createElement('div');
      if (row === 'chopro') host.className = 'mp-fp-cho-pro-host';
      document.body.appendChild(host);
      host.appendChild(container);
      window.MPCheckoutFieldsDispatcher = loadFile(
        path.resolve(process.cwd(), 'assets/js/checkouts/mp-checkout-fields-dispatcher.js'),
        'MPCheckoutFieldsDispatcher',
      );
      const events = [];
      const listener = (event) => events.push(event.detail);
      document.addEventListener('mp_checkout_field_super_token_cvv_filled', listener);
      try {
        controller.mountSecurityCodeField(card);
        jest.advanceTimersByTime(200);
        field.handlers.validityChange({ errorMessages: [{ cause: 'invalid' }] });
        expect(events).toEqual([]);
        field.handlers.validityChange({ errorMessages: [] });

        host.classList.toggle('mp-fp-cho-pro-host');
        field.handlers.validityChange({ errorMessages: [] });
        host.remove();
        field.handlers.validityChange({ errorMessages: [] });

        expect(events).toEqual([
          { checkout_row: row },
          { checkout_row: row === 'chopro' ? 'chocustom' : 'chopro' },
          { checkout_row: row },
        ]);
      } finally {
        document.removeEventListener('mp_checkout_field_super_token_cvv_filled', listener);
      }
    });

    it('Given a CVV-required card, When mounted, Then it wires the SDK field and stores the ready instance', () => {
      const field = buildSdkField();
      const sdk = buildSdk({ fields: { create: jest.fn(() => field), createCardToken: jest.fn() } });
      const { controller, metrics } = build({ sdk });
      const card = creditCard();
      renderCvvContainer(card.token);
      document.getElementById(`mp-super-token-security-code-input-${card.token}`)
        .appendChild(document.createElement('iframe'));
      controller.storeActivePaymentMethod(card);

      controller.mountSecurityCodeField(card);
      jest.advanceTimersByTime(200);

      expect(sdk.fields.create).toHaveBeenCalledWith('securityCode', expect.objectContaining({ placeholder: '123' }));
      expect(field.mount).toHaveBeenCalledWith(`mp-super-token-security-code-input-${card.token}`);

      field.handlers.ready();
      expect(field.update).toHaveBeenCalledWith({ settings: card.security_code_settings });
      expect(controller.securityFieldsActiveInstance).toBe(field);
      expect(metrics.sendMetric).toHaveBeenCalledWith('super_token_cvv_field_ready', 'true', '');

      field.handlers.validityChange({ errorMessages: [] });
      expect(controller.verifyIsSecurityCodeReferenceTrue(card)).toBe(true);
      expect(metrics.sendMetric).toHaveBeenCalledWith('super_token_cvv_filled', 'true', '');
    });

    it('Given a method that does not require a CVV, When mounted, Then it is a no-op', () => {
      const sdk = buildSdk({ fields: { create: jest.fn(), createCardToken: jest.fn() } });
      const { controller } = build({ sdk });

      controller.mountSecurityCodeField(accountMoney());
      jest.advanceTimersByTime(200);

      expect(sdk.fields.create).not.toHaveBeenCalled();
    });
  });

  describe('excludeRecaptchaFromPreValidation', () => {
    it('Given a checkout form with a captcha, When the spy runs on a non-submit serialize, Then it disables the field around serialization', () => {
      document.body.innerHTML = '<form class="checkout"><input name="payment_method" type="radio" value="woo-mercado-pago-custom" checked><input name="g-recaptcha-response" value="tok" /></form>';
      const originalSerialize = jest.fn(function () {
        return 'serialized';
      });
      window.jQuery = { fn: { serialize: originalSerialize } };
      const { controller, metrics } = build();

      controller.excludeRecaptchaFromPreValidation();
      expect(window.jQuery.fn.serialize.__mpRecaptchaSpy).toBe(true);

      const form = document.querySelector('form.checkout');
      window.jQuery.fn.serialize.apply([form], []);

      expect(originalSerialize).toHaveBeenCalled();
      expect(metrics.captchaFieldToggledOnPreValidation).toHaveBeenCalledWith('disabled', 'g-recaptcha-response');
      expect(metrics.captchaFieldToggledOnPreValidation).toHaveBeenCalledWith('enabled', 'g-recaptcha-response');
      expect(form.querySelector('[name="g-recaptcha-response"]').disabled).toBe(false);
    });

    it('preserves the real Pix CAPTCHA after the card installed its serializer wrapper', () => {
      document.body.innerHTML = '<form class="checkout"><input name="payment_method" type="radio" value="woo-mercado-pago-custom" checked><input name="g-recaptcha-response" value="captcha-fixture"></form>';
      const form = document.querySelector('form');
      window.jQuery = { fn: { serialize() { return new URLSearchParams(new FormData(this[0])).toString(); } } };
      const { controller } = build();
      controller.excludeRecaptchaFromPreValidation();
      window.mpEventHandler = { mercado_pago_submit: false };
      expect(new URLSearchParams(window.jQuery.fn.serialize.call([form])).has('g-recaptcha-response')).toBe(false);
      form.elements.payment_method.value = 'woo-mercado-pago-pix';
      expect(new URLSearchParams(window.jQuery.fn.serialize.call([form])).get('g-recaptcha-response')).toBe('captcha-fixture');
      form.elements.payment_method.value = 'woo-mercado-pago-custom';
      window.mpEventHandler.mercado_pago_submit = true;
      expect(new URLSearchParams(window.jQuery.fn.serialize.call([form])).get('g-recaptcha-response')).toBe('captcha-fixture');
    });

    // Cross-version contract (docs/agent/contracts.md, "Captcha serialize marker"): plugin versions
    // that strip the captcha from the pre-validation body themselves mark jQuery.fn.serialize before
    // the runtime loads; the CDN runtime, shared by every installed version, must then stay out.
    it('Given serialize already marked by the plugin, When hideSuperTokenError runs, Then serialize is not replaced and no toggle metric is sent', () => {
      document.body.innerHTML = '<form class="checkout"><input name="g-recaptcha-response" value="tok" /></form>';
      const markedSerialize = jest.fn(function () {
        return 'serialized';
      });
      markedSerialize.__mpRecaptchaSpy = true;
      window.jQuery = { fn: { serialize: markedSerialize } };
      const { controller, metrics } = build();

      controller.hideSuperTokenError();
      window.jQuery.fn.serialize.apply([document.querySelector('form.checkout')], []);

      expect(window.jQuery.fn.serialize).toBe(markedSerialize);
      expect(document.querySelector('[name="g-recaptcha-response"]').disabled).toBe(false);
      expect(metrics.captchaFieldToggledOnPreValidation).not.toHaveBeenCalled();
      expect(metrics.errorToExcludeRecaptchaFromPreValidation).not.toHaveBeenCalled();
    });

    it('Given jQuery.fn.serialize is unavailable, When invoked, Then it reports the unavailable metric', () => {
      document.body.innerHTML = '<form class="checkout"><input name="g-recaptcha-response" value="tok" /></form>';
      const { controller, metrics } = build();

      controller.excludeRecaptchaFromPreValidation();

      expect(metrics.errorToExcludeRecaptchaFromPreValidation).toHaveBeenCalledWith(
        'serialize_unavailable',
        'jQuery.fn.serialize is not available',
      );
    });
  });

  describe('variant view lifecycle', () => {
    it('Given a payment-method row, When selected, Then common state is applied and decoration delegates to the active variant', () => {
      const row = document.createElement('article');
      const { controller, variantView } = build();

      controller.selectPaymentMethod(row);

      expect(row.classList.contains('mp-super-token-payment-method__selected')).toBe(true);
      expect(row.getAttribute('aria-selected')).toBe('true');
      expect(variantView.decorateSelection).toHaveBeenCalledWith(row);
    });

    it('Given a selected row, When deselected, Then common state is cleared and decoration delegates to the active variant', () => {
      document.body.innerHTML = `
        <div id="mp-checkout-super-token-root">
          <article class="mp-super-token-payment-method__selected" aria-selected="true"></article>
        </div>
      `;
      const root = document.getElementById('mp-checkout-super-token-root');
      const row = root.querySelector('article');
      const { controller, variantView } = build();

      controller.deselectAllPaymentMethods();

      expect(row.classList.contains('mp-super-token-payment-method__selected')).toBe(false);
      expect(row.getAttribute('aria-selected')).toBe('false');
      expect(variantView.clearSelectionDecoration).toHaveBeenCalledWith(root);
    });

    it('Given the Super Token root, When reset, Then variant-specific chrome is reset through the active view', () => {
      document.body.innerHTML = '<div id="mp-checkout-super-token-root"></div>';
      const root = document.getElementById('mp-checkout-super-token-root');
      const { controller, variantView } = build();

      controller.reset();

      expect(variantView.reset).toHaveBeenCalledWith(root);
    });
  });

  describe('DOM visibility primitives', () => {
    it('Given a wallet button and card flags, When hidden and shown, Then their display toggles', () => {
      document.body.innerHTML = `
        <div class="mp-wallet-button-container-wrapper"></div>
        <div class="mp-checkout-custom-card-flags"></div>
      `;
      const { controller } = build();

      controller.hideWalletButton();
      controller.hideCardFlags();
      expect(document.querySelector('.mp-wallet-button-container-wrapper').style.display).toBe('none');
      expect(document.querySelector('.mp-checkout-custom-card-flags').style.display).toBe('none');

      controller.showWalletButton();
      controller.showCardFlags();
      expect(document.querySelector('.mp-wallet-button-container-wrapper').style.display).toBe('flex');
      expect(document.querySelector('.mp-checkout-custom-card-flags').style.display).toBe('flex');
    });
  });

  const debitCard = (overrides = {}) =>
    creditCard({ id: 'master_debit', token: 'tok_debit', type: 'debit_card', ...overrides });
  const prepaidCard = (overrides = {}) =>
    creditCard({ id: 'prepaid', token: 'tok_prepaid', type: 'prepaid_card', ...overrides });
  const consumerCredits = (overrides = {}) => ({
    id: 'consumer_credits',
    token: 'tok_credits',
    name: 'Mercado Crédito',
    thumbnail: 'credits.png',
    type: 'digital_currency',
    credits_pricing_id: 'cp_1',
    installments: [],
    ...overrides,
  });

  describe('getSelectedPreloadedPaymentMethodFromActivePaymentMethods', () => {
    it('Given a preloaded selection present among active methods, When resolved, Then the matching active method is returned', () => {
      const { controller } = build();
      const card = creditCard();
      controller.storePaymentMethodsInMemory([accountMoney(), card]);
      controller.storeSelectedPreloadedPaymentMethod(creditCard());

      expect(controller.getSelectedPreloadedPaymentMethodFromActivePaymentMethods()).toBe(card);
    });

    it('Given no preloaded selection, When resolved, Then it returns undefined', () => {
      const { controller } = build();
      controller.storePaymentMethodsInMemory([creditCard()]);

      expect(controller.getSelectedPreloadedPaymentMethodFromActivePaymentMethods()).toBeUndefined();
    });
  });

  describe('selectPreloadedPaymentMethod', () => {
    it('Given no preloaded method among active methods, When invoked, Then it reports the not-found metric and does not select', async () => {
      const { controller, metrics } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();
      controller.storePaymentMethodsInMemory([]);

      await controller.selectPreloadedPaymentMethod();

      expect(metrics.sendMetric).toHaveBeenCalledWith('super_token_preloaded_method_not_found', 'true', '');
      expect(onSelect).not.toHaveBeenCalled();
    });

    it('Given a preloaded method without a DOM element, When invoked, Then it does not store or select', async () => {
      const { controller } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();
      const card = creditCard();
      controller.storePaymentMethodsInMemory([card]);
      controller.storeSelectedPreloadedPaymentMethod(card);

      await controller.selectPreloadedPaymentMethod();

      expect(controller.getActivePaymentMethod()).toBeNull();
      expect(onSelect).not.toHaveBeenCalled();
    });

    it('Given a preloaded method with its DOM element, When invoked, Then it becomes active and is selected', async () => {
      const { controller } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();
      const card = creditCard();
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storePaymentMethodsInMemory([card]);
      controller.storeSelectedPreloadedPaymentMethod(card);

      await controller.selectPreloadedPaymentMethod();

      expect(controller.getActivePaymentMethod()).toBe(card);
      expect(onSelect).toHaveBeenCalledWith(element, card);
    });
  });

  describe('selectLastPaymentMethodChoosen', () => {
    it('Given no last chosen method, When invoked, Then it does nothing', () => {
      const { controller } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();

      controller.selectLastPaymentMethodChoosen();

      expect(onSelect).not.toHaveBeenCalled();
    });

    it('Given a last chosen method without a DOM element, When invoked, Then it does not select', () => {
      const { controller } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();
      controller.storeActivePaymentMethod(creditCard());

      controller.selectLastPaymentMethodChoosen();

      expect(onSelect).not.toHaveBeenCalled();
    });

    it('Given a last chosen method with its DOM element, When invoked, Then it is re-selected', () => {
      const { controller } = build();
      const onSelect = jest.spyOn(controller, 'onSelectSuperTokenPaymentMethod').mockResolvedValue();
      const card = creditCard();
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storeActivePaymentMethod(card);

      controller.selectLastPaymentMethodChoosen();

      expect(onSelect).toHaveBeenCalledWith(element, card);
    });
  });

  describe('installmentsWasSelected', () => {
    const renderInstallmentsSelect = (controller, card, value) => {
      const select = document.createElement('select');
      select.id = `mp-super-token-installments-select-${controller.paymentMethodIdentifier(card)}`;
      const option = document.createElement('option');
      option.value = value;
      select.appendChild(option);
      select.value = value;
      document.body.appendChild(select);
      return select;
    };

    it('Given an installments select with a value, When queried, Then it returns true', () => {
      const { controller } = build();
      const card = creditCard();
      renderInstallmentsSelect(controller, card, '3');

      expect(controller.installmentsWasSelected(card)).toBe(true);
    });

    it('Given an installments select with an empty value, When queried, Then it returns false', () => {
      const { controller } = build();
      const card = creditCard();
      renderInstallmentsSelect(controller, card, '');

      expect(controller.installmentsWasSelected(card)).toBe(false);
    });

    it('Given no installments select, When queried, Then it returns false', () => {
      const { controller } = build();

      expect(controller.installmentsWasSelected(creditCard())).toBe(false);
    });
  });

  describe('setInstallmentsErrorState', () => {
    const renderInstallmentsGroup = (controller, card) => {
      const identifier = controller.paymentMethodIdentifier(card);
      document.body.innerHTML = `
        <select id="mp-super-token-installments-select-${identifier}"></select>
        <label for="mp-super-token-installments-select-${identifier}"></label>
        <div id="mp-super-token-installments-error-${identifier}" style="display: none;"></div>
      `;
      return {
        select: document.getElementById(`mp-super-token-installments-select-${identifier}`),
        label: document.querySelector(`label[for="mp-super-token-installments-select-${identifier}"]`),
        error: document.getElementById(`mp-super-token-installments-error-${identifier}`),
      };
    };

    it('Given the installments group, When an error is set, Then error styling is applied', () => {
      const { controller } = build();
      const card = creditCard();
      const { select, label, error } = renderInstallmentsGroup(controller, card);

      controller.setInstallmentsErrorState(card, true);

      expect(error.style.display).toBe('flex');
      expect(select.classList.contains('mp-super-token-error')).toBe(true);
      expect(label.classList.contains('mp-super-token-label-error')).toBe(true);
    });

    it('Given an errored installments group, When the error is cleared, Then error styling is removed', () => {
      const { controller } = build();
      const card = creditCard();
      const { select, label, error } = renderInstallmentsGroup(controller, card);
      controller.setInstallmentsErrorState(card, true);

      controller.setInstallmentsErrorState(card, false);

      expect(error.style.display).toBe('none');
      expect(select.classList.contains('mp-super-token-error')).toBe(false);
      expect(label.classList.contains('mp-super-token-label-error')).toBe(false);
    });

    it('Given a missing installments group, When invoked, Then it is a no-op', () => {
      const { controller } = build();

      expect(() => controller.setInstallmentsErrorState(creditCard(), true)).not.toThrow();
    });
  });

  describe('forceSecurityCodeValidation', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    const renderSecurityContainer = (token, withError = false) => {
      const container = document.createElement('div');
      container.id = `mp-super-token-security-code-container-${token}`;
      if (withError) container.classList.add('error');
      document.body.appendChild(container);
      return container;
    };

    it('Given no security code container, When invoked, Then it does nothing', () => {
      const { controller } = build();
      const toggle = jest.spyOn(controller, 'toggleSecurityCodeErrorMessage');

      controller.forceSecurityCodeValidation(creditCard());

      expect(toggle).not.toHaveBeenCalled();
    });

    it('Given no active security field instance, When invoked, Then the invalid-type message is shown immediately', () => {
      const { controller } = build();
      const card = creditCard();
      renderSecurityContainer(card.token);
      controller.securityFieldsActiveInstance = null;
      const toggle = jest.spyOn(controller, 'toggleSecurityCodeErrorMessage').mockImplementation(() => {});

      controller.forceSecurityCodeValidation(card);

      expect(toggle).toHaveBeenCalledWith('invalid_type', card);
    });

    it('Given an active field and no error after blur, When invoked, Then it focuses, blurs and shows the invalid-type message', () => {
      const { controller } = build();
      const card = creditCard();
      renderSecurityContainer(card.token, false);
      const field = buildSdkField();
      controller.securityFieldsActiveInstance = field;
      const toggle = jest.spyOn(controller, 'toggleSecurityCodeErrorMessage').mockImplementation(() => {});

      controller.forceSecurityCodeValidation(card);
      jest.advanceTimersByTime(150);

      expect(field.focus).toHaveBeenCalled();
      expect(field.blur).toHaveBeenCalled();
      expect(toggle).toHaveBeenCalledWith('invalid_type', card);
    });

    it('Given an active field and an error after blur, When invoked, Then it does not show the invalid-type message', () => {
      const { controller } = build();
      const card = creditCard();
      renderSecurityContainer(card.token, true);
      controller.securityFieldsActiveInstance = buildSdkField();
      const toggle = jest.spyOn(controller, 'toggleSecurityCodeErrorMessage').mockImplementation(() => {});

      controller.forceSecurityCodeValidation(card);
      jest.advanceTimersByTime(150);

      expect(toggle).not.toHaveBeenCalled();
    });
  });

  describe('forceShowValidationErrors', () => {
    it('Given no active payment method, When invoked, Then it does nothing', () => {
      const { controller } = build();
      const forceCvv = jest.spyOn(controller, 'forceSecurityCodeValidation');

      controller.forceShowValidationErrors();

      expect(forceCvv).not.toHaveBeenCalled();
    });

    it('Given a non-card active method, When invoked, Then it does nothing', () => {
      const { controller } = build();
      const setError = jest.spyOn(controller, 'setInstallmentsErrorState');
      controller.storeActivePaymentMethod(accountMoney());

      controller.forceShowValidationErrors();

      expect(setError).not.toHaveBeenCalled();
    });

    it('Given a credit card missing its DOM element, When invoked, Then it does nothing', () => {
      const { controller } = build();
      const setError = jest.spyOn(controller, 'setInstallmentsErrorState');
      controller.storeActivePaymentMethod(creditCard());

      controller.forceShowValidationErrors();

      expect(setError).not.toHaveBeenCalled();
    });

    it('Given a credit card requiring CVV without a true reference and without installments, When invoked, Then it forces both validations and scrolls', () => {
      const { controller } = build();
      const card = creditCard();
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storeActivePaymentMethod(card);
      const forceCvv = jest.spyOn(controller, 'forceSecurityCodeValidation').mockImplementation(() => {});
      const setError = jest.spyOn(controller, 'setInstallmentsErrorState').mockImplementation(() => {});
      const scrollSpy = jest.spyOn(element, 'scrollIntoView');

      controller.forceShowValidationErrors();

      expect(forceCvv).toHaveBeenCalledWith(card);
      expect(setError).toHaveBeenCalledWith(card, true);
      expect(scrollSpy).toHaveBeenCalledWith({ behavior: 'smooth' });
    });

    it('Given a credit card whose CVV reference is already true, When invoked, Then it does not force the CVV validation', () => {
      const { controller } = build();
      const card = creditCard();
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storeActivePaymentMethod(card);
      controller.setSecurityCodeReferenceTrue(card);
      const forceCvv = jest.spyOn(controller, 'forceSecurityCodeValidation').mockImplementation(() => {});
      jest.spyOn(controller, 'setInstallmentsErrorState').mockImplementation(() => {});

      controller.forceShowValidationErrors();

      expect(forceCvv).not.toHaveBeenCalled();
    });
  });

  describe('isSelectedPaymentMethodValid', () => {
    it('Given no active method, When validated, Then it returns false', () => {
      const { controller } = build();

      expect(controller.isSelectedPaymentMethodValid()).toBe(false);
    });

    it('Given account money is active, When validated, Then it returns true', () => {
      const { controller } = build();
      controller.storeActivePaymentMethod(accountMoney());

      expect(controller.isSelectedPaymentMethodValid()).toBe(true);
    });

    it('Given a prepaid card is active, When validated, Then it returns true', () => {
      const { controller } = build();
      controller.storeActivePaymentMethod(prepaidCard());

      expect(controller.isSelectedPaymentMethodValid()).toBe(true);
    });

    it('Given the new-card option is active, When validated, Then it returns true', () => {
      const { controller } = build();
      controller.storeActivePaymentMethod(creditCard({ id: 'new_card' }));

      expect(controller.isSelectedPaymentMethodValid()).toBe(true);
    });

    it('Given a credit card without its DOM element, When validated, Then it returns false', () => {
      const { controller } = build();
      controller.storeActivePaymentMethod(creditCard());

      expect(controller.isSelectedPaymentMethodValid()).toBe(false);
    });

    it('Given a credit card that does not require CVV, When validated, Then it returns true', () => {
      const { controller } = build();
      const card = creditCard({ security_code_settings: { mode: 'optional', length: 3 } });
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storeActivePaymentMethod(card);

      expect(controller.isSelectedPaymentMethodValid()).toBe(true);
    });

    it('Given a CVV-required card without an active security field, When validated, Then it returns false', () => {
      const { controller } = build();
      const card = creditCard();
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(card);
      document.body.appendChild(element);
      controller.storeActivePaymentMethod(card);
      controller.securityFieldsActiveInstance = null;

      expect(controller.isSelectedPaymentMethodValid()).toBe(false);
    });

    describe('with a current CVV mount', () => {
      beforeEach(() => jest.useFakeTimers());
      afterEach(() => jest.useRealTimers());

      const mountValidatedCvvCard = () => {
        const field = buildSdkField();
        const sdk = buildSdk({ fields: { create: jest.fn(() => field) } });
        const { controller } = build({ sdk });
        const card = creditCard();
        const element = document.createElement('article');
        element.id = controller.paymentMethodIdentifier(card);
        const container = buildSecurityCodeField(card, buildViewDeps());
        element.appendChild(container);
        document.body.appendChild(element);
        controller.storeActivePaymentMethod(card);
        controller.mountSecurityCodeField(card);
        jest.advanceTimersByTime(200);
        field.handlers.ready();
        field.handlers.validityChange({ errorMessages: [] });
        return { controller, card, container };
      };

      it('Given a CVV validated on the active secure field, When validated, Then it returns true', () => {
        const { controller } = mountValidatedCvvCard();

        expect(controller.isSelectedPaymentMethodValid()).toBe(true);
      });

      it.each([
        ['reference is not true', (controller, card) => controller.setSecurityCodeReferenceFalse(card)],
        ['container shows an error', (_controller, _card, container) => container.classList.add('error')],
        ['helper error is visible', (_controller, _card, container) => {
          container.querySelector('#mp-input-with-tooltip-helper-error').style.display = 'flex';
        }],
      ])('Given a CVV-required card whose %s, When validated, Then it returns false', (_name, invalidate) => {
        const { controller, card, container } = mountValidatedCvvCard();
        expect(controller.isSelectedPaymentMethodValid()).toBe(true);

        invalidate(controller, card, container);

        expect(controller.isSelectedPaymentMethodValid()).toBe(false);
      });
    });
  });

  describe('validateInstallmentSelection', () => {
    const renderCardWithInstallments = (controller, card, value) => {
      const identifier = controller.paymentMethodIdentifier(card);
      const element = document.createElement('article');
      element.id = identifier;
      const select = document.createElement('select');
      select.id = `mp-super-token-installments-select-${identifier}`;
      const option = document.createElement('option');
      option.value = value;
      select.appendChild(option);
      select.value = value;
      element.appendChild(select);
      document.body.appendChild(element);
    };

    it('Given a credit card with installments dropdown and no selection, When validated, Then it reports the metric, forces errors and returns false', () => {
      const { controller, metrics } = build();
      const card = creditCard();
      renderCardWithInstallments(controller, card, '');
      controller.storeActivePaymentMethod(card);
      const forceErrors = jest.spyOn(controller, 'forceShowValidationErrors').mockImplementation(() => {});

      expect(controller.validateInstallmentSelection()).toBe(false);
      expect(metrics.errorToSubmitWithoutInstallmentSelected).toHaveBeenCalledWith('credit_card');
      expect(forceErrors).toHaveBeenCalled();
    });

    it('Given consumer credits with no installments selected, When validated, Then the metric is tagged consumer_credits', () => {
      const { controller, metrics } = build();
      const credits = consumerCredits();
      renderCardWithInstallments(controller, credits, '');
      controller.storeActivePaymentMethod(credits);
      jest.spyOn(controller, 'forceShowValidationErrors').mockImplementation(() => {});

      expect(controller.validateInstallmentSelection()).toBe(false);
      expect(metrics.errorToSubmitWithoutInstallmentSelected).toHaveBeenCalledWith('consumer_credits');
    });

    it('Given a credit card with an installment already selected, When validated, Then it returns true', () => {
      const { controller, metrics } = build();
      const card = creditCard();
      renderCardWithInstallments(controller, card, '3');
      controller.storeActivePaymentMethod(card);

      expect(controller.validateInstallmentSelection()).toBe(true);
      expect(metrics.errorToSubmitWithoutInstallmentSelected).not.toHaveBeenCalled();
    });

    it('Given no installments dropdown, When validated, Then it returns true', () => {
      const { controller } = build();
      controller.storeActivePaymentMethod(creditCard());

      expect(controller.validateInstallmentSelection()).toBe(true);
    });

    it('Given an unexpected failure while validating, When invoked, Then it reports a metric, forces errors and rethrows', () => {
      const { controller, metrics } = build();
      controller.storeActivePaymentMethod(creditCard());
      jest.spyOn(controller, 'paymentMethodIdentifier').mockImplementation(() => {
        throw new Error('boom');
      });
      const forceErrors = jest.spyOn(controller, 'forceShowValidationErrors').mockImplementation(() => {});

      expect(() => controller.validateInstallmentSelection()).toThrow('boom');
      expect(metrics.sendMetric).toHaveBeenCalledWith('error_to_validate_installment_selection', 'true', 'boom');
      expect(forceErrors).toHaveBeenCalled();
    });
  });

  describe('installments of the selected saved method', () => {
    const rowPresentation = { mercadoPagoCreditCard: () => null, accountMoneyRowClasses: () => [] };
    const rowSession = () => ({
      onSelectPaymentMethod: jest.fn(),
      updateInstallmentsTaxInfo: jest.fn(),
      installmentSelected: jest.fn(),
      reportInstallmentDispatcherMissing: jest.fn(),
    });
    const installmentOptions = (paymentMethod) => paymentMethod.installments.map((item) => ({
      value: `${item.installments}`,
      title: `${item.installments}x`,
      hasBankInterestDisclaimer: false,
    }));
    const withInstallments = (overrides) => creditCard({
      has_esc: false,
      security_code_settings: { mode: 'optional', length: 3 },
      installments: [1, 3, 12].map((count) => ({
        installments: count,
        installment_amount: 100 / count,
        installment_rate: 0,
        installment_rate_collector: ['MERCADOPAGO'],
        total_amount: 100,
        labels: [],
      })),
      ...overrides,
    });
    const cardA = () => withInstallments({ id: 'visa', token: 'tok_a', card: { card_number: { last_four_digits: '1111' } } });
    const cardB = () => withInstallments({ id: 'master', token: 'tok_b', card: { card_number: { last_four_digits: '2222' } } });

    const renderCheckout = () => {
      document.body.innerHTML = `
        <input id="mp_checkout_type" value="custom" />
        <input id="paymentMethodId" />
        <input id="paymentTypeId" />
        <input id="cardTokenId" />
        <input type="hidden" id="cardInstallments" value="1" />
      `;
    };
    const renderCardRow = (card) => {
      const row = buildCardRow(card, buildViewDeps(), rowPresentation, rowSession(), installmentOptions);
      document.body.appendChild(row);
      return row;
    };
    const renderPlainRow = (controller, paymentMethod) => {
      const element = document.createElement('article');
      element.id = controller.paymentMethodIdentifier(paymentMethod);
      document.body.appendChild(element);
      return element;
    };
    const chooseInstallments = (row, value) => {
      const select = row.querySelector('select');
      select.value = value;
      select.dispatchEvent(new Event('change'));
    };
    const posted = () => document.getElementById('cardInstallments').value;

    it('Given 12x on card A and 3x on card B, When the buyer switches A → B → A, Then the posted installments follow the active card', async () => {
      const { controller } = build();
      renderCheckout();
      const a = cardA();
      const b = cardB();
      const rowA = renderCardRow(a);
      const rowB = renderCardRow(b);

      await controller.onSelectSuperTokenPaymentMethod(rowA, a);
      chooseInstallments(rowA, '12');
      expect(posted()).toBe('12');

      await controller.onSelectSuperTokenPaymentMethod(rowB, b);
      expect(posted()).toBe('1');

      chooseInstallments(rowB, '3');
      await controller.onSelectSuperTokenPaymentMethod(rowA, a);
      expect(posted()).toBe('12');
      expect(document.getElementById('cardTokenId').value).toBe('tok_a');
    });

    it('Given 12x on a credit card, When the buyer selects a debit card, Then the posted installments return to 1', async () => {
      const { controller } = build();
      renderCheckout();
      const a = cardA();
      const debit = creditCard({
        id: 'debvisa', token: 'tok_d', type: 'debit_card', has_esc: false,
        security_code_settings: { mode: 'optional', length: 3 }, card: { card_number: { last_four_digits: '3333' } },
      });
      const rowA = renderCardRow(a);
      const debitRow = renderPlainRow(controller, debit);

      await controller.onSelectSuperTokenPaymentMethod(rowA, a);
      chooseInstallments(rowA, '12');
      await controller.onSelectSuperTokenPaymentMethod(debitRow, debit);

      expect(posted()).toBe('1');
    });

    it('Given a row whose installments select has no choice, When selected, Then the posted installments are not changed', async () => {
      const { controller } = build();
      renderCheckout();
      const credits = { id: 'consumer_credits', token: 'tok_cc', type: 'digital_currency' };
      const row = renderPlainRow(controller, credits);
      const select = document.createElement('select');
      select.id = `mp-super-token-installments-select-${controller.paymentMethodIdentifier(credits)}`;
      select.appendChild(document.createElement('option'));
      row.appendChild(select);
      document.getElementById('cardInstallments').value = '6';

      await controller.onSelectSuperTokenPaymentMethod(row, credits);

      expect(posted()).toBe('6');
    });

    const renderCreditsRow = (controller, credits, values, selected) => {
      const row = renderPlainRow(controller, credits);
      const select = document.createElement('select');
      select.id = `mp-super-token-installments-select-${controller.paymentMethodIdentifier(credits)}`;
      values.forEach((value) => {
        const option = document.createElement('option');
        option.value = value;
        select.appendChild(option);
      });
      select.value = selected;
      row.appendChild(select);
      return row;
    };
    const credits = () => ({ id: 'consumer_credits', token: 'tok_cc', type: 'digital_currency' });

    it('Given 12x on card A and credits already on 06, When the buyer selects credits, Then the posted installments become 6', async () => {
      const { controller } = build();
      renderCheckout();
      const a = cardA();
      const rowA = renderCardRow(a);
      const method = credits();
      const creditsRow = renderCreditsRow(controller, method, ['', '03', '06'], '06');

      await controller.onSelectSuperTokenPaymentMethod(rowA, a);
      chooseInstallments(rowA, '12');
      await controller.onSelectSuperTokenPaymentMethod(creditsRow, method);

      expect(posted()).toBe('6');
    });

    describe('reportInstallmentsMismatch', () => {
      const activate = async (controller, card, row) => {
        controller.storePaymentMethodsInMemory([cardA(), cardB()]);
        await controller.onSelectSuperTokenPaymentMethod(row, card);
      };

      it('Given posted installments that differ from the active row, When reported, Then it sends true with the diagnostic details', async () => {
        const { controller, metrics } = build();
        renderCheckout();
        const a = cardA();
        const rowA = renderCardRow(a);
        await activate(controller, a, rowA);
        chooseInstallments(rowA, '12');
        syncCardInstallments('3', 'change');

        controller.reportInstallmentsMismatch();

        expect(metrics.sendMetric).toHaveBeenCalledWith(
          'super_token_installments_mismatch',
          'true',
          'sent=3;visible=12;type=credit_card;brand=visa;last_write=change;methods=2',
        );
      });

      it('Given posted installments equal to the active row, When reported, Then it sends false and does not change the field', async () => {
        const { controller, metrics } = build();
        renderCheckout();
        const b = cardB();
        const rowB = renderCardRow(b);
        await activate(controller, b, rowB);

        controller.reportInstallmentsMismatch();

        expect(metrics.sendMetric).toHaveBeenCalledWith(
          'super_token_installments_mismatch',
          'false',
          'sent=1;visible=1;type=credit_card;brand=master;last_write=selection;methods=2',
        );
        expect(posted()).toBe('1');
      });

      it('Given credits whose posted installments differ from the active row, When reported, Then it sends true typed digital_currency', async () => {
        const { controller, metrics } = build();
        renderCheckout();
        const method = credits();
        const creditsRow = renderCreditsRow(controller, method, ['', '03', '06'], '06');
        controller.storePaymentMethodsInMemory([cardA(), method]);
        await controller.onSelectSuperTokenPaymentMethod(creditsRow, method);
        syncCardInstallments('3', 'change');

        controller.reportInstallmentsMismatch();

        expect(metrics.sendMetric).toHaveBeenCalledWith(
          'super_token_installments_mismatch',
          'true',
          'sent=3;visible=6;type=digital_currency;brand=consumer_credits;last_write=change;methods=2',
        );
      });

      it('Given an active credit card row without an installments select, When reported, Then no metric is sent', async () => {
        // The selection posts the default 1 for such a row; reporting it would count visible=1 for a credit card.
        const { controller, metrics } = build();
        renderCheckout();
        const card = cardA();
        await controller.onSelectSuperTokenPaymentMethod(renderPlainRow(controller, card), card);

        controller.reportInstallmentsMismatch();

        expect(posted()).toBe('1');
        expect(metrics.sendMetric).not.toHaveBeenCalledWith('super_token_installments_mismatch', expect.anything(), expect.anything());
      });

      it('Given an active method without installments, When reported, Then no metric is sent', async () => {
        const { controller, metrics } = build();
        renderCheckout();
        const method = accountMoney();
        await controller.onSelectSuperTokenPaymentMethod(renderPlainRow(controller, method), method);

        controller.reportInstallmentsMismatch();

        expect(metrics.sendMetric).not.toHaveBeenCalledWith('super_token_installments_mismatch', expect.anything(), expect.anything());
      });

      it('Given the metrics adapter throws, When reported, Then the error does not escape', async () => {
        const { controller, metrics } = build();
        renderCheckout();
        const a = cardA();
        await activate(controller, a, renderCardRow(a));
        metrics.sendMetric.mockImplementation(() => {
          throw new Error('metrics down');
        });

        expect(() => controller.reportInstallmentsMismatch()).not.toThrow();
      });
    });
  });

  describe('render orchestration (slice 6c)', () => {
    const appendCustomCheckoutRoot = () => {
      const root = document.createElement('div');
      root.id = 'mp-checkout-super-token-root';
      const parent = document.createElement('div');
      parent.appendChild(root);
      document.body.appendChild(parent);
      return root;
    };

    describe('getAccountPaymentMethods', () => {
      it('Given a super token, When fetching, Then it stores the token and returns the SDK response', async () => {
        const response = { data: [creditCard()] };
        const sdk = buildSdk({ getAccountPaymentMethods: jest.fn().mockResolvedValue(response) });
        const { controller } = build({ sdk });

        const result = await controller.getAccountPaymentMethods('ST_9');

        expect(controller.getSuperToken()).toBe('ST_9');
        expect(sdk.getAccountPaymentMethods).toHaveBeenCalledWith('ST_9');
        expect(result).toBe(response);
      });
    });

    describe('addMercadoPagoPrivacyPolicyFooter', () => {
      it('Given the MLC privacy copy, When adding the footer, Then it renders the Chilean privacy link', () => {
        const root = appendCustomCheckoutRoot();
        const privacyPolicy =
          'Conoce&nbsp;<a href="https://www.mercadopago.cl/privacidad" target="_blank">cómo cuidamos tu privacidad</a>.';
        const { controller } = build({
          params: buildParams({ site_id: 'MLC', mercadopago_privacy_policy: privacyPolicy }),
        });

        controller.addMercadoPagoPrivacyPolicyFooter();

        const footer = root.querySelector('#mp-super-token-privacy-policy-footer');
        const link = footer.querySelector('a');
        expect(footer.textContent).toBe('Conoce\u00a0cómo cuidamos tu privacidad.');
        expect(link.href).toBe('https://www.mercadopago.cl/privacidad');
        expect(link.target).toBe('_blank');
      });

      it('Given localized markup with unsafe attributes, When adding the footer, Then it rebuilds only safe link DOM', () => {
        const root = appendCustomCheckoutRoot();
        const privacyPolicy = 'Conoce&nbsp;<a href="javascript:alert(1)" onclick="alert(1)">tu privacidad</a>.';
        const { controller } = build({
          params: buildParams({ site_id: 'MLC', mercadopago_privacy_policy: privacyPolicy }),
        });

        controller.addMercadoPagoPrivacyPolicyFooter();

        const footer = root.querySelector('#mp-super-token-privacy-policy-footer');
        const link = footer.querySelector('a');
        expect(footer.textContent).toBe('Conoce\u00a0tu privacidad.');
        expect(link.href).toBe('https://www.mercadopago.cl/privacidad');
        expect(link.hasAttribute('onclick')).toBe(false);
        expect(footer.querySelector('script')).toBeNull();
      });

      it('Given unexpected markup in the localized copy, When adding the footer, Then it remains inert text', () => {
        const root = appendCustomCheckoutRoot();
        const privacyPolicy = 'Privacy <img src=x onerror=alert(1)> policy';
        const { controller } = build({
          params: buildParams({ site_id: 'MLC', mercadopago_privacy_policy: privacyPolicy }),
        });

        controller.addMercadoPagoPrivacyPolicyFooter();

        const footer = root.querySelector('#mp-super-token-privacy-policy-footer');
        expect(footer.querySelector('img')).toBeNull();
        expect(footer.querySelector('script')).toBeNull();
        expect(footer.textContent).toContain('<img');
      });

      it('Given the checkout root, When adding the footer, Then it is prepended as the first child', () => {
        const root = appendCustomCheckoutRoot();
        root.appendChild(document.createElement('div'));
        const { controller } = build();

        controller.addMercadoPagoPrivacyPolicyFooter();

        const footer = root.firstChild;
        expect(footer.tagName).toBe('FOOTER');
        expect(footer.id).toBe('mp-super-token-privacy-policy-footer');
        expect(footer.classList.contains('mp-privacy-policy-footer')).toBe(true);
        expect(footer.querySelector('span').textContent).toBe('Privacy policy');
      });

      it('Given no checkout root, When adding the footer, Then it is a no-op', () => {
        const { controller } = build();

        expect(() => controller.addMercadoPagoPrivacyPolicyFooter()).not.toThrow();
        expect(document.querySelector('#mp-super-token-privacy-policy-footer')).toBeNull();
      });
    });

    describe('addHorizontalRow', () => {
      it('Given the checkout root, When adding the row, Then an <hr> is prepended as the first child', () => {
        const root = appendCustomCheckoutRoot();
        root.appendChild(document.createElement('div'));
        const { controller } = build();

        controller.addHorizontalRow();

        const horizontalRow = root.firstChild;
        expect(horizontalRow.tagName).toBe('HR');
        expect(horizontalRow.classList.contains('mp-payment-methods-list-horizontal-row')).toBe(true);
      });
    });

    describe('convertCustomCheckoutAreaToPaymentMethodList', () => {
      it('Given the checkout area, When converted, Then it becomes an accessible listbox and its parent drops the box shadow', () => {
        const parent = document.createElement('div');
        const area = document.createElement('div');
        parent.appendChild(area);
        document.body.appendChild(parent);
        const { controller } = build();

        controller.convertCustomCheckoutAreaToPaymentMethodList(area);

        expect(area.id).toBe('mp-checkout-super-token-root');
        expect(area.classList.contains('mp-super-token-payment-methods-list')).toBe(true);
        expect(area.getAttribute('role')).toBe('listbox');
        expect(area.getAttribute('aria-label')).toBe('Saved methods list');
        expect(area.getAttribute('tabindex')).toBe('0');
        expect(area.classList.contains('mp-initial-state')).toBe(true);
        expect(parent.classList.contains('mp-box-shadow-none')).toBe(true);
      });
    });

    describe('convertCreditCardFormToPaymentMethodElement', () => {
      const buildFormContainer = () => {
        const container = document.createElement('div');
        const form = document.createElement('div');
        form.id = 'mp-checkout-custom-root';
        const inner = document.createElement('div');
        inner.classList.add('mp-checkout-custom-container');
        form.appendChild(inner);
        container.appendChild(form);
        return { container, form };
      };

      it('Given the new-card form, When converted, Then it gains the accordion classes and a header', () => {
        const { container, form } = buildFormContainer();
        const { controller } = build();

        controller.convertCreditCardFormToPaymentMethodElement(container);

        expect(form.classList.contains('mp-super-token-payment-method__accordion')).toBe(true);
        expect(
          form
            .querySelector('.mp-checkout-custom-container')
            .classList.contains('mp-super-token-payment-method__accordion-content'),
        ).toBe(true);
        const header = form.querySelector('.mp-super-token-payment-method__accordion-header');
        expect(header).not.toBeNull();
        expect(header.getAttribute('aria-label')).toBe('New card');
        expect(header.querySelector('.mp-super-token-payment-method__accordion-title').textContent).toBe('New card');
      });

      it('Given the header, When clicked, Then it triggers the new-card selection', () => {
        const { container, form } = buildFormContainer();
        const { controller } = build();
        const onSelect = jest.spyOn(controller, 'onSelectNewCardPaymentMethod').mockImplementation(() => {});

        controller.convertCreditCardFormToPaymentMethodElement(container);
        form.querySelector('.mp-super-token-payment-method__accordion-header').click();

        expect(onSelect).toHaveBeenCalledTimes(1);
      });

      it('Given the header, When Enter or Space is pressed, Then it triggers the new-card selection', () => {
        const { container, form } = buildFormContainer();
        const { controller } = build();
        const onSelect = jest.spyOn(controller, 'onSelectNewCardPaymentMethod').mockImplementation(() => {});

        controller.convertCreditCardFormToPaymentMethodElement(container);
        const header = form.querySelector('.mp-super-token-payment-method__accordion-header');
        header.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        header.dispatchEvent(new KeyboardEvent('keydown', { code: 'Space' }));

        expect(onSelect).toHaveBeenCalledTimes(2);
      });

      it('Given no new-card form element, When converted, Then it is a no-op', () => {
        const container = document.createElement('div');
        const { controller } = build();

        expect(() => controller.convertCreditCardFormToPaymentMethodElement(container)).not.toThrow();
      });
    });

    describe('focusFirstPaymentMethod', () => {
      it('Given a saved-method article, When focusing, Then the article receives focus', () => {
        const root = appendCustomCheckoutRoot();
        const article = document.createElement('article');
        root.appendChild(article);
        const focusSpy = jest.spyOn(article, 'focus');
        const { controller } = build();

        controller.focusFirstPaymentMethod();

        expect(focusSpy).toHaveBeenCalled();
      });

      it('Given only a new-card section, When focusing, Then the section receives focus', () => {
        const root = appendCustomCheckoutRoot();
        const section = document.createElement('section');
        root.appendChild(section);
        const focusSpy = jest.spyOn(section, 'focus');
        const { controller } = build();

        controller.focusFirstPaymentMethod();

        expect(focusSpy).toHaveBeenCalled();
      });
    });

    describe('removeAnimationInitialState', () => {
      beforeEach(() => jest.useFakeTimers());
      afterEach(() => jest.useRealTimers());

      it('Given the animated root, When the delay elapses, Then the animation class is removed', () => {
        const root = appendCustomCheckoutRoot();
        root.classList.add('mp-initial-state');
        const { controller } = build();

        controller.removeAnimationInitialState();
        expect(root.classList.contains('mp-initial-state')).toBe(true);
        jest.advanceTimersByTime(750);

        expect(root.classList.contains('mp-initial-state')).toBe(false);
      });
    });

    describe('onCustomCheckoutWasRendered', () => {
      it('Given the checkout element and methods, When rendered, Then the saved-methods view is delegated and the checkout type is set', () => {
        const root = appendCustomCheckoutRoot();
        const checkoutTypeInput = document.createElement('input');
        checkoutTypeInput.id = 'mp_checkout_type';
        document.body.appendChild(checkoutTypeInput);
        const methods = [creditCard()];
        const renderSavedMethods = jest.fn();
        const { controller } = build({ renderSavedMethods });

        controller.onCustomCheckoutWasRendered(root, methods);

        expect(renderSavedMethods).toHaveBeenCalledWith(root, methods);
        expect(checkoutTypeInput.value).toBe('super_token');
      });
    });

    describe('renderAccountPaymentMethods', () => {
      beforeEach(() => jest.useFakeTimers());
      afterEach(() => jest.useRealTimers());

      it('Given methods and an amount, When rendered, Then it stores state, delegates the render and dispatches readiness', () => {
        const root = appendCustomCheckoutRoot();
        const checkoutTypeInput = document.createElement('input');
        checkoutTypeInput.id = 'mp_checkout_type';
        document.body.appendChild(checkoutTypeInput);
        const methods = [creditCard()];
        const renderSavedMethods = jest.fn();
        const { controller, metrics } = build({ renderSavedMethods });
        const dispatched = jest.fn();
        document.addEventListener('supertoken_loaded', dispatched);

        controller.renderAccountPaymentMethods(methods, '10.00');

        expect(controller.getAmount()).toBe('10.00');
        expect(controller.getStoredPaymentMethods()).toBe(methods);
        expect(renderSavedMethods).toHaveBeenCalledWith(root, methods);
        expect(controller.isRendering).toBe(false);

        jest.advanceTimersByTime(500);
        expect(metrics.sendMetric).toHaveBeenCalledWith('super_token_methods_ready', 'true', '');
        expect(dispatched).toHaveBeenCalled();

        document.removeEventListener('supertoken_loaded', dispatched);
      });

      it('Given the methods are already rendered, When invoked, Then it short-circuits before delegating the render', () => {
        const root = appendCustomCheckoutRoot();
        const alreadyRendered = document.createElement('div');
        alreadyRendered.classList.add('mp-super-token-payment-method');
        root.appendChild(alreadyRendered);
        const renderSavedMethods = jest.fn();
        const { controller } = build({ renderSavedMethods });

        controller.renderAccountPaymentMethods([creditCard()], '10.00');

        expect(renderSavedMethods).not.toHaveBeenCalled();
      });

      it('Given no checkout element, When rendered, Then it reports the render failure metric', () => {
        const methods = [creditCard()];
        const { controller, metrics } = build();

        controller.renderAccountPaymentMethods(methods, '10.00');

        expect(metrics.errorToRenderAccountPaymentMethods).toHaveBeenCalledTimes(1);
        expect(controller.isRendering).toBe(false);
      });

      it('Given the saved-methods view throws, When rendered, Then it reports the failure and releases the render lock', () => {
        appendCustomCheckoutRoot();
        const renderSavedMethods = jest.fn(() => {
          throw new Error('render failed');
        });
        const { controller, metrics } = build({ renderSavedMethods });

        controller.renderAccountPaymentMethods([creditCard()], '10.00');

        expect(metrics.errorToRenderAccountPaymentMethods).toHaveBeenCalledWith(expect.any(Error));
        expect(controller.isRendering).toBe(false);
      });
    });
  });
});
