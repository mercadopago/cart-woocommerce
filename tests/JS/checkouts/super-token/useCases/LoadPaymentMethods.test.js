const { LoadPaymentMethods } = require('@super-token/useCases/LoadPaymentMethods');
const { buildConfig, creditCard, accountMoney, consumerCredits, mlcCreditsInstallments } = require('../core/fixtures');

const buildRenderer = () => ({ renderAccountPaymentMethods: jest.fn() });

describe('LoadPaymentMethods', () => {
  it('Given the fetch returns no methods, When executed, Then it returns an empty list and renders nothing', async () => {
    const gateway = { fetchAccountPaymentMethods: jest.fn(() => Promise.resolve(null)) };
    const renderer = buildRenderer();

    const result = await new LoadPaymentMethods(buildConfig()).execute({
      gateway,
      renderer,
      amount: '100.00',
      buyerEmail: 'buyer@example.com',
    });

    expect(result).toEqual([]);
    expect(renderer.renderAccountPaymentMethods).not.toHaveBeenCalled();
  });

  it('Given the fetch returns an empty list, When executed, Then it renders nothing', async () => {
    const gateway = { fetchAccountPaymentMethods: jest.fn(() => Promise.resolve([])) };
    const renderer = buildRenderer();

    const result = await new LoadPaymentMethods(buildConfig()).execute({
      gateway,
      renderer,
      amount: '100.00',
      buyerEmail: 'buyer@example.com',
    });

    expect(result).toEqual([]);
    expect(renderer.renderAccountPaymentMethods).not.toHaveBeenCalled();
  });

  it('Given fetched methods, When executed, Then it orders and decorates them via the domain core and renders the normalized list', async () => {
    const gateway = {
      fetchAccountPaymentMethods: jest.fn(() =>
        Promise.resolve([creditCard({ issuer: { name: 'Itau' } }), accountMoney()]),
      ),
    };
    const renderer = buildRenderer();

    const result = await new LoadPaymentMethods(buildConfig({ siteId: 'MLB' })).execute({
      gateway,
      renderer,
      amount: '100.00',
      buyerEmail: 'buyer@example.com',
    });

    const decoratedCredit = result.find((pm) => pm.type === 'credit_card');
    expect(decoratedCredit.name).toBe('Itau Crédito');
    expect(renderer.renderAccountPaymentMethods).toHaveBeenCalledWith(result, '100.00');
  });

  it.each([
    ['with its rates', mlcCreditsInstallments(), ['credit_card', 'account_money', 'digital_currency']],
    ['without rate labels', [{ installments: 1, total_amount: '100', consumer_credits: { conditions: {} } }], ['credit_card', 'account_money']],
  ])('Given MLC Credits %s, When executed, Then the site rule decides whether Credits is rendered', async (_case, installments, expectedTypes) => {
    const gateway = {
      fetchAccountPaymentMethods: jest.fn(() =>
        Promise.resolve([creditCard(), accountMoney(), consumerCredits({ installments })]),
      ),
    };

    const result = await new LoadPaymentMethods(buildConfig({ siteId: 'MLC' })).execute({
      gateway,
      renderer: buildRenderer(),
      amount: '100',
      buyerEmail: 'buyer@example.com',
    });

    expect(result.map((pm) => pm.type)).toEqual(expectedTypes);
  });
});
