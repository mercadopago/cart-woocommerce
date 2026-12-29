const fs = require('fs');
const path = require('path');
const { buildConsumerCreditsRow } = require('@super-token/adapters/view/shared/consumerCreditsRow');
const { SHARED_STYLES } = require('@super-token/adapters/view/shared/styles');
const { ConsumerCreditsMethod } = require('@super-token/core/paymentMethods/ConsumerCreditsMethod');
const { buildViewDeps } = require('./fixtures');
const { buildConfig, consumerCredits, installment } = require('../../core/fixtures');

const presentation = { mercadoPagoCreditCard: () => null, accountMoneyRowClasses: () => [] };
const options = () => [
  { value: '3', title: '3x R$40' },
  { value: '6', title: '6x R$25' },
];
const hint = () => 'HINT';
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const buildSession = (contractController = { update: jest.fn() }, overrides = {}) => ({
  onSelectPaymentMethod: jest.fn(),
  updateInstallmentsTaxInfo: jest.fn(),
  installmentSelected: jest.fn(),
  reportInstallmentDispatcherMissing: jest.fn(),
  getFastPaymentToken: jest.fn(() => 'fast-token'),
  renderCreditsContract: jest.fn(() => Promise.resolve(contractController)),
  updateCreditsContract: jest.fn(),
  dispatchInstallmentsFilledField: jest.fn(),
  recordCreditsContractRendered: jest.fn(),
  recordOpenCreditsInfoModal: jest.fn(),
  recordConsumerCreditsHint: jest.fn(),
  recordConsumerCreditsDueDate: jest.fn(),
  recordConsumerCreditsDetails: jest.fn(),
  ...overrides,
});

const cc = (overrides = {}) =>
  consumerCredits({
    id: 'coc1',
    token: 'tok-coc',
    credits_pricing_id: 'cp1',
    next_due_date: '2026-03-15',
    installments: [installment({ installments: 3 }), installment({ installments: 6 })],
    ...overrides,
  });

const SELECT_ID = 'mp-super-token-installments-select-coc1';

