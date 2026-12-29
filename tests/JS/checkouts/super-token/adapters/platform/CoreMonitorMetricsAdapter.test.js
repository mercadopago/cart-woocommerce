const { CoreMonitorMetricsAdapter } = require('@super-token/adapters/platform/CoreMonitorMetricsAdapter');
const { setCheckoutTelemetryContext } = require('@super-token/adapters/platform/checkoutTelemetryContext');
const { SuperTokenAuthenticator } = require('@super-token/adapters/runtime/SuperTokenAuthenticator');

const CORE_MONITOR_URL = 'https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/big';

function lastFetch() {
  const call = global.fetch.mock.calls[global.fetch.mock.calls.length - 1];
  return { url: call[0], body: JSON.parse(call[1].body), options: call[1] };
}

const TEST_PARAMS = {
  plugin_version: '8.9.0',
  platform_version: '9.0',
  site_id: 'MLB',
  cust_id: 'CUST_1',
  location: 'checkout',
  platform_id: 'BP1',
};

function buildAdapter() {
  const sdk = { getSDKInstanceId: jest.fn().mockReturnValue('SDK_1') };
  return new CoreMonitorMetricsAdapter(sdk, '2.0.0', TEST_PARAMS);
}

describe('CoreMonitorMetricsAdapter', () => {
  beforeEach(() => {
    setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'not_available' });
    window.melidata = {};
    global.fetch = jest.fn().mockResolvedValue({});
    jest.spyOn(document, 'dispatchEvent').mockImplementation(() => true);
  });

  afterEach(() => {
    jest.restoreAllMocks();
    delete window.melidata;
    delete window.wc_mercadopago_smart_pix_params;
    setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'not_available' });
  });

  it.each([
    ['chopro', 'cho_pro_A'], ['chopro', 'cho_pro_B'], ['chopro', 'not_available'],
    ['chocustom', 'cho_pro_A'], ['chocustom', 'cho_pro_B'], ['chocustom', 'not_available'],
    ['another_checkout', 'cho_pro_A'], ['another_checkout', 'cho_pro_B'], ['another_checkout', 'not_available'],
  ])('attributes an error to row %s and assignment %s without replacing its error code', (row, variant) => {
    setCheckoutTelemetryContext({ checkout_row: row, ab_variant: variant });
    buildAdapter().errorToAuthorizePayment(new Error('SDK failure'));
    expect(lastFetch().body.details).toMatchObject({ checkout_row: row, ab_variant: variant, event: expect.any(String) });
  });

  it('preserves a caller-supplied row in the operation snapshot after the page and source context change', () => {
    const adapter = buildAdapter();
    const context = { checkout_row: 'another_checkout', ab_variant: 'cho_pro_B' };
    const operation = adapter.captureTelemetry(context);
    context.checkout_row = 'chopro';
    setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'cho_pro_A' });

    operation.registerClickOnPlaceOrderButton();

    expect(lastFetch().body.details).toMatchObject({ checkout_row: 'another_checkout', ab_variant: 'cho_pro_B' });
  });

  it('keeps the supplied row when a later update only changes the assignment', () => {
    setCheckoutTelemetryContext({ checkout_row: 'another_checkout' });
    setCheckoutTelemetryContext({ ab_variant: 'cho_pro_A' });

    buildAdapter().registerClickOnPlaceOrderButton();

    expect(lastFetch().body.details).toMatchObject({ checkout_row: 'another_checkout', ab_variant: 'cho_pro_A' });
  });

  it('keeps the operation context when an authenticator rejects after switching rows', async () => {
    let fail;
    const sdk = { authenticator: () => new Promise((resolve, reject) => { fail = reject; }) };
    const authenticator = new SuperTokenAuthenticator(sdk, {}, buildAdapter(), 'BP1', 'MLB');
    setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
    const request = authenticator.buildAuthenticator('10.00', 'buyer@example.test');
    setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'cho_pro_A' });
    fail(new Error('SDK unavailable'));
    await request;
    expect(lastFetch().body.details).toMatchObject({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
    buildAdapter().registerClickOnPlaceOrderButton();
    expect(lastFetch().body.details).toMatchObject({ checkout_row: 'chocustom', ab_variant: 'cho_pro_A' });
  });

  it('Given the CDN mitigation showed the hosted Checkout Pro list again, When it reports, Then one Checkout Pro row event is sent', () => {
    setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });

    buildAdapter().choProHostRestored();

    expect(global.fetch).toHaveBeenCalledTimes(1);
    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/super_token_cho_pro_host_restored`);
    expect(body).toMatchObject({ value: 'true' });
    expect(body.details).toMatchObject({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
  });

  it('does not read a persisted cookie as current experiment assignment', () => {
    document.cookie = 'mp_st_variant=cho_pro_B; path=/';
    buildAdapter().registerClickOnPlaceOrderButton();
    expect(lastFetch().body.details).toMatchObject({ checkout_row: 'chocustom', ab_variant: 'not_available' });
    document.cookie = 'mp_st_variant=; max-age=0; path=/';
  });

  describe('Checkout Pro experiment SDK correlation', () => {
    const contexts = [
      ['chopro', 'cho_pro_A', 'not_available'],
      ['chopro', 'cho_pro_B', 'not_available'],
      ['chopro', 'not_available', 'not_available'],
      ['chocustom', 'cho_pro_A', 'not_available'],
      ['chocustom', 'cho_pro_B', 'not_available'],
      ['chocustom', 'not_available', 'Unknown'],
      ['another_checkout', 'not_available', 'Unknown'],
    ];
    const unavailableSdks = [
      ['absent SDK', () => undefined],
      ['missing getter', () => ({})],
      ['empty identifier', () => ({ getSDKInstanceId: () => '' })],
      ['throwing getter', () => ({ getSDKInstanceId: () => { throw new Error('SDK unavailable'); } })],
    ];

    describe.each(unavailableSdks)('%s', (label, resolveSdk) => {
      it.each(contexts)('keeps the SDK absence contract for %s/%s', (row, variant, expected) => {
        setCheckoutTelemetryContext({ checkout_row: row, ab_variant: variant });
        const resolver = jest.fn(resolveSdk);
        const adapter = new CoreMonitorMetricsAdapter(resolver, '2.0.0', TEST_PARAMS);
        expect(resolver).not.toHaveBeenCalled();

        adapter.registerClickOnPlaceOrderButton();

        expect(resolver).toHaveBeenCalledTimes(1);
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(lastFetch().body.details).toMatchObject({
          checkout_row: row, ab_variant: variant, sdk_instance_id: expected,
        });
        expect(adapter.getSdkInstanceId()).toBe('Unknown');
      });
    });

    it.each(contexts)('preserves an available identifier for %s/%s', (row, variant) => {
      setCheckoutTelemetryContext({ checkout_row: row, ab_variant: variant });
      buildAdapter().registerClickOnPlaceOrderButton();
      expect(lastFetch().body.details.sdk_instance_id).toBe('SDK_1');
    });

    it('uses the captured experiment context for a late metric with no SDK', () => {
      setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
      const operation = new CoreMonitorMetricsAdapter(undefined, '2.0.0', TEST_PARAMS).captureTelemetry();
      setCheckoutTelemetryContext({ checkout_row: 'chocustom', ab_variant: 'not_available' });

      operation.registerClickOnPlaceOrderButton();

      expect(lastFetch().body.details).toMatchObject({
        checkout_row: 'chopro', ab_variant: 'cho_pro_B', sdk_instance_id: 'not_available',
      });
    });

    it('keeps the shared Smart Pix diagnostic outside experiment normalization', () => {
      setCheckoutTelemetryContext({ checkout_row: 'chopro', ab_variant: 'cho_pro_B' });
      window.wc_mercadopago_smart_pix_params = { site_id: 'MLB', standalone_bridge: 'disabled' };
      new CoreMonitorMetricsAdapter(undefined, '2.0.0', TEST_PARAMS)
        .smartPixEligibilityFailure({ code: 'SDK_GET_ACCOUNT_FAILED' }, []);

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/smart_pix_checkout_error`);
      expect(body.details).not.toHaveProperty('sdk_instance_id');
      expect(body.details).not.toHaveProperty('checkout_row');
      expect(body.details.ab_variant).toBe('not_available');
    });
  });

  it('reports the shared SDK eligibility error for Smart Pix with selected fields and secrets redacted', () => {
    window.wc_mercadopago_smart_pix_params = { site_id: 'MLB', standalone_bridge: 'disabled' };
    const adapter = buildAdapter();
    adapter.smartPixEligibilityFailure({ code: 'SDK_GET_ACCOUNT_FAILED', message: 'Original SDK failure private-token buyer@example.test',
      payer: { name: 'PRIVATE_BUYER' }, request: { secret: 'PRIVATE_REQUEST' } }, ['private-token', 'buyer@example.test']);
    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/smart_pix_checkout_error`);
    expect(body.value).toBe('1');
    expect(body.details).toMatchObject({ event: 'eligibility_failed', reason: 'sdk_get_account_failed', sdk_instance_id: 'SDK_1' });
    expect(body.message).toContain('Original SDK failure');
    for (const secret of ['private-token', 'buyer@example.test', 'PRIVATE_BUYER', 'PRIVATE_REQUEST']) expect(body.message).not.toContain(secret);
  });

  it('redacts other e-mails, bearer credentials and JWTs echoed by the SDK in the Smart Pix diagnostic', () => {
    window.wc_mercadopago_smart_pix_params = { site_id: 'MLB', standalone_bridge: 'disabled' };
    // Assembled at runtime so the fixtures are not literal credentials in the source.
    const jwt = ['eyJhbGciOiJub25lIn0', 'eyJzdWIiOiJ0ZXN0In0', 'c2lnbmF0dXJl'].join('.');
    const bearer = ['Bearer', 'opaque-test-value'].join(' ');
    const adapter = buildAdapter();

    adapter.smartPixEligibilityFailure({
      code: 'SDK_UNAUTHORIZED',
      message: `Rejected other.buyer@example.test with ${bearer} and token ${jwt}`,
    }, ['buyer@example.test']);

    const { body } = lastFetch();
    expect(body.details).toMatchObject({ event: 'eligibility_failed', reason: 'sdk_unauthorized' });
    expect(body.message).toContain('Rejected [REDACTED_EMAIL] with Bearer [REDACTED] and token [REDACTED_JWT]');
    for (const secret of ['other.buyer@example.test', 'opaque-test-value', jwt]) expect(body.message).not.toContain(secret);
  });

  it('does not treat an empty shared account list or disabled Smart Pix as eligibility failure', () => {
    const adapter = buildAdapter();
    adapter.smartPixEligibilityFailure(new Error('Original SDK failure'), []);
    window.wc_mercadopago_smart_pix_params = { site_id: 'MLB', standalone_bridge: 'disabled' };
    adapter.smartPixEligibilityFailure(new Error('EMPTY_ACCOUNT_PAYMENT_METHODS'), []);
    expect(global.fetch).not.toHaveBeenCalled();
  });

  it('Given a success metric, When it is sent, Then it POSTs to the Core Monitor URL with the preserved payload shape', () => {
    const adapter = buildAdapter();

    adapter.canUseSuperToken(true);

    const { url, body, options } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/can_use_super_token`);
    expect(options.method).toBe('POST');
    expect(body.value).toBe('true');
    expect(body.plugin_version).toBe('8.9.0');
    expect(body.details).toMatchObject({
      site_id: 'MLB',
      cust_id: 'CUST_1',
      environment: 'prod',
      sdk_instance_id: 'SDK_1',
      js_version: '2.0.0',
    });
  });

  it('Given a security-code update error, When the metric is sent, Then the non-sensitive payment-method id is used as value (not its token)', () => {
    const adapter = buildAdapter();

    // token is intentionally passed alongside id to assert id takes precedence as the metric value
    adapter.errorToUpdateSecurityCode(new Error('boom'), { id: 'PM_ID_1', token: 'PM_TOKEN_1' });

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/error_to_update_security_code`);
    expect(body.value).toBe('PM_ID_1');
    expect(JSON.stringify(body)).not.toContain('PM_TOKEN_1');
    expect(body.message).toBe('boom');
    expect(body.details.event).toBe('UNKNOWN_ERROR');
    expect(document.dispatchEvent).toHaveBeenCalled();
  });

  it('Given an authorized pseudotoken, When the metric is sent, Then the sensitive pseudotoken is not transmitted and the value is a non-sensitive boolean', () => {
    const adapter = buildAdapter();

    adapter.registerAuthorizedPseudotoken(true);

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/authorized_pseudotoken`);
    expect(body.value).toBe('true');
    expect(body.message).toBe('input_exists:true');
  });

  it('Given an error that mentions the email field, When normalized, Then the diagnostic message is preserved', () => {
    const adapter = buildAdapter();

    adapter.canUseSuperToken(false, { message: 'the email is invalid' });

    expect(lastFetch().body.message).toBe('the email is invalid');
  });

  it('Given an unmapped submit error, When reported, Then the real code and diagnostic message are preserved', () => {
    const adapter = buildAdapter();

    adapter.errorOnSubmit('SDK_CHALLENGE_EXPIRED_409', new Error('challenge expired after authenticator callback'));

    const { body } = lastFetch();
    expect(body.value).toBe('SDK_CHALLENGE_EXPIRED_409');
    expect(body.message).toBe('challenge expired after authenticator callback');
  });

  it('Given a failed credits contract render, When reported, Then it dispatches a MeliData error event and sends the metric', () => {
    const adapter = buildAdapter();

    adapter.renderCreditsContract(false, new Error('render failed'));

    expect(document.dispatchEvent).toHaveBeenCalled();
    expect(lastFetch().url).toBe(`${CORE_MONITOR_URL}/render_credits_contract`);
    expect(lastFetch().body.value).toBe('false');
  });

  it('Given a store language that diverges from the credential site, When reported, Then value is the language and message the site', () => {
    buildAdapter().storeLanguageDivergesFromSite('es-es', 'mlc');

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/super_token_store_language_divergence`);
    expect(body.value).toBe('es-es');
    expect(body.message).toBe('MLC');
  });

  it('Given MLC Credits removed for missing rates, When reported, Then value is the reason set and message the site', () => {
    buildAdapter().consumerCreditsDiscarded('missing_cae/missing_tim', 'mlc');

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/super_token_consumer_credits_discarded`);
    expect(body.value).toBe('missing_cae/missing_tim');
    expect(body.message).toBe('MLC');
  });

  // Initialization resilience metrics (TASK-010) — names preserved 1:1 from the
  // legacy mp-super-token.js; the four check signals moved onto Core Monitor.
  describe('initialization resilience metrics', () => {
    it('Given the SDK loaded, When reported, Then it sends super_token_sdk_loaded=true', () => {
      buildAdapter().superTokenSdkLoaded();

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/super_token_sdk_loaded`);
      expect(body.value).toBe('true');
    });

    it('Given an init source and elapsed time, When reported, Then value is the source and message carries elapsed_ms', () => {
      buildAdapter().reportInitSource('fallback_poll', 1200);

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/super_token_init_source`);
      expect(body.value).toBe('fallback_poll');
      expect(body.message).toBe('elapsed_ms:1200');
    });

    it('Given a successful init, When reported, Then it sends SUPER_TOKEN_INITIALIZATION_SUCCESS with the origin and success event', () => {
      buildAdapter().superTokenInitializationSuccess('mp_card_form_mounted');

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/SUPER_TOKEN_INITIALIZATION_SUCCESS`);
      expect(body.message).toContain('Dispatched from: mp_card_form_mounted');
      expect(body.details.event).toBe('mp_super_token_init_success');
    });

    it('Given an init error, When reported, Then it preserves diagnostics and redacts only sensitive values', () => {
      buildAdapter().superTokenInitializationError(new Error('buyer@example.com token=secret'), 'mp_card_form_mounted');

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/SUPER_TOKEN_INITIALIZATION_ERROR`);
      expect(body.message).toContain('[REDACTED_EMAIL]');
      expect(body.message).toContain('token=[REDACTED]');
      expect(body.message).not.toContain('buyer@example.com');
      expect(body.message).not.toContain('secret');
      expect(body.message).toContain('Dispatched from: mp_card_form_mounted');
      expect(body.details.event).toBe('mp_super_token_init_error');
    });

    it('Given missing classes, When reported, Then it sends SUPER_TOKEN_CLASSES_NOT_EXISTS with the summary and origin', () => {
      buildAdapter().superTokenClassesNotExist('Authenticator class did not load.', 'mp_card_form_mounted');

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/SUPER_TOKEN_CLASSES_NOT_EXISTS`);
      expect(body.message).toBe('Authenticator class did not load. Dispatched from: mp_card_form_mounted');
      expect(body.details.event).toBe('mp_super_token_init_error');
    });

    it('Given the trigger handler is not listening, When reported, Then it sends SUPER_TOKEN_TRIGGER_HANDLER_NOT_LISTENING', () => {
      buildAdapter().superTokenTriggerHandlerNotListening('mp_card_form_mounted');

      expect(lastFetch().url).toBe(`${CORE_MONITOR_URL}/SUPER_TOKEN_TRIGGER_HANDLER_NOT_LISTENING`);
    });

    it('Given the SDK instance is missing, When reported, Then it sends MP_SDK_INSTANCE_NOT_EXISTS', () => {
      buildAdapter().mpSdkInstanceNotExists('mp_card_form_mounted');

      expect(lastFetch().url).toBe(`${CORE_MONITOR_URL}/MP_SDK_INSTANCE_NOT_EXISTS`);
    });
  });

  // Ported 1:1 from the legacy MPSuperTokenMetrics suite
  // (tests/JS/checkouts/super-token/v2.1/entities/super-token-metrics.test.js) — the
  // adapter kept the behavior but had lost this coverage. sendMetric is spied so the
  // mocked fetch only serves the cache-age HEAD/GET probes, not the metric POST.
  describe('sendStaleCacheMetrics()', () => {
    const headers = (map) => ({ get: (key) => map[key] ?? null });
    let adapter;
    let sendMetricSpy;

    beforeEach(() => {
      localStorage.clear();
      adapter = buildAdapter();
      sendMetricSpy = jest.spyOn(adapter, 'sendMetric').mockImplementation(() => {});
    });

    it('Given already checked within 24h, When called, Then it does not send any metric', async () => {
      localStorage.setItem('mp_js_cache_age_checked', String(Date.now()));

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).not.toHaveBeenCalled();
    });

    it('Given last check was over 24h ago, When called, Then it sends one metric per file', async () => {
      localStorage.setItem('mp_js_cache_age_checked', String(Date.now() - 86400001));
      global.fetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: headers({ 'last-modified': 'Mon, 10 Mar 2026 10:00:00 GMT' }),
      });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).toHaveBeenCalledTimes(4);
    });

    it('Given only the age header (no last-modified), When called, Then it uses age as the fallback', async () => {
      global.fetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: headers({ age: '1296000' }),
      });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).toHaveBeenCalledTimes(4);
      const firstCall = sendMetricSpy.mock.calls[0];
      expect(firstCall[0]).toBe('mp_js_cache_age');
      expect(firstCall[1]).toBe('15');
      expect(firstCall[2]).toContain('file : card-form');
      expect(firstCall[2]).toContain('age_days : 15');
    });

    it('Given HEAD returns 405, When called, Then it retries with GET Range and sends the metric', async () => {
      let callCount = 0;
      global.fetch = jest.fn().mockImplementation((url, options) => {
        callCount++;
        if (options.method === 'HEAD') {
          return Promise.resolve({ status: 405, headers: headers({}) });
        }
        return Promise.resolve({ ok: true, status: 206, headers: headers({ age: '864000' }) });
      });

      await adapter.sendStaleCacheMetrics();

      expect(callCount).toBe(8);
      expect(sendMetricSpy).toHaveBeenCalledTimes(4);
      expect(sendMetricSpy.mock.calls[0][1]).toBe('10');
    });

    it('Given only a last-modified header, When called, Then it computes age_days from last-modified', async () => {
      global.fetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: headers({ 'last-modified': new Date(Date.now() - 30 * 86400000).toUTCString() }),
      });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).toHaveBeenCalledTimes(4);
      const ageDays = parseInt(sendMetricSpy.mock.calls[0][1], 10);
      expect(ageDays).toBeGreaterThanOrEqual(29);
      expect(ageDays).toBeLessThanOrEqual(31);
    });

    it('Given plugin_js_base_url is absent, When called, Then it fetches from the hardcoded fallback path', async () => {
      const capturedUrls = [];
      global.fetch = jest.fn().mockImplementation((url) => {
        capturedUrls.push(url);
        return Promise.resolve({ ok: true, status: 200, headers: headers({ age: '86400' }) });
      });

      await adapter.sendStaleCacheMetrics();

      expect(capturedUrls[0]).toContain('/wp-content/plugins/woocommerce-mercadopago/assets/js/');
      expect(capturedUrls[0]).toContain('card-form.min.js');
    });

    it('Given response is not ok (404), When called, Then it does not send any metric', async () => {
      global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 404, headers: headers({}) });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).not.toHaveBeenCalled();
    });

    it('Given no cache headers, When called, Then it does not send any metric', async () => {
      global.fetch = jest.fn().mockResolvedValue({ ok: true, status: 200, headers: headers({}) });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).not.toHaveBeenCalled();
    });

    it('Given a malformed last-modified header, When called, Then it does not send a metric with NaN', async () => {
      global.fetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: headers({ 'last-modified': 'invalid-date' }),
      });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).not.toHaveBeenCalled();
    });

    it('Given fetch throws, When called, Then it silently skips without sending a metric', async () => {
      global.fetch = jest.fn().mockRejectedValue(new Error('CORS error'));

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).not.toHaveBeenCalled();
    });

    it('Given both age and last-modified headers, When called, Then last-modified takes priority over age', async () => {
      global.fetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        headers: headers({ age: '259200', 'last-modified': new Date(Date.now() - 20 * 86400000).toUTCString() }),
      });

      await adapter.sendStaleCacheMetrics();

      expect(sendMetricSpy).toHaveBeenCalledTimes(4);
      // age header would give 3 days; last-modified gives ~20 — priority is last-modified.
      const ageDays = parseInt(sendMetricSpy.mock.calls[0][1], 10);
      expect(ageDays).toBeGreaterThanOrEqual(19);
      expect(ageDays).toBeLessThanOrEqual(21);
    });
  });

  // Contract for the ad-hoc sendMetric call sites promoted to named semantic methods. Each must
  // preserve the legacy metric name/value/message 1:1 so the Datadog dashboards keep matching.
  describe('semantic orchestration metrics — contract', () => {
    it.each([
      ['registerWithdraw', 'super_token_withdraw', 'false', ''],
      ['authExpiredOnSubmit', 'super_token_auth_expired_on_submit', 'true', ''],
      ['skippedNoEmail', 'super_token_skipped_no_email', 'true', ''],
      ['skippedInvalidEmail', 'super_token_skipped_invalid_email', 'true', ''],
      ['emailCaptured', 'super_token_email_captured', 'true', ''],
      ['resetOnAmountChange', 'super_token_reset_on_amount_change', 'true', ''],
      ['resetOnEmailChange', 'super_token_reset_on_email_change', 'true', ''],
    ])('Given %s(), When called, Then it POSTs %s with value %p and message %p', (method, name, value, message) => {
      const adapter = buildAdapter();

      adapter[method]();

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/${name}`);
      expect(body.value).toBe(value);
      expect(body.message).toBe(message);
    });

    it.each([
      'super_token_restore_active_method_not_set',
      'super_token_restore_element_not_found',
      'super_token_restore_installments_dropdown_not_found',
      'super_token_restore_installment_option_not_found',
    ])(
      'Given reportRestoreError(%p), When called, Then it POSTs that reason with the restore error message',
      (reason) => {
        const adapter = buildAdapter();

        adapter.reportRestoreError(reason);

        const { url, body } = lastFetch();
        expect(url).toBe(`${CORE_MONITOR_URL}/${reason}`);
        expect(body.value).toBe('true');
        expect(body.message).toBe('mp_super_token_restore_error');
      },
    );

    it('Given customCheckoutHandlerMissingOnInstallmentValidation(), When called, Then it POSTs the legacy name/value/message 1:1', () => {
      const adapter = buildAdapter();

      adapter.customCheckoutHandlerMissingOnInstallmentValidation();

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/mp_custom_checkout_handler_missing`);
      expect(body.value).toBe('installment_validation_failed');
      expect(body.message).toBe('mpCustomCheckoutHandler was undefined during installment validation cleanup');
    });

    // sendMetric stays PUBLIC: older plugin installs load the same per-variant CDN bundle and call
    // window.mpSuperTokenMetrics.sendMetric(...) directly, so the published instance must keep it.
    it('Given sendMetric() called directly (legacy compatibility surface), When invoked, Then it POSTs the raw metric', () => {
      const adapter = buildAdapter();

      adapter.sendMetric('some_external_metric', 'a_value', 'a_message');

      const { url, body } = lastFetch();
      expect(url).toBe(`${CORE_MONITOR_URL}/some_external_metric`);
      expect(body.value).toBe('a_value');
      expect(body.message).toBe('a_message');
    });
  });

  describe('closed experiment attribution', () => {
    afterEach(() => { document.cookie = 'mp_st_variant=;max-age=0;path=/'; });
    it.each(['v2', 'v2.1', 'fetch_failed', 'v3', '%', '']) (
      'reports not_available regardless of legacy cookie %p', (cookie) => {
        document.cookie = `mp_st_variant=${cookie};path=/`;
        buildAdapter().canUseSuperToken(true);
        expect(lastFetch().body.details.ab_variant).toBe('not_available');
      },
    );
  });
});

describe('CoreMonitorMetricsAdapter — named metric surface', () => {
  beforeEach(() => {
    window.melidata = {};
    global.fetch = jest.fn().mockResolvedValue({});
    jest.spyOn(document, 'dispatchEvent').mockImplementation(() => true);
  });

  afterEach(() => {
    jest.restoreAllMocks();
    delete window.melidata;
  });

  it.each([
    ['errorToAuthorizePayment', 'error_to_authorize_payment'],
    ['errorToGetAccountPaymentMethods', 'error_to_get_account_payment_methods'],
    ['errorToGetSimplifiedAuth', 'error_to_get_simplified_auth'],
    ['errorToGetFastPaymentToken', 'error_to_get_fast_payment_token'],
    ['errorToBuildAuthenticator', 'error_to_build_authenticator'],
    ['errorToUpdateCreditsContract', 'error_to_update_credits_contract'],
  ])('Given an error, When %s is reported, Then it sends %s with the normalized message', (method, metricName) => {
    const adapter = buildAdapter();

    adapter[method](new Error('boom'));

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/${metricName}`);
    expect(body.value).toBe('true');
    expect(body.message).toBe('boom');
  });

  it.each([
    ['updateSecurityCodeSuccess', 'update_security_code_success'],
    ['updateSecurityCodeGetCardIdSuccess', 'update_security_code_get_card_id_success'],
    ['updateSecurityCodeCardTokenCreated', 'update_security_code_card_token_created'],
    ['updateSecurityCodePseudotokenUpdated', 'update_security_code_pseudotoken_updated'],
    ['registerClickOnPlaceOrderButton', 'super_token_click_on_place_order_button'],
    ['isNotSimplifiedAuth', 'is_not_simplified_auth'],
    ['cannotGetFastPaymentToken', 'cannot_get_fast_payment_token'],
  ])('Given a success step, When %s is reported, Then it sends %s as true with no message', (method, metricName) => {
    const adapter = buildAdapter();

    adapter[method]();

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/${metricName}`);
    expect(body.value).toBe('true');
    expect(body.message).toBe('');
  });

  it('Given a selected Super Token method type, When it is registered, Then the value carries the super_token_ prefix', () => {
    const adapter = buildAdapter();

    adapter.registerSelectPaymentMethod('credit_card');

    const { url, body } = lastFetch();
    expect(url).toBe(`${CORE_MONITOR_URL}/select_payment_method`);
    expect(body.value).toBe('super_token_credit_card');
  });
});
