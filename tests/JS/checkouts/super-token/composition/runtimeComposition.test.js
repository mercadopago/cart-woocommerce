// Focused test for composeRuntime's own orchestration: variant resolution → order+decorate seam →
// SDK-readiness gate. The full happy-path instance wiring (the 6 runtime classes) is covered
// end-to-end by the bootstrap.* suites; here the runtime classes are never reached because the
// pre-cutover trigger-handler guard makes buildAndPublishInstances a no-op.
jest.mock('@super-token/adapters/legacy/globalBridge');
jest.mock('@super-token/adapters/platform/CoreMonitorMetricsAdapter', () => ({
  CoreMonitorMetricsAdapter: jest.fn(),
}));
jest.mock('@super-token/adapters/platform/createDomainConfig', () => ({
  createDomainConfig: jest.fn(() => ({ paymentMethodsOrder: 'cards_first' })),
}));
jest.mock('@super-token/core/checkoutSession/PaymentMethodCatalog', () => ({
  PaymentMethodCatalog: jest.fn(() => ({ reorderAccountPaymentMethods: (m) => m })),
}));
jest.mock('@super-token/core/paymentMethods/registry', () => ({
  PaymentMethodRegistry: jest.fn(() => ({ decorateAccountPaymentMethods: (m) => m })),
}));
jest.mock('@super-token/core/paymentMethods/CreditCardMethod', () => ({ CreditCardMethod: jest.fn() }));
jest.mock('@super-token/core/paymentMethods/ConsumerCreditsMethod', () => ({ ConsumerCreditsMethod: jest.fn() }));

const globalBridge = require('@super-token/adapters/legacy/globalBridge');
const { createDomainConfig } = require('@super-token/adapters/platform/createDomainConfig');
const { composeRuntime } = require('@super-token/composition/runtimeComposition');

