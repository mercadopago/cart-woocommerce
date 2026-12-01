/**
 * Plugin side of the A/B test of Fast Payments in the Mercado Pago (Checkout Pro) row: the contract
 * with the scripts repository bundle (window.mpChoProFastPaymentsAb), as read by
 * MPCheckoutProFastPaymentsAb in assets/js/checkouts/basic/mp-checkout-pro-fast-payments.js.
 */
const { MPCheckoutProFastPaymentsAb } = require('../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');

const { GLOBAL, READY_EVENT, TIMEOUT_MS } = MPCheckoutProFastPaymentsAb;

const flush = async () => {
  for (let i = 0; i < 20; i += 1) await Promise.resolve();
};

function bundle(overrides = {}) {
  return {
    isActive: jest.fn(() => Promise.resolve(true)),
    assign: jest.fn(() => Promise.resolve('cho_pro_B')),
    reportEligibility: jest.fn(),
    reportResolution: jest.fn(),
    ...overrides,
  };
}

const adapter = () => new MPCheckoutProFastPaymentsAb({ win: window });

describe('MPCheckoutProFastPaymentsAb', () => {
  beforeEach(() => {
    jest.useFakeTimers();
    MPCheckoutProFastPaymentsAb.activeRequest = null;
  });

  afterEach(() => {
    jest.useRealTimers();
    delete window[GLOBAL];
  });

  test('Given the bundle is published, When the state is read twice on the page, Then the bundle is asked once', async () => {
    window[GLOBAL] = bundle();

    await expect(adapter().isActive()).resolves.toBe(true);
    await expect(adapter().isActive()).resolves.toBe(true);
    expect(window[GLOBAL].isActive).toHaveBeenCalledTimes(1);
  });

  test('Given no bundle, When its wait runs out, Then the test is off', async () => {
    const active = adapter().isActive();
    await flush();
    jest.advanceTimersByTime(TIMEOUT_MS);

    await expect(active).resolves.toBe(false);
  });

  test('Given the bundle loads after the page, When it announces itself within the wait, Then its state is used', async () => {
    const active = adapter().isActive();
    await flush();

    window[GLOBAL] = bundle();
    window.dispatchEvent(new Event(READY_EVENT));

    await expect(active).resolves.toBe(true);
  });

  test.each([
    ['a non-boolean state', { isActive: () => Promise.resolve('true') }],
    ['a rejected state', { isActive: () => Promise.reject(new Error('down')) }],
    ['a state that throws', { isActive: () => { throw new Error('down'); } }],
  ])('Given the bundle answers with %s, When the state is read, Then the test is off', async (_name, override) => {
    window[GLOBAL] = bundle(override);

    await expect(adapter().isActive()).resolves.toBe(false);
  });

  test('Given a global without assign, When its wait runs out, Then it counts as no bundle and the test is off', async () => {
    window[GLOBAL] = bundle({ assign: 'cho_pro_B' });
    const active = adapter().isActive();
    await flush();
    jest.advanceTimersByTime(TIMEOUT_MS);

    await expect(active).resolves.toBe(false);
    expect(window[GLOBAL].isActive).not.toHaveBeenCalled();
  });

  test('Given the bundle never answers its state, When its wait runs out, Then the test is off', async () => {
    window[GLOBAL] = bundle({ isActive: () => new Promise(() => {}) });
    const active = adapter().isActive();
    await flush();
    jest.advanceTimersByTime(TIMEOUT_MS);

    await expect(active).resolves.toBe(false);
  });

  test.each([['cho_pro_A'], ['cho_pro_B']])('Given the bundle assigns %s, When the arm is resolved, Then it is kept for the controller', async (variant) => {
    window[GLOBAL] = bundle({ assign: jest.fn(() => Promise.resolve(variant)) });
    const ab = adapter();

    await expect(ab.resolveVariant({ checkout: 'classic' })).resolves.toBe(variant);
    await expect(ab.resolveVariant({ checkout: 'classic' })).resolves.toBe(variant);
    expect(window[GLOBAL].assign).toHaveBeenCalledTimes(1);
    expect(window[GLOBAL].assign).toHaveBeenCalledWith({ checkout: 'classic' });
    expect(ab.variant).toBe(variant);
  });

  test.each([
    ['an old arm', () => Promise.resolve('v2.1')],
    ['markup', () => Promise.resolve('<img src=x onerror=alert(1)>')],
    ['an object', () => Promise.resolve({ toString: () => 'cho_pro_B' })],
    ['a rejection', () => Promise.reject(new Error('down'))],
    ['a throw', () => { throw new Error('down'); }],
  ])('Given the bundle assigns %s, When the arm is resolved, Then the buyer has no arm', async (_name, assign) => {
    window[GLOBAL] = bundle({ assign });

    await expect(adapter().resolveVariant({ checkout: 'blocks' })).resolves.toBeNull();
  });

  test('Given the test is off, When the arm is resolved, Then assign is never called', async () => {
    window[GLOBAL] = bundle({ isActive: jest.fn(() => Promise.resolve(false)) });

    await expect(adapter().resolveVariant({ checkout: 'classic' })).resolves.toBeNull();
    expect(window[GLOBAL].assign).not.toHaveBeenCalled();
  });

  test('Given the bundle never answers the arm, When its wait runs out, Then the buyer has no arm', async () => {
    window[GLOBAL] = bundle({ assign: () => new Promise(() => {}) });
    const variant = adapter().resolveVariant({ checkout: 'order_pay' });
    await flush();
    jest.advanceTimersByTime(TIMEOUT_MS);

    await expect(variant).resolves.toBeNull();
  });

  test('Given the bundle reports eligibility, When the row reports it, Then the result and context reach the bundle', () => {
    window[GLOBAL] = bundle();

    adapter().reportEligibility('eligible', { checkout: 'classic', decision_time_ms: 120 });

    expect(window[GLOBAL].reportEligibility).toHaveBeenCalledWith('eligible', { checkout: 'classic', decision_time_ms: 120 });
  });

  test('Given a prepared resolution, When the controller confirms it, Then only the checkout reaches the optional hook', async () => {
    window[GLOBAL] = bundle();

    expect(adapter().reportResolution({ checkout: 'order_pay' })).toBeUndefined();
    await flush();

    expect(window[GLOBAL].reportResolution).toHaveBeenCalledWith({ checkout: 'order_pay' });
    expect(window[GLOBAL].isActive).not.toHaveBeenCalled();
    expect(window[GLOBAL].assign).not.toHaveBeenCalled();
    expect(window[GLOBAL].reportEligibility).not.toHaveBeenCalled();
  });

  test.each([
    ['no bundle', undefined],
    ['an older bundle', bundle({ reportResolution: undefined })],
    ['a non-function hook', bundle({ reportResolution: true })],
    ['a throwing hook', bundle({ reportResolution: () => { throw new Error('down'); } })],
    ['a rejected hook', bundle({ reportResolution: () => Promise.reject(new Error('down')) })],
    ['a pending hook', bundle({ reportResolution: () => new Promise(() => {}) })],
  ])('Given %s, When the row confirms its resolution, Then telemetry does not escape or block', async (_name, api) => {
    if (api) window[GLOBAL] = api;

    expect(adapter().reportResolution({ checkout: 'classic' })).toBeUndefined();
    await flush();
  });

  test.each([
    ['no bundle', undefined],
    ['a bundle without reportEligibility', bundle({ reportEligibility: undefined })],
    ['a reportEligibility that throws', bundle({ reportEligibility: () => { throw new Error('down'); } })],
  ])('Given %s, When the row reports eligibility, Then nothing breaks', (_name, api) => {
    if (api) window[GLOBAL] = api;

    expect(() => adapter().reportEligibility('not_eligible', { checkout: 'classic' })).not.toThrow();
  });
});
