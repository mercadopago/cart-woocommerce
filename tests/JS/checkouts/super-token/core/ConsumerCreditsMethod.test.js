const { ConsumerCreditsMethod } = require('@super-token/core/paymentMethods/ConsumerCreditsMethod');
const {
  BasePaymentMethodWithInstallments,
} = require('@super-token/core/paymentMethods/BasePaymentMethodWithInstallments');
const { buildConfig, consumerCredits, creditCard } = require('./fixtures');

describe('ConsumerCreditsMethod', () => {
  describe('matches — recognizes only its own payment-method type', () => {
    it('Given a digital_currency method, When matched, Then it returns true', () => {
      expect(new ConsumerCreditsMethod(buildConfig()).matches(consumerCredits())).toBe(true);
    });

    it('Given a non-credits method, When matched, Then it returns false', () => {
      expect(new ConsumerCreditsMethod(buildConfig()).matches(creditCard())).toBe(false);
    });
  });

  describe('installments — only credit card and consumer credits offer them', () => {
    it('Given a consumer credits module, When asked, Then it requires installments', () => {
      expect(new ConsumerCreditsMethod(buildConfig()).requiresInstallments()).toBe(true);
    });

    it('Given a consumer credits module, When inspected, Then it inherits installment behavior from BasePaymentMethodWithInstallments', () => {
      expect(new ConsumerCreditsMethod(buildConfig())).toBeInstanceOf(
        BasePaymentMethodWithInstallments,
      );
    });
  });

  describe('buildConsumerCreditsHint — site-specific legal line for the selected installment', () => {
    it('renders the observed MLC CAE, TIM and authoritative CLP total without duplicating percentages', () => {
      const config = buildConfig({ siteId: 'MLC', intl: 'es-CL', currency: 'CLP' });
      Object.assign(config.copy.consumerCreditsHint, {
        caeMlc: 'CAE',
        interestRateMlc: 'Tasa de interés mensual',
        totalCostMlc: 'Costo total del crédito',
      });
      const installment = {
        installments: 1,
        labels: ['TNA_10,00%|CAE_10,80%|TIM_0,83%|ITE_0,066%|MLC_FRENCH'],
        total_amount: '100928',
        installment_amount: '100928',
        consumer_credits: { conditions: { tna: '10', tem: '' } },
      };

      expect(new ConsumerCreditsMethod(config).buildConsumerCreditsHint(installment))
        .toBe('CAE 10,80%. Tasa de interés mensual 0,83%. Costo total del crédito $100.928.');
    });

    it('preserves the MLM CAT and TNA hint after reading labels', () => {
      const installment = { labels: ['CAT_30|TNA_20'], consumer_credits: { conditions: {} } };
      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLM' })).buildConsumerCreditsHint(installment))
        .toBe('CAT: 30 sin IVA. TNA: 20. Sistema de amortización.');
    });

    it('preserves the first pipe-separated entry and last repeated key without changing SDK labels', () => {
      const labels = ['unrelated', 'CAT_30|TNA_10|TNA_20', 'cat_90|tna_80'];
      const installment = { labels, consumer_credits: { conditions: {} } };

      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLM' })).buildConsumerCreditsHint(installment))
        .toBe('CAT: 30 sin IVA. TNA: 20. Sistema de amortización.');
      expect(labels).toEqual(['unrelated', 'CAT_30|TNA_10|TNA_20', 'cat_90|tna_80']);
    });

    it.each([undefined, [], ['cat_30']])('does not infer a different label format from %p', (labels) => {
      const installment = { labels, consumer_credits: { conditions: {} } };

      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLM' })).buildConsumerCreditsHint(installment)).toBe('');
    });

    it('does not render unknown MLC identifiers', () => {
      const installment = {
        labels: ['syntheticone_valuea|synthetictwo_valueb'],
        consumer_credits: { conditions: {} },
      };
      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).buildConsumerCreditsHint(installment)).toBe('');
    });

    it('retains the MLC missing-conditions error', () => {
      expect(() => new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).buildConsumerCreditsHint({ labels: [] }))
        .toThrow('no_installment_conditions');
    });

    it.each([
      [1, '10,80%', '100928', '100.928'],
      [2, '11,07%', '101414', '101.414'],
      [3, '11,60%', '101997', '101.997'],
      [6, '11,38%', '103398', '103.398'],
      [9, '11,45%', '104895', '104.895'],
      [12, '11,51%', '106428', '106.428'],
    ])('uses the received CAE and total for %i MLC installments', (installments, cae, total, formattedTotal) => {
      const installment = {
        installments,
        labels: [`TNA_10,00%|CAE_${cae}|TIM_0,83%|ITE_0,066%|MLC_FRENCH`],
        total_amount: total,
        installment_amount: '1',
        consumer_credits: { conditions: { tna: '10', tem: '' } },
      };
      const original = JSON.stringify(installment);
      const hint = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC', intl: 'es-CL', currency: 'CLP' }))
        .buildConsumerCreditsHint(installment);

      expect(hint).toBe(`CAE ${cae}. Tasa de interés mensual 0,83%. Costo total del crédito $${formattedTotal}.`);
      expect(hint).not.toMatch(/TNA|ITE|FRENCH|%%/);
      expect(JSON.stringify(installment)).toBe(original);
    });

    it.each(['not-an-amount', '', null, undefined, true, 0, -1, Infinity])('does not display an invalid MLC total %p', (total_amount) => {
      const installment = {
        labels: ['CAE_10,80%|TIM_0,83%'],
        total_amount,
        consumer_credits: { conditions: {} },
      };
      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).buildConsumerCreditsHint(installment)).toBe('');
    });

    it.each(['CAE_10,80%|TNA_10%', 'TIM_0,83%|ITE_0,066%'])('keeps an incomplete MLC disclosure hidden for %s', (labels) => {
      const installment = { labels: [labels], total_amount: '100928', consumer_credits: { conditions: {} } };
      expect(new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).buildConsumerCreditsHint(installment)).toBe('');
    });

    it('does not display an MLC hint when a translated label arrives empty (older plugins get the bundle copy earlier, in createDomainConfig)', () => {
      const config = buildConfig({ siteId: 'MLC' });
      config.copy.consumerCreditsHint = { ...config.copy.consumerCreditsHint, totalCostMlc: '' };
      const installment = { labels: ['CAE_10,80%|TIM_0,83%'], total_amount: '100928', consumer_credits: { conditions: {} } };
      expect(new ConsumerCreditsMethod(config).buildConsumerCreditsHint(installment)).toBe('');
    });

    it('hides MLC rate values that contain markup', () => {
      const config = buildConfig({ siteId: 'MLC', intl: 'es-CL', currency: 'CLP' });
      const installment = { labels: ['CAE_<img src=x>|TIM_<b>'], total_amount: '100928', consumer_credits: { conditions: {} } };
      expect(new ConsumerCreditsMethod(config).buildConsumerCreditsHint(installment)).toBe('');
    });

    it('builds the MLC disclosure as plain text, including translated copy', () => {
      const config = buildConfig({ siteId: 'MLC', intl: 'es-CL', currency: 'CLP' });
      config.copy.consumerCreditsHint.caeMlc = '<b>CAE</b>';
      const installment = { labels: ['CAE_0%|TIM_0,83%'], total_amount: '100928', consumer_credits: { conditions: {} } };
      const hint = new ConsumerCreditsMethod(config).buildConsumerCreditsHint(installment);
      expect(hint).toContain('<b>CAE</b> 0%');
    });

    it.each(['MLA', 'MLB', 'MLM'])('passes SDK labels as text in the %s hint', (siteId) => {
      const installment = {
        labels: ['tem_<b>|tea_<b>|cftea_<b>|tna_<b>|cat_<b>'],
        consumer_credits: { conditions: {} },
        total_amount: 100,
      };
      const hint = new ConsumerCreditsMethod(buildConfig({ siteId })).buildConsumerCreditsHint(installment);
      expect(typeof hint === 'string' ? hint : hint.emphasis).toContain('<b>');
    });

    it.each([
      ['a number', 100],
      ['a numeric string', '100'],
    ])('Given MLB conditions and a total as %s, When built, Then it composes the interest/CET/IOF/borrowed line', (_case, totalAmount) => {
      const installment = {
        labels: ['tem_2,5|tea_30|cetm_3|ceta_35|iof_0,5'],
        consumer_credits: { conditions: {} },
        installment_iof_amount: 1.5,
        total_amount: totalAmount,
      };

      const hint = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLB' })).buildConsumerCreditsHint(installment);

      expect(hint).toBe('Taxa de juros: 2,5 a.m. 30 a.a.. CET: 3 a.m. 35 a.a.. IOF: R$ 1,50 (0,5). Valor emprestado: R$ 98,50.');
    });

    it('Given MLA conditions, When built, Then it composes the cftea/tna/tea line with the fixed-rate suffix', () => {
      const installment = { labels: ['cftea_120|tna_80|tea_90'], consumer_credits: { conditions: {} } };

      const hint = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLA' })).buildConsumerCreditsHint(installment);

      expect(hint).toEqual({ emphasis: 'CFTEA: 120', suffix: ' - TNA: 80 - TEA: 90. Tasa fija' });
    });

    it('Given an installment without conditions, When built, Then it throws', () => {
      expect(() =>
        new ConsumerCreditsMethod(buildConfig()).buildConsumerCreditsHint({ labels: [] }),
      ).toThrow('no_installment_conditions');
    });

    it('Given MLC with Argentina-shaped labels, When built, Then it does not fall back to the Argentina disclosure', () => {
      const installment = { labels: ['cftea_120|tna_80|tea_90'], consumer_credits: { conditions: {} } };

      const hint = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).buildConsumerCreditsHint(installment);

      expect(hint).toBe('');
    });
  });

  describe('requiresCvv', () => {
    it('Given consumer credits (no security code settings), When asked, Then no CVV is required', () => {
      expect(new ConsumerCreditsMethod(buildConfig()).requiresCvv(consumerCredits())).toBe(false);
    });
  });

  describe('decorate — sets the display name and thumbnail', () => {
    it('Given consumer credits in Chile, When decorated, Then it gets the approved MLC name', () => {
      const decorated = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLC' })).decorate(
        consumerCredits(),
      );

      expect(decorated.name).toBe('Mercado Crédito');
    });

    it('Given consumer credits in Brazil, When decorated, Then it gets the money icon and the BR name', () => {
      const decorated = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLB' })).decorate(
        consumerCredits(),
      );

      expect(decorated.thumbnail).toBe('/money.png');
      expect(decorated.name).toBe('Mercado Parcelado');
    });

    it('Given consumer credits in Mexico, When decorated, Then it gets the MX name', () => {
      const decorated = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLM' })).decorate(
        consumerCredits(),
      );

      expect(decorated.name).toBe('Mercado Crédito');
    });

    it('Given consumer credits in Argentina, When decorated, Then it gets the default name', () => {
      const decorated = new ConsumerCreditsMethod(buildConfig({ siteId: 'MLA' })).decorate(
        consumerCredits(),
      );

      expect(decorated.name).toBe('Mercado Crédito');
    });

    it('Given a non-credits method, When decorated, Then it is returned unchanged', () => {
      const card = creditCard({ name: 'untouched' });
      const decorated = new ConsumerCreditsMethod(buildConfig()).decorate(card);

      expect(decorated).toBe(card);
      expect(decorated.name).toBe('untouched');
    });
  });
});