describe('composeRuntime', () => {
  let metrics;
  let recompose;

  beforeEach(() => {
    jest.clearAllMocks();
    metrics = { sendMetric: jest.fn(), storeLanguageDivergesFromSite: jest.fn() };
    document.documentElement.lang = '';
    delete window.wc_mercadopago_custom_checkout_params;
    recompose = { current: () => {} };
    delete window.mpSdkInstance;
    delete window.mpSuperTokenTriggerHandler;
  });

  it('Given composition throws, When composed, Then it reports super_token_compose_failed', async () => {
    createDomainConfig.mockImplementationOnce(() => { throw new Error('composition boom'); });

    await composeRuntime({}, recompose, metrics);

    expect(metrics.sendMetric).toHaveBeenCalledWith(
      'super_token_compose_failed',
      'mp_super_token_init',
      'composition boom',
    );
    expect(globalBridge.publishOrderAndDecorate).not.toHaveBeenCalled();
  });

  it('Given a resolved variant, When composed, Then it publishes the order+decorate seam', async () => {
    // SDK present + legacy trigger handler already built → the hybrid no-op guard keeps the runtime
    // classes out of this unit (bootstrap.* covers that path).
    window.mpSdkInstance = {};
    window.mpSuperTokenTriggerHandler = {};

    await composeRuntime({}, recompose, metrics);

    expect(globalBridge.publishOrderAndDecorate).toHaveBeenCalledTimes(1);
    expect(typeof globalBridge.publishOrderAndDecorate.mock.calls[0][0].orderAndDecorate).toBe('function');
    // The hybrid guard prevented instance publication.
    expect(globalBridge.publish).not.toHaveBeenCalled();
    expect(metrics.sendMetric).not.toHaveBeenCalled();
  });

  it('Given a resolved variant, When composed, Then recompose.current is set to the (guarded) rebuild', async () => {
    window.mpSdkInstance = {};
    window.mpSuperTokenTriggerHandler = {};
    const initial = recompose.current;

    await composeRuntime({}, recompose, metrics);

    expect(recompose.current).not.toBe(initial);
    expect(typeof recompose.current).toBe('function');
  });

  it('Given an MLC store on a plugin that sends store_language_copy, When composed, Then the plugin params reach the domain untouched', async () => {
    window.mpSdkInstance = {};
    window.mpSuperTokenTriggerHandler = {};
    window.mpSuperTokenPaymentMethods = { ACCOUNT_MONEY_TEXT: 'Account money in Mercado Pago' };
    const params = { site_id: 'MLC', store_language_copy: true, account_money_text: 'Account money in Mercado Pago' };

    await composeRuntime(params, recompose, metrics);

    const [domainParams] = createDomainConfig.mock.calls[0];
    expect(domainParams).toMatchObject(params);
    expect(domainParams.account_money_text).toBe('Account money in Mercado Pago');
    expect(window.mpSuperTokenPaymentMethods.ACCOUNT_MONEY_TEXT).toBe('Account money in Mercado Pago');

    delete window.mpSuperTokenPaymentMethods;
  });

  it('Given an MLC store on an older plugin whose legacy controller is already built, When composed, Then the domain and the legacy controller get the bundle Chilean copy', async () => {
    // The trigger-handler guard makes buildAndPublishInstances a no-op here, so this is the only
    // place the legacy controller's copy gets refreshed for this hybrid scenario.
    window.mpSdkInstance = {};
    window.mpSuperTokenTriggerHandler = {};
    window.mpSuperTokenPaymentMethods = { ACCOUNT_MONEY_TEXT: 'Texto genérico es.mo' };

    document.documentElement.lang = 'en-US';
    const params = {
      site_id: 'MLC', account_money_text: 'Texto genérico es.mo',
      saved_cards_title: 'Tarjetas guardadas', saved_card_title: 'Tarjeta guardada',
      mp_methods_title: 'Además, podés utilizar', saved_payment_method_title: 'Medio de pago guardado',
      account_money_balance_text: 'Suficiente para pagar esta compra.',
      mercado_pago_credit_card_name: 'Tarjeta de Crédito Mercado Pago',
    };
    await composeRuntime(params, recompose, metrics);

    const [domainParams] = createDomainConfig.mock.calls[0];
    expect(domainParams.account_money_text).toBe('Dinero disponible en Mercado Pago');
    expect(domainParams.mp_methods_title).toBe('Además, puedes utilizar');
    expect(window.mpSuperTokenPaymentMethods.MP_METHODS_TITLE).toBe('Además, puedes utilizar');
    expect(window.mpSuperTokenPaymentMethods.ACCOUNT_MONEY_TEXT).toBe('Dinero disponible en Mercado Pago');

    delete window.mpSuperTokenPaymentMethods;
  });

  it('Given a store language that differs from the credential site, When composed, Then the divergence is reported', async () => {
    document.documentElement.lang = 'es-ES';

    await composeRuntime({ site_id: 'MLC', store_language_copy: true }, recompose, metrics);

    expect(metrics.storeLanguageDivergesFromSite).toHaveBeenCalledWith('es-es', 'MLC');
  });

  it.each(['es-UY', 'es-AR', 'es-MX'])('localizes an old MLU plugin with the generic flag and SDK %s without replacing selected payment state', async (sdkLocale) => {
    window.mpSdkInstance = {};
    window.mpSuperTokenTriggerHandler = {};
    document.documentElement.lang = 'es-UY';
    window.wc_mercadopago_custom_checkout_params = { locale: sdkLocale };
    const selected = { id: 'saved-card', installments: 3 };
    window.mpSuperTokenPaymentMethods = {
      MP_METHODS_TITLE: 'Además, puedes utilizar',
      selectedPaymentMethod: selected,
    };
    const params = {
      site_id: 'MLU', store_language_copy: true,
      mp_methods_title: 'Además, puedes utilizar',
      input_title: { installments: 'Meses' },
      placeholders: { installments: 'Selecciona una opción' },
      input_helper_message: { installments: { required: 'Selecciona una opción.' } },
    };

    await composeRuntime(params, recompose, metrics);

    expect(createDomainConfig.mock.calls[0][0].mp_methods_title).toBe('Además, podés utilizar');
    expect(params.input_title.installments).toBe('Cuotas');
    expect(window.mpSuperTokenPaymentMethods.MP_METHODS_TITLE).toBe('Además, podés utilizar');
    expect(window.mpSuperTokenPaymentMethods.selectedPaymentMethod).toBe(selected);
    delete window.mpSuperTokenPaymentMethods;
  });

  it('Given the store language expected for the credential site, When composed, Then no divergence is reported', async () => {
    document.documentElement.lang = 'es-CL';

    await composeRuntime({ site_id: 'MLC', store_language_copy: true }, recompose, metrics);

    expect(metrics.storeLanguageDivergesFromSite).not.toHaveBeenCalled();
  });

  describe('Consumer Credits discard listener', () => {
    const { PaymentMethodCatalog } = require('@super-token/core/checkoutSession/PaymentMethodCatalog');

    const composeDiscardListener = async () => {
      window.mpSdkInstance = {};
      window.mpSuperTokenTriggerHandler = {};
      createDomainConfig.mockReturnValueOnce({ paymentMethodsOrder: 'cards_first', siteId: 'mlc' });
      metrics.consumerCreditsDiscarded = jest.fn();

      await composeRuntime({ site_id: 'MLC' }, recompose, metrics);

      const [, siteId, onDiscarded] = PaymentMethodCatalog.mock.calls[0];
      expect(siteId).toBe('mlc');
      return onDiscarded;
    };

    it('Given the catalog discards MLC Credits, When the listener runs, Then it reports the joined reasons for the site', async () => {
      const onDiscarded = await composeDiscardListener();

      onDiscarded(['missing_cae', 'missing_tim']);

      expect(metrics.consumerCreditsDiscarded).toHaveBeenCalledTimes(1);
      expect(metrics.consumerCreditsDiscarded).toHaveBeenCalledWith('missing_cae/missing_tim', 'mlc');
    });

    it('Given re-renders repeat a reason set, When the listener runs, Then each distinct set is reported once', async () => {
      const onDiscarded = await composeDiscardListener();

      onDiscarded(['missing_labels']);
      onDiscarded(['missing_labels']);
      onDiscarded(['invalid_total']);

      expect(metrics.consumerCreditsDiscarded.mock.calls).toEqual([
        ['missing_labels', 'mlc'],
        ['invalid_total', 'mlc'],
      ]);
    });

    it('Given the metric adapter throws, When the listener runs, Then the error does not reach the catalog', async () => {
      const onDiscarded = await composeDiscardListener();
      metrics.consumerCreditsDiscarded.mockImplementation(() => { throw new Error('telemetry down'); });

      expect(() => onDiscarded(['no_installments'])).not.toThrow();
      expect(metrics.consumerCreditsDiscarded).toHaveBeenCalledWith('no_installments', 'mlc');
    });
  });
});