describe('buildConsumerCreditsRow', () => {
  let cardInstallments;

  beforeEach(() => {
    document.body.innerHTML = '';
    cardInstallments = document.createElement('input');
    cardInstallments.id = 'cardInstallments';
    document.body.appendChild(cardInstallments);
  });

  const render = (session, paymentMethod = cc()) => {
    const row = buildConsumerCreditsRow(paymentMethod, buildViewDeps(), presentation, session, options, hint);
    document.body.appendChild(row);
    return row;
  };

  it('Given a consumer-credits method, When built, Then it renders the placeholder + options select and the hint/due-date/legal slots', () => {
    const session = buildSession();
    const row = render(session);

    const select = row.querySelector(`#${SELECT_ID}`);
    expect(select).not.toBeNull();
    expect(select.querySelectorAll('option')).toHaveLength(3); // placeholder + 2 options
    expect(select.querySelector('option').disabled).toBe(true);
    expect(row.querySelector('#mp-consumer-credits-hint')).not.toBeNull();
    expect(row.querySelector('#mp-consumer-credits-due-date')).not.toBeNull();
    expect(row.querySelector('#mp-consumer-credits-legal-text')).not.toBeNull();
    expect(row.querySelector(`.${SHARED_STYLES.PAYMENT_METHOD_DETAILS}`)).not.toBeNull();
    expect(session.recordConsumerCreditsDetails).toHaveBeenCalledWith(true);
  });

  it('Given the details construction fails, When built, Then it records the failure and rethrows', () => {
    const session = buildSession();
    const brokenOptions = () => {
      throw new Error('broken options');
    };

    expect(() =>
      buildConsumerCreditsRow(cc(), buildViewDeps(), presentation, session, brokenOptions, hint),
    ).toThrow('broken options');
    expect(session.recordConsumerCreditsDetails).toHaveBeenCalledWith(false);
  });

  it('Given the row, When built, Then it requests the SDK credits contract with the fast token and pricing/pseudotoken', () => {
    const session = buildSession();

    render(session);

    expect(session.renderCreditsContract).toHaveBeenCalledWith(
      'mp-consumer-credits-legal-text',
      expect.objectContaining({ fastPaymentToken: 'fast-token', pricingId: 'cp1', pseudotoken: 'tok-coc' }),
    );
  });

  it('Given a pending credits contract, When the active credits row changes installments, Then the posted value updates immediately', () => {
    const pendingContract = new Promise(() => {});
    const session = buildSession(undefined, {
      renderCreditsContract: jest.fn(() => pendingContract),
    });
    cardInstallments.value = '12';

    const row = render(session);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '6';
    select.dispatchEvent(new Event('change', { bubbles: true }));

    expect(select.value).toBe('6');
    expect(cardInstallments.value).toBe('6');
    expect(session.updateCreditsContract).not.toHaveBeenCalled();
  });

  it('Given a pending MLC credits contract, When the buyer selects an installment, Then the rates are visible immediately', () => {
    const session = buildSession(undefined, {
      renderCreditsContract: jest.fn(() => new Promise(() => {})),
    });
    const config = buildConfig({ siteId: 'MLC', intl: 'es-CL', currency: 'CLP' });
    config.copy.consumerCreditsHint.caeMlc = 'CAE <em>de referencia</em>';
    const creditsMethod = new ConsumerCreditsMethod(config);
    const offer = cc({ installments: [installment({
      installments: 6,
      labels: ['CAE_10,80%|TIM_0,83%'],
      total_amount: '100928',
      consumer_credits: { conditions: {} },
    })] });
    const row = buildConsumerCreditsRow(
      offer, buildViewDeps({ siteId: 'MLC' }), presentation, session, options,
      (selected) => creditsMethod.buildConsumerCreditsHint(selected),
    );
    document.body.appendChild(row);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);

    const select = row.querySelector(`#${SELECT_ID}`);
    const rates = row.querySelector('#mp-consumer-credits-hint');
    const writeHtml = jest.spyOn(rates, 'innerHTML', 'set');
    try {
      select.value = '6';
      select.dispatchEvent(new Event('change'));

      expect(rates.textContent).toBe('CAE <em>de referencia</em> 10,80%. Tasa de interés mensual 0,83%. Costo total del crédito $100.928.');
      expect(rates.children).toHaveLength(0);
      expect(writeHtml).not.toHaveBeenCalled();
    } finally {
      writeHtml.mockRestore();
    }
    expect(rates.style.display).toBe('block');
    expect(cardInstallments.value).toBe('6');
    expect(row.querySelector('#mp-consumer-credits-legal-text').style.display).toBe('none');
  });

  it('renders the MLA CFTEA in a strong element while keeping the translated copy as text', async () => {
    const config = buildConfig({ siteId: 'MLA' });
    config.copy.consumerCreditsHint.cfteaMla = 'CFTEA <em>de referencia</em>';
    const creditsMethod = new ConsumerCreditsMethod(config);
    const offer = cc({ installments: [installment({
      installments: 3,
      labels: ['CFTEA_120|TNA_80|TEA_90'],
      consumer_credits: { conditions: {} },
    })] });
    const row = buildConsumerCreditsRow(
      offer, buildViewDeps({ siteId: 'MLA' }), presentation, buildSession(), options,
      (selected) => creditsMethod.buildConsumerCreditsHint(selected),
    );
    document.body.appendChild(row);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    await flush();

    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));

    const rates = row.querySelector('#mp-consumer-credits-hint');
    expect(rates.textContent).toBe('CFTEA <em>de referencia</em>: 120 - TNA: 80 - TEA: 90. Tasa fija');
    expect(rates.children).toHaveLength(1);
    expect(rates.firstElementChild.tagName).toBe('STRONG');
    expect(rates.firstElementChild.textContent).toBe('CFTEA <em>de referencia</em>: 120');
    expect(rates.querySelector('em')).toBeNull();
  });

  it('Given the buyer switched back to a saved card, When the credits contract resolves, Then it updates the contract without overwriting the card installments', async () => {
    const controller = { update: jest.fn() };
    let resolveContract;
    const pendingContract = new Promise((resolve) => { resolveContract = resolve; });
    const session = buildSession(controller, {
      renderCreditsContract: jest.fn(() => pendingContract),
    });
    const row = render(session);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '6';
    select.dispatchEvent(new Event('change'));

    row.classList.remove(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    cardInstallments.value = '12';
    cardInstallments.setAttribute('data-mp-installments-source', 'selection');

    resolveContract(controller);
    await flush();

    expect(cardInstallments.value).toBe('12');
    expect(cardInstallments.getAttribute('data-mp-installments-source')).toBe('selection');
    expect(session.dispatchInstallmentsFilledField).toHaveBeenCalledTimes(1);
    expect(session.updateCreditsContract).toHaveBeenCalledTimes(1);
    expect(session.updateCreditsContract).toHaveBeenCalledWith(controller, '6');
  });

  it('keeps the new offer due date when the removed offer contract resolves later', async () => {
    let resolveOldContract;
    const oldContract = new Promise((resolve) => { resolveOldContract = resolve; });
    const oldSession = buildSession(undefined, { renderCreditsContract: () => oldContract });
    const select = (row, count) => {
      row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
      const field = row.querySelector(`#${SELECT_ID}`);
      field.value = count;
      field.dispatchEvent(new Event('change'));
    };

    const oldRow = render(oldSession);
    select(oldRow, '6');
    oldRow.remove();

    const newSession = buildSession();
    const newRow = render(newSession, cc({ next_due_date: '2026-03-26' }));
    select(newRow, '3');
    await flush();
    const dueDate = newRow.querySelector('#mp-consumer-credits-due-date');
    const newDate = dueDate.textContent;
    expect(newDate).toContain('26/');

    resolveOldContract({ update: jest.fn() });
    await flush();

    expect(dueDate.textContent).toBe(newDate);
    expect(cardInstallments.value).toBe('3');
    expect(oldSession.dispatchInstallmentsFilledField).not.toHaveBeenCalled();
    expect(oldSession.updateCreditsContract).not.toHaveBeenCalled();
  });

  it.each(['inactive', 'detached'])('Given a credits row that is %s, When its select changes, Then it does not overwrite the posted installments', async (state) => {
    const row = render(buildSession());
    await flush();
    if (state === 'detached') {
      row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
      row.remove();
    }
    cardInstallments.value = '12';

    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));

    expect(cardInstallments.value).toBe('12');
  });

  it('Given the contract resolved, When an installment is chosen, Then it applies the hint/due-date, syncs the field and updates the contract', async () => {
    const controller = { update: jest.fn() };
    const session = buildSession(controller);
    const row = render(session);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    await flush();

    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));

    expect(session.dispatchInstallmentsFilledField).toHaveBeenCalled();
    expect(row.querySelector('#mp-consumer-credits-hint').textContent).toBe('HINT');
    expect(row.querySelector('#mp-consumer-credits-hint').style.display).toBe('block');
    expect(row.querySelector('#mp-consumer-credits-due-date').style.display).toBe('block');
    expect(cardInstallments.value).toBe('3');
    expect(session.updateCreditsContract).toHaveBeenCalledWith(controller, '3');
    expect(session.recordConsumerCreditsHint).toHaveBeenCalledWith(true, undefined);
  });

  async function selectInstallment(copy, methodOverrides = {}) {
    let onContractRendered;
    const contractReady = new Promise((resolve) => { onContractRendered = resolve; });
    const session = buildSession(undefined, { recordCreditsContractRendered: jest.fn(onContractRendered) });
    const row = buildConsumerCreditsRow(
      cc(methodOverrides), buildViewDeps({ copy: { consumerCreditsDueDateText: copy } }),
      presentation, session, options, hint,
    );
    document.body.appendChild(row);
    await contractReady;
    expect(session.recordCreditsContractRendered).toHaveBeenCalledWith(true);
    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));
    expect(session.recordConsumerCreditsDueDate).toHaveBeenCalledWith(true);
    return row.querySelector('#mp-consumer-credits-due-date');
  }

  const dueDateCopies = [
    ['en', 'The first installment <b>is due on</b>'],
    ...['es', 'es_AR', 'es_MX', 'pt'].map((locale) => {
      const catalog = fs.readFileSync(path.resolve(__dirname, '../../../../../../i18n/languages', `woocommerce-mercadopago-${locale}.po`), 'utf8');
      const match = catalog.match(/msgid "The first installment <b>is due on<\/b>"\nmsgstr "([^"\n]+)"/);
      if (!match) throw new Error(`Missing Credits due-date translation: ${locale}`);
      return [locale, match[1]];
    }),
  ];

  it.each(dueDateCopies)('Given the real %s due-date copy, When an installment is selected, Then bold renders without literal tags', async (locale, copy) => {
    const dueDate = await selectInstallment(copy);
    expect(dueDate.textContent).toBe(`${copy.replace(/<\/?b>/g, '')} 15/mar.`);
    expect([...dueDate.querySelectorAll('b')].map((node) => node.textContent)).toEqual([
      copy.match(/<b>(.*?)<\/b>/)[1], '15/mar',
    ]);
    expect(dueDate.textContent).not.toContain('<b>');
    expect(dueDate.style.display).toBe('block');
  });

  it.each(['Primeira parcela em', '', null, undefined])('Given unformatted or missing copy %p, When selected, Then the date remains readable', async (copy) => {
    const dueDate = await selectInstallment(copy);
    expect(dueDate.textContent).toBe(`${copy ?? ''} 15/mar.`);
    expect([...dueDate.querySelectorAll('b')].map((node) => node.textContent)).toEqual(['15/mar']);
  });

  it('Given unexpected markup in the copy and date, When selected, Then only exact bold markers create elements', async () => {
    const copy = 'First <b>due <img src=x onerror=alert(1)></b> <script>alert(1)</script>';
    const date = '<img src=x onerror=alert(1)>';
    const dueDate = await selectInstallment(copy, { next_due_date: date });
    expect(dueDate.textContent).toBe(`First due <img src=x onerror=alert(1)> <script>alert(1)</script> ${date}.`);
    expect(dueDate.querySelector('img, script, [onerror]')).toBeNull();
    expect([...dueDate.querySelectorAll('b')].map((node) => node.textContent)).toEqual([
      'due <img src=x onerror=alert(1)>', date,
    ]);
  });

  it('Given a Brazilian site, When an installment is chosen, Then the debit-auto legal text is a DOM span (not raw HTML)', async () => {
    const session = buildSession();
    const row = render(session);
    await flush();

    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));

    const debitAuto = document.getElementById('mp-consumer-credits-debit-auto-text');
    expect(debitAuto.style.display).toBe('block');
    const span = debitAuto.querySelector('span');
    expect(span).not.toBeNull();
    expect(span.textContent).toBe('Débito automático');
  });

  it('Given the contract render rejects, When the active credits row changes installments, Then it still updates the posted value and records the failure', async () => {
    const error = new Error('contract failed');
    const session = buildSession(undefined, {
      renderCreditsContract: jest.fn(() => Promise.reject(error)),
    });

    const row = render(session);
    row.classList.add(SHARED_STYLES.PAYMENT_METHOD_SELECTED);
    cardInstallments.value = '12';
    await flush();

    const select = row.querySelector(`#${SELECT_ID}`);
    select.value = '3';
    select.dispatchEvent(new Event('change'));

    expect(cardInstallments.value).toBe('3');
    expect(session.recordCreditsContractRendered).toHaveBeenCalledWith(false, error);
    expect(session.updateCreditsContract).not.toHaveBeenCalled();
  });
});
