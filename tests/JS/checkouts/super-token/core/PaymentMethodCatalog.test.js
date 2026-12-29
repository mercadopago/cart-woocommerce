const { PaymentMethodCatalog } = require('@super-token/core/checkoutSession/PaymentMethodCatalog');
const { creditCard, debitCard, prepaidCard, accountMoney, consumerCredits, mlcCreditsInstallments } = require('./fixtures');

describe('PaymentMethodCatalog', () => {
  it('Given more than three saved cards, When reordering cards-first, Then at most three cards are kept then account money (RN-1)', () => {
    const catalog = new PaymentMethodCatalog('cards_first');
    const cards = [
      creditCard({ id: 'c1' }),
      creditCard({ id: 'c2' }),
      debitCard({ id: 'c3' }),
      prepaidCard({ id: 'c4' }),
      creditCard({ id: 'c5' }),
    ];

    const result = catalog.reorderAccountPaymentMethods([...cards, accountMoney()]);

    expect(result.map((pm) => pm.id)).toEqual(['c1', 'c2', 'c3', 'am1']);
  });

  it('Given account-money-first preference, When reordering, Then money-specialized methods come before the cards (RN-1)', () => {
    const catalog = new PaymentMethodCatalog('account_money_first');
    const methods = [creditCard({ id: 'c1' }), accountMoney(), consumerCredits()];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['am1', 'coc1', 'c1']);
  });

  it('Given no order preference, When reordering, Then it defaults to cards-first', () => {
    const catalog = new PaymentMethodCatalog();
    const methods = [accountMoney(), creditCard({ id: 'c1' })];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['c1', 'am1']);
  });

  it('Given account-money-first but no account money present, When reordering, Then it falls back to cards-first', () => {
    const catalog = new PaymentMethodCatalog('account_money_first');
    const methods = [creditCard({ id: 'c1' }), consumerCredits()];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['c1', 'coc1']);
  });

  it('Given site MLC, When every Credits installment has complete terms, Then it is kept with the other methods', () => {
    const onDiscard = jest.fn();
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC', onDiscard);
    const methods = [
      creditCard({ id: 'c1' }),
      accountMoney(),
      consumerCredits({ installments: mlcCreditsInstallments() }),
    ];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['c1', 'am1', 'coc1']);
    expect(onDiscard).not.toHaveBeenCalled();
  });

  it('Given site MLC, When one installment lacks consumer_credits.conditions, Then Credits is removed and the other methods stay', () => {
    const onDiscard = jest.fn();
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC', onDiscard);
    const [first, second] = mlcCreditsInstallments();
    const installments = [first, { ...second, consumer_credits: {} }];

    const result = catalog.reorderAccountPaymentMethods([creditCard(), accountMoney(), consumerCredits({ installments })]);

    expect(result.map((pm) => pm.id)).toEqual(['cc1', 'am1']);
    expect(onDiscard).toHaveBeenCalledWith(['missing_conditions']);
  });

  it('Given site MLC in lowercase, When reordering, Then Consumer Credits is kept', () => {
    const catalog = new PaymentMethodCatalog('cards_first', 'mlc');
    const methods = [consumerCredits({ installments: mlcCreditsInstallments() })];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result).toEqual(methods);
  });

  it('Given site MLC with account-money-first, When reordering, Then Credits stays beside account money', () => {
    const catalog = new PaymentMethodCatalog('account_money_first', 'MLC');
    const methods = [creditCard({ id: 'c1' }), consumerCredits({ installments: mlcCreditsInstallments() }), accountMoney()];

    expect(catalog.reorderAccountPaymentMethods(methods).map((pm) => pm.id)).toEqual(['am1', 'coc1', 'c1']);
  });

  it('Given site MLC without an SDK Credits offer, When reordering, Then no Credits option is created', () => {
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC');
    const methods = [creditCard({ id: 'c1' }), accountMoney()];

    expect(catalog.reorderAccountPaymentMethods(methods).map((pm) => pm.id)).toEqual(['c1', 'am1']);
  });

  it('Given a non-MLC site, When reordering, Then Consumer Credits is kept', () => {
    const catalog = new PaymentMethodCatalog('cards_first', 'MLB');
    const methods = [consumerCredits()];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['coc1']);
  });

  const withInstallment = (index, changes) => mlcCreditsInstallments().map((installment, position) => (
    position === index ? { ...installment, ...changes } : installment
  ));

  it('keeps MLC Credits when the rates are valid zero percentages and the single installment only has a total', () => {
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC');
    const installments = withInstallment(0, { labels: ['CAE_0%|TIM_0.0%'], installment_amount: undefined });
    expect(catalog.reorderAccountPaymentMethods([consumerCredits({ installments })]).map((method) => method.id))
      .toEqual(['coc1']);
  });

  it.each([
    ['labels are absent', withInstallment(0, { labels: undefined }), ['missing_labels']],
    ['labels have no pipe-separated entry', withInstallment(0, { labels: ['MLC_FRENCH'] }), ['missing_labels']],
    ['CAE is absent', withInstallment(0, { labels: ['TNA_10,00%|TIM_0,83%'] }), ['missing_cae']],
    ['TIM is absent', withInstallment(0, { labels: ['TNA_10,00%|CAE_10,80%'] }), ['missing_tim']],
    ['CAE is empty', withInstallment(0, { labels: ['CAE_|TIM_0,83%'] }), ['missing_cae']],
    ['CAE is whitespace and TIM is not a percentage', withInstallment(1, { labels: ['CAE_ |TIM_N/A'] }), ['missing_cae', 'missing_tim']],
    ['the total is zero', withInstallment(0, { total_amount: '0' }), ['invalid_total']],
    ['the total is not numeric', withInstallment(0, { total_amount: 'abc' }), ['invalid_total']],
    ['the total is a boolean', withInstallment(0, { total_amount: true }), ['invalid_total']],
    ['the total is an array', withInstallment(0, { total_amount: [100] }), ['invalid_total']],
    ['the total uses non-decimal notation', withInstallment(0, { total_amount: '0x10' }), ['invalid_total']],
    ['the installment count is missing', withInstallment(1, { installments: undefined, installment_amount: undefined }), ['invalid_installment_count']],
    ['the installment count is zero', withInstallment(1, { installments: 0 }), ['invalid_installment_count']],
    ['the installment count is fractional', withInstallment(1, { installments: 2.5 }), ['invalid_installment_count']],
    ['the installment count is text', withInstallment(1, { installments: '12' }), ['invalid_installment_count']],
    ['the displayed amount for a split payment is missing', withInstallment(1, { installment_amount: undefined }), ['invalid_installment_amount']],
    ['the displayed amount for a split payment is invalid', withInstallment(1, { installment_amount: -1 }), ['invalid_installment_amount']],
    ['only the last installment is incomplete', withInstallment(1, { labels: ['TNA_10,00%|ITE_0,066%'] }), ['missing_cae', 'missing_tim']],
    ['there are no installments', [], ['no_installments']],
    ['installments are missing', undefined, ['no_installments']],
    ['installments are not a list', { installments: 1 }, ['no_installments']],
    ['an installment is not an object', [null, ...mlcCreditsInstallments().slice(1)], ['invalid_total', 'missing_labels']],
    ['labels are not a list', withInstallment(0, { labels: 'CAE_10,80%|TIM_0,83%' }), ['missing_labels']],
    ['a label entry is not text', withInstallment(0, { labels: [null, 42] }), ['missing_labels']],
  ])('Given site MLC, When %s, Then Credits is removed, the other methods stay and the reasons are reported', (_case, installments, expectedIssues) => {
    const onDiscard = jest.fn();
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC', onDiscard);
    const methods = [creditCard({ id: 'c1' }), accountMoney(), consumerCredits({ installments })];

    const result = catalog.reorderAccountPaymentMethods(methods);

    expect(result.map((pm) => pm.id)).toEqual(['c1', 'am1']);
    expect(onDiscard).toHaveBeenCalledTimes(1);
    expect(onDiscard).toHaveBeenCalledWith(expectedIssues);
  });

  it('Given site MLC without a discard listener, When Credits lacks its rates, Then it is removed without throwing', () => {
    const catalog = new PaymentMethodCatalog('cards_first', 'MLC');

    expect(catalog.reorderAccountPaymentMethods([consumerCredits()]).map((pm) => pm.id)).toEqual([]);
  });

  it('Given a non-MLC site, When a Credits installment has no conditions, Then the offer is kept and no discard is reported', () => {
    const onDiscard = jest.fn();
    const catalog = new PaymentMethodCatalog('cards_first', 'MLA', onDiscard);
    const installments = withInstallment(1, { consumer_credits: undefined });

    expect(catalog.reorderAccountPaymentMethods([consumerCredits({ installments })]).map((pm) => pm.id)).toEqual(['coc1']);
    expect(onDiscard).not.toHaveBeenCalled();
  });
});
