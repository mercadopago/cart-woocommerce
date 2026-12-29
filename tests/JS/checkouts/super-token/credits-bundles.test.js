const { createBundleRuntime } = require('../../helpers/bundle-runtime');

// Literal module paths let Jest discover this suite with --findRelatedTests.
// The canonical handoff (assets/js/checkouts/super-token/super-token.bundle.js) is a gitignored byte copy
// of build/super-token/bootstrap.ts.js staged by build:super-token:bundle, so CI only has the build output.
const VARIANTS = [
  ['local', () => jest.requireActual('../../../../build/super-token/bootstrap.ts.js')],
];
const THUMBNAIL = '/assets/images/icons/icon-credits-fast-payment.svg';
const MLC_INSTALLMENTS = [
  {
    installments: 1,
    installment_rate: 0.928,
    installment_amount: '100928',
    total_amount: '100928',
    labels: ['TNA_10,00%|CAE_10,80%|TIM_0,83%|ITE_0,066%|MLC_FRENCH'],
    consumer_credits: { conditions: {} },
  },
];

describe.each(VARIANTS)('Fast Payment Credits in the generated %s bundle', (variant, loadVariant) => {
  let runtime;

  beforeEach(() => { runtime = createBundleRuntime(); });
  afterEach(() => { runtime.cleanup(); });

  async function loadBundle(siteId, overrides = {}) {
    window.wc_mercadopago_supertoken_bundle_params = {
      site_id: siteId,
      intl: 'en-US',
      currency: 'USD',
      store_language_copy: true,
      self_construct: true,
      super_token_version: variant === 'v2.1' ? 'v2.1' : 'v2',
      yellow_money_path: THUMBNAIL,
      input_helper_message: { installments: {} },
      ...overrides,
    };
    jest.isolateModules(loadVariant);
    await runtime.waitForReady();
  }

  test.each([
    ['MLA', 'Mercado Crédito'],
    ['MLM', 'Mercado Crédito'],
    ['MLB', 'Mercado Parcelado'],
  ])('Given %s without a flag in an English store, Then the entry names Credits %s', async (siteId, expectedName) => {
    await loadBundle(siteId);
    expect(window.wc_mercadopago_supertoken_bundle_params).not.toHaveProperty('credits_renamed');
    const installments = [{ installments: 3, installment_rate: 0 }];
    const result = window.mpSuperTokenOrderAndDecorate([
      { id: 'consumer_credits', type: 'digital_currency', installments },
    ]);
    expect(result).toHaveLength(1);
    expect(result[0].name).toBe(expectedName);
    expect(result[0].thumbnail).toBe(THUMBNAIL);
    expect(result[0].installments).toBe(installments);
  });

  test.each([
    ['MLA', 'Mercado Crédito'],
    ['MLM', 'Mercado Crédito'],
    ['MLB', 'Mercado Parcelado'],
  ])('Given an old plugin for %s with its PNG and no flag, Then the updated bundle uses %s', async (siteId, expectedName) => {
    await loadBundle(siteId, { yellow_money_path: '/icons/icon-yellow-money.png' });
    const result = window.mpSuperTokenOrderAndDecorate([
      { id: 'consumer_credits', type: 'digital_currency', installments: [] },
    ]);
    expect(result[0].name).toBe(expectedName);
    expect(result[0].thumbnail).toBe('/icons/icon-yellow-money.png');
  });

  test.each([false, true, '1', '', '0'])('Given retired flag value %p, Then it no longer controls the Mexican product name', async (value) => {
    await loadBundle('MLM', { credits_renamed: value });
    expect(window.mpSuperTokenOrderAndDecorate([
      { id: 'consumer_credits', type: 'digital_currency', installments: [] },
    ])[0].name).toBe('Mercado Crédito');
  });

  test.each(['MCO', 'MPE', 'MLU', 'UNKNOWN'])('Given %s, Then the entry uses Mercado Crédito as the default name', async (siteId) => {
    await loadBundle(siteId);
    expect(window.mpSuperTokenOrderAndDecorate([
      { id: 'consumer_credits', type: 'digital_currency', installments: [] },
    ])[0].name).toBe('Mercado Crédito');
  });

  test('Given MLC and an SDK Credits offer with its rates, Then the generated entry keeps Mercado Crédito', async () => {
    await loadBundle('MLC');
    const installments = MLC_INSTALLMENTS;
    const result = window.mpSuperTokenOrderAndDecorate([
      { id: 'consumer_credits', type: 'digital_currency', installments },
    ]);
    expect(result).toHaveLength(1);
    expect(result[0].name).toBe('Mercado Crédito');
    expect(result[0].thumbnail).toBe(THUMBNAIL);
    expect(result[0].installments).toBe(installments);
  });

  test('Given MLC and an SDK Credits offer with incomplete terms, Then the entry removes Credits and reports each reason set once', async () => {
    const previousFetch = global.fetch;
    global.fetch = jest.fn(() => Promise.resolve({ ok: true }));
    try {
      await loadBundle('MLC');
      const withoutLabels = [{ ...MLC_INSTALLMENTS[0], labels: undefined }];
      const withoutTotal = [{ ...MLC_INSTALLMENTS[0], total_amount: '0' }];
      const withoutConditions = [{ ...MLC_INSTALLMENTS[0], consumer_credits: {} }];
      const withoutCount = [{
        ...MLC_INSTALLMENTS[0], installments: undefined, installment_amount: undefined,
      }];
      const order = (installments) => window.mpSuperTokenOrderAndDecorate([
        { id: 'account_money', type: 'account_money' },
        { id: 'consumer_credits', type: 'digital_currency', installments },
      ]).map((pm) => pm.id);

      expect(order(withoutLabels)).toEqual(['account_money']);
      expect(order(withoutLabels)).toEqual(['account_money']);
      expect(order(withoutTotal)).toEqual(['account_money']);
      expect(order(withoutConditions)).toEqual(['account_money']);
      expect(order(withoutCount)).toEqual(['account_money']);

      const discards = global.fetch.mock.calls
        .filter(([url]) => String(url).endsWith('/super_token_consumer_credits_discarded'))
        .map(([, request]) => JSON.parse(request.body));
      expect(discards.map((payload) => payload.value)).toEqual([
        'missing_labels', 'invalid_total', 'missing_conditions', 'invalid_installment_count',
      ]);
      expect(discards.map((payload) => payload.message)).toEqual(['MLC', 'MLC', 'MLC', 'MLC']);
    } finally {
      if (previousFetch === undefined) delete global.fetch;
      else global.fetch = previousFetch;
    }
  });

  test.each([
    ['MLB', true, 'Mercado Parcelado'],
    ['MLM', true, 'Mercado Crédito'],
    ['MLC', true, 'Mercado Crédito'],
    ['MLC', false, 'Mercado Crédito'],
  ])('Given %s with plugin rate labels %s, When Credits is selected, Then the rendered name is %s and the due date keeps its bold markers', async (siteId, withPluginLabels, expectedName) => {
    await loadBundle(siteId, {
      ...(siteId === 'MLC' ? {
        intl: 'es-CL',
        currency: 'CLP',
        ...(withPluginLabels ? {
          cae_mlc_text: 'CAE',
          interest_rate_mlc_text: 'Tasa de interés mensual',
          total_cost_mlc_text: 'Costo total del crédito',
        } : {}),
      } : {}),
      consumer_credits_due_date: 'La primera mensualidad <b>vence el</b>',
      months_abbreviated: { nov: 'nov' },
      input_title: { installments: 'Meses' },
      placeholders: { installments: 'Elige' },
      input_helper_message: { installments: {}, securityCode: {} },
    });
    const previousSdk = window.mpSdkInstance;
    const previousJquery = window.jQuery;
    const previousCss = window.CSS;
    const contract = Promise.resolve({ update: jest.fn() });
    const container = document.createElement('div');
    document.body.appendChild(container);
    try {
      // jsdom lacks CSS.escape; this fixture uses only simple, fixed identifiers.
      window.CSS = {
        escape: (value) => {
          expect(value).toMatch(/^[A-Za-z0-9_-]+$/);
          return value;
        },
      };
      window.jQuery = jest.fn(() => ({ val: () => '', on: jest.fn() }));
      window.mpSdkInstance = { renderCreditsContract: jest.fn(() => contract) };
      document.dispatchEvent(new Event('mp_sdk_instance_ready'));
      expect(window.mpSuperTokenPaymentMethods).toBeDefined();
      const renderError = jest.spyOn(window.mpSuperTokenMetrics, 'errorToRenderAccountPaymentMethods');
      window.mpSuperTokenPaymentMethods.onCustomCheckoutWasRendered(container, [{
        id: 'consumer_credits',
        type: 'digital_currency',
        next_due_date: '2026-11-17',
        installments: siteId === 'MLC' ? [
          { installments: 1, installment_rate: 0.928, installment_amount: '100928', total_amount: '100928', labels: ['TNA_10,00%|CAE_10,80%|TIM_0,83%|ITE_0,066%|MLC_FRENCH'], consumer_credits: { conditions: {} } },
          { installments: 12, installment_rate: 6.428, installment_amount: '8869', total_amount: '106428', labels: ['TNA_10,00%|CAE_11,51%|TIM_0,83%|ITE_0,066%|MLC_FRENCH'], consumer_credits: { conditions: {} } },
        ] : [{
          installments: 1,
          installment_rate: 0,
          installment_amount: 20.05,
          total_amount: 20.05,
        }],
      }]);
      expect(renderError).not.toHaveBeenCalled();
      renderError.mockRestore();
      await contract;
      const select = container.querySelector('select');
      expect(select).not.toBeNull();
      const row = container.querySelector('[data-id="consumer_credits"]');
      window.mpSuperTokenPaymentMethods.selectPaymentMethod(row);
      expect(row.getAttribute('aria-selected')).toBe('true');
      select.value = '1';
      select.dispatchEvent(new Event('change'));
      expect(row.querySelector('.mp-super-token-payment-method__title').textContent).toBe(expectedName);
      const dueDate = container.querySelector('#mp-consumer-credits-due-date');
      expect(dueDate.textContent).toBe('La primera mensualidad vence el 17/nov.');
      expect([...dueDate.querySelectorAll('b')].map((node) => node.textContent)).toEqual(['vence el', '17/nov']);
      expect(dueDate.textContent).not.toContain('<b>');
      if (siteId === 'MLC') {
        const hint = container.querySelector('#mp-consumer-credits-hint');
        expect(hint.textContent).toBe('CAE 10,80%. Tasa de interés mensual 0,83%. Costo total del crédito $100.928.');
        expect(hint.style.display).toBe('block');
        expect(select.options[2].textContent).toBe('12x $8.869 ($106.428)');
        select.value = '12';
        select.dispatchEvent(new Event('change'));
        expect(hint.textContent).toBe('CAE 11,51%. Tasa de interés mensual 0,83%. Costo total del crédito $106.428.');
        expect(dueDate.textContent).toBe('La primera mensualidad vence el 17/nov.');
      }
    } finally {
      if (previousSdk === undefined) delete window.mpSdkInstance;
      else window.mpSdkInstance = previousSdk;
      if (previousJquery === undefined) delete window.jQuery;
      else window.jQuery = previousJquery;
      if (previousCss === undefined) delete window.CSS;
      else window.CSS = previousCss;
      container.remove();
    }
  });
});
