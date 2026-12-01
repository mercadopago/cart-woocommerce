/** @jest-environment-options {"url":"https://example.com/checkout"} */
const vm = require('vm');
const fs = require('fs');
const { resolveAlias } = require('../../helpers/path-resolver');

const superTokenLoaderPath = resolveAlias('assets/js/checkouts/super-token-loader.js');

const CSS_ID = 'wc_mercadopago_supertoken_bundle_css';
const JS_ID = 'wc_mercadopago_supertoken_bundle_js';
const BUNDLE_BASE_URL = 'https://http2.mlstatic.com/storage/v1/mercadopago/woocommerce/scripts/v1';
const MONITOR_URL = 'https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/big';

function runLoaderScript(options = {}) {
  const {
    scriptsParams,
    bundleParams,
    sendBeacon,
    disableBeacon,
    disableFetch,
    location,
    fetchImplementation,
    loaderPath = superTokenLoaderPath,
    windowProps = {},
  } = options;
  const fileContent = fs.readFileSync(loaderPath, 'utf8');

  const beaconSpy = sendBeacon || jest.fn();
  const fetchSpy = fetchImplementation || jest.fn();

  const context = {
    window: {
      location: location || {
        href: 'https://example.com/checkout',
        origin: 'https://example.com',
        pathname: '/checkout',
      },
      ...windowProps,
    },
    document: global.document,
    navigator: disableBeacon ? {} : { sendBeacon: beaconSpy },
    console: global.console,
    JSON: global.JSON,
    Object: global.Object,
    Error: global.Error,
    setTimeout: global.setTimeout,
    clearTimeout: global.clearTimeout,
  };

  if (!disableFetch) {
    context.fetch = fetchSpy;
  }
  if (scriptsParams !== undefined) {
    context.wc_mercadopago_woocommerce_scripts_params = scriptsParams;
  }
  if (bundleParams !== undefined) {
    context.wc_mercadopago_supertoken_params = bundleParams;
  }

  new vm.Script(fileContent, { filename: loaderPath }).runInNewContext(context);

  return { beaconSpy, fetchSpy };
}

/** Returns parsed payload of the Nth call to a given metric */
function getMetricPayload(beaconSpy, metricName, index = 0) {
  const calls = beaconSpy.mock.calls.filter(([url]) => url.endsWith('/' + metricName));
  return calls[index] ? JSON.parse(calls[index][1]) : null;
}

describe('super-token-loader', () => {
  beforeEach(() => {
    document.head.innerHTML = '';
    document.body.innerHTML = '';
  });

  afterEach(() => {
    jest.restoreAllMocks();
  });

  describe('Smart Pix uses the card asset loader', () => {
    test.each([
      [false, 'production', 'v1'],
      [true, 'homologation', 'homol'],
      [false, 'https://attacker.example', 'v1'],
    ])('loads Pix independently with cards=%s in %s', (cards, environment, namespace) => {
      const options = { bundleParams: { environment, load_super_token: cards ? 'enabled' : 'disabled', load_smart_pix: 'enabled' } };
      const baseUrl = `https://http2.mlstatic.com/storage/${namespace}/mercadopago/woocommerce/scripts/smart-pix/v1`;
      runLoaderScript(options);
      const css = document.getElementById('wc_mercadopago_smart_pix-css');
      const js = document.getElementById('wc_mercadopago_smart_pix-js');
      expect(css.href).toBe(`${baseUrl}/smart-pix.bundle.min.css`);
      expect(css.rel).toBe('stylesheet');
      expect(css.media).toBe('all');
      expect(css.crossOrigin).toBe('anonymous');
      // No CSS event has fired: JavaScript is already inserted, exactly as for cards.
      expect(js.src).toBe(`${baseUrl}/smart-pix.bundle.min.js`);
      expect(js.defer).toBe(true);
      expect(Boolean(document.getElementById(JS_ID))).toBe(cards);
      expect(Boolean(document.getElementById(CSS_ID))).toBe(cards);
      runLoaderScript(options);
      expect(document.querySelectorAll('#wc_mercadopago_smart_pix-css')).toHaveLength(1);
      expect(document.querySelectorAll('#wc_mercadopago_smart_pix-js')).toHaveLength(1);
    });

    test('preserves installed WordPress tags and requires explicit Pix enablement', () => {
      runLoaderScript();
      expect(document.getElementById('wc_mercadopago_smart_pix-js')).toBeNull();
      const original = document.createElement('link');
      original.id = 'wc_mercadopago_smart_pix-css';
      original.href = 'https://http2.mlstatic.com/storage/v1/mercadopago/woocommerce/scripts/smart-pix/v1/smart-pix.bundle.min.css?ver=v1';
      document.head.appendChild(original);
      runLoaderScript({ bundleParams: { load_super_token: 'disabled', load_smart_pix: 'enabled' } });
      expect(document.getElementById(original.id)).toBe(original);
      expect(original.href).toContain('?ver=v1');
    });

    test.each(['css', 'js'])('reports %s load and error with the same per-resource payload', (kind) => {
      const { beaconSpy } = runLoaderScript({
        bundleParams: { load_super_token: 'disabled', load_smart_pix: 'enabled' },
      });
      const element = document.getElementById(`wc_mercadopago_smart_pix-${kind}`);
      element.onerror();
      expect(getMetricPayload(beaconSpy, `load_smart_pix_bundle_${kind}`).value).toBe('false');
      element.onload();
      expect(getMetricPayload(beaconSpy, `load_smart_pix_bundle_${kind}`, 1).value).toBe('true');
      expect(document.getElementById(JS_ID)).toBeNull();
    });
  });

  describe.each([
    ['source', superTokenLoaderPath],
    ['minified', resolveAlias('assets/js/checkouts/super-token-loader.min.js')],
  ])('Smart Pix metric URLs (%s)', (_asset, loaderPath) => {
    test.each([
      ['standard Order Pay', '/checkout/order-pay/42/', '/checkout/order-pay/', '/checkout/order-pay/', false],
      ['custom Order Pay with cards', '/loja/pagamento/pagar-pedido/42', '/loja/pagamento/pagar-pedido', '/loja/pagamento/pagar-pedido', true],
      ['plain permalinks', '/index.php', '/index.php', '/index.php', false],
      ['default endpoint without localized path', '/checkout/order-pay/42', undefined, '/checkout/order-pay/', false],
      ['Classic', '/checkout/', undefined, '/checkout/', false],
      ['Blocks', '/loja/checkout-blocos/', undefined, '/loja/checkout-blocos/', false],
      ['invalid localized path', '/loja/pagamento/pagar-pedido/42/', '/loja/pagar-pedido/?value=fixture', '/', false],
    ])('reports a minimized Pix URL in %s', (_page, pathname, metricPagePath, expectedPath, loadCards) => {
      const origin = 'https://example.com';
      const options = {
        loaderPath,
        location: new URL(`${origin}${pathname}?key=fixture#payment`),
        bundleParams: {
          load_super_token: loadCards ? 'enabled' : 'disabled',
          load_smart_pix: 'enabled',
          smart_pix_metric_page_path: metricPagePath,
        },
      };
      const expectedUrl = origin + expectedPath;
      const localizedParams = { ...options.bundleParams };
      const { beaconSpy } = runLoaderScript({ ...options, bundleParams: localizedParams });
      // An asynchronous asset callback still uses the server-selected path from startup.
      if (loadCards) delete localizedParams.smart_pix_metric_page_path;

      for (const kind of ['css', 'js']) {
        const element = document.getElementById(`wc_mercadopago_smart_pix-${kind}`);
        element.onload();
        element.onerror();
        const metricName = `load_smart_pix_bundle_${kind}`;
        expect(getMetricPayload(beaconSpy, metricName)).toMatchObject({
          value: 'true', platform: { url: expectedUrl },
        });
        expect(getMetricPayload(beaconSpy, metricName, 1)).toMatchObject({
          value: 'false', platform: { url: expectedUrl },
        });
      }

      if (loadCards) {
        document.getElementById(CSS_ID).onload();
        document.getElementById(JS_ID).onerror();
        expect(getMetricPayload(beaconSpy, 'load_super_token_bundle_css').platform.url).toBe(origin + pathname);
        expect(getMetricPayload(beaconSpy, 'load_super_token_bundle_js').platform.url).toBe(origin + pathname);
      }

      document.head.replaceChildren();
      const appendChild = document.head.appendChild.bind(document.head);
      jest.spyOn(document.head, 'appendChild').mockImplementation((element) => {
        if (element.id === 'wc_mercadopago_smart_pix-js') throw new Error('DOM insertion failed');
        return appendChild(element);
      });
      const { beaconSpy: failedInsertion } = runLoaderScript(options);
      expect(getMetricPayload(failedInsertion, 'load_smart_pix_bundle')).toMatchObject({
        value: 'false', platform: { url: expectedUrl },
      });
    });
  });

  describe('asset injection', () => {
    test.each([
      ['homologation', 'homol'],
      ['production', 'v1'],
      ['https://attacker.example', 'v1'],
    ])('uses only the fixed namespace for environment %s', (environment, namespace) => {
      runLoaderScript({ bundleParams: { environment } });
      expect(document.getElementById(JS_ID).src).toBe(
        `https://http2.mlstatic.com/storage/${namespace}/mercadopago/woocommerce/scripts/v1/super-token.bundle.min.js`,
      );
    });

    test('Given the loader runs, When it loads the bundle, Then CSS and JS point to the canonical v1 production folder', () => {
      runLoaderScript();

      const cssTag = document.getElementById(CSS_ID);
      const jsTag = document.getElementById(JS_ID);

      expect(cssTag).not.toBeNull();
      expect(cssTag.tagName).toBe('LINK');
      expect(cssTag.getAttribute('href')).toBe(`${BUNDLE_BASE_URL}/super-token.bundle.min.css`);

      expect(jsTag).not.toBeNull();
      expect(jsTag.tagName).toBe('SCRIPT');
      expect(jsTag.getAttribute('src')).toBe(`${BUNDLE_BASE_URL}/super-token.bundle.min.js`);
      expect(jsTag.defer).toBe(true);
    });

    test('Given the loader runs twice, When the ids already exist, Then the assets are not duplicated', () => {
      runLoaderScript();
      runLoaderScript();

      expect(document.querySelectorAll(`#${CSS_ID}`)).toHaveLength(1);
      expect(document.querySelectorAll(`#${JS_ID}`)).toHaveLength(1);
    });
  });

  test.each(['v2', 'v2.1', 'fetch_failed'])('loads the canonical v1 production folder with old cookie %s', (cookie) => {
    document.cookie = `mp_st_variant=${cookie};path=/`;
    const { fetchSpy } = runLoaderScript();
    expect(document.getElementById(JS_ID).src).toBe(`${BUNDLE_BASE_URL}/super-token.bundle.min.js`);
    expect(fetchSpy).not.toHaveBeenCalled();
    expect(document.cookie).not.toContain('mp_st_variant=');
    document.cookie = 'mp_st_variant=;max-age=0;path=/';
  });

  test.each(['cho_pro_A', 'cho_pro_B'])('keeps the %s arm of the Checkout Pro Fast Payments test', (cookie) => {
    document.cookie = `mp_st_variant=${cookie};path=/`;
    runLoaderScript();
    expect(document.cookie).toContain(`mp_st_variant=${cookie}`);
    document.cookie = 'mp_st_variant=;max-age=0;path=/';
  });

  test.each(['v2.10', 'xv2', 'fetch_failed_x'])('keeps a value that only looks like an old arm (%s)', (cookie) => {
    document.cookie = `mp_st_variant=${cookie};path=/`;
    runLoaderScript();
    expect(document.cookie).toContain(`mp_st_variant=${cookie}`);
    document.cookie = 'mp_st_variant=;max-age=0;path=/';
  });

  test('cookie restrictions do not prevent JS and CSS loading', () => {
    const cookieWrite = jest.spyOn(document, 'cookie', 'set').mockImplementation(() => {
      throw new Error('Cookie access blocked');
    });
    try {
      expect(() => runLoaderScript()).not.toThrow();
      expect(document.getElementById(CSS_ID)).not.toBeNull();
      expect(document.getElementById(JS_ID)).not.toBeNull();
    } finally {
      cookieWrite.mockRestore();
    }
  });

  test('reports the original DOM insertion error', () => {
    jest.spyOn(document.head, 'appendChild').mockImplementationOnce(() => {
      throw new Error('DOM insertion failed');
    });
    const { beaconSpy } = runLoaderScript();
    expect(getMetricPayload(beaconSpy, 'load_super_token_bundle').message).toBe('DOM insertion failed');
  });

  describe('load metrics', () => {
    test('Given the JS asset fails to load, When onerror fires, Then a failure metric is sent with the full payload', () => {
      const { beaconSpy } = runLoaderScript({
        scriptsParams: { plugin_version: '1.2.3', theme: 'storefront', platform_version: '9.0.0', site_id: 'MLA', cust_id: '123' },
      });

      document.getElementById(JS_ID).onerror();

      const payload = getMetricPayload(beaconSpy, 'load_super_token_bundle_js');
      expect(payload).toMatchObject({
        value: 'false',
        message: 'Unable to load super token bundle js on page',
        plugin_version: '1.2.3',
        platform: { name: 'woocommerce', uri: 'storefront', version: '9.0.0', url: 'https://example.com/checkout' },
        details: { site_id: 'MLA', environment: 'prod', cust_id: '123' },
      });
    });

    test('Given the loader runs in homologation, When an asset metric is sent, Then the metric identifies homologation', () => {
      const { beaconSpy } = runLoaderScript({ bundleParams: { environment: 'homologation' } });

      document.getElementById(JS_ID).onload();

      const payload = getMetricPayload(beaconSpy, 'load_super_token_bundle_js');
      expect(payload.details.environment).toBe('homol');
    });

    test('Given the bundle loads in homologation, When metrics are sent, Then all go to the monitor with the homologation environment', () => {
      const { beaconSpy } = runLoaderScript({ bundleParams: { environment: 'homologation' } });

      document.getElementById(JS_ID).onload();
      document.getElementById(CSS_ID).onload();

      expect(getMetricPayload(beaconSpy, 'load_super_token_bundle_js').details.environment).toBe('homol');
      expect(beaconSpy.mock.calls.every(([url]) => url.startsWith(MONITOR_URL))).toBe(true);
    });

    test('Given the CSS asset loads, When onload fires and params are missing, Then a success metric is sent with safe fallbacks', () => {
      const { beaconSpy } = runLoaderScript();

      document.getElementById(CSS_ID).onload();

      const payload = getMetricPayload(beaconSpy, 'load_super_token_bundle_css');
      expect(payload.value).toBe('true');
      expect(payload.plugin_version).toBe('');
      expect(payload.platform.uri).toBe('');
      expect(payload.details.site_id).toBe('');
    });

    test('Given an Order Pay URL contains a key, When a metric is emitted, Then query and fragment are excluded', () => {
      const { beaconSpy } = runLoaderScript({
        location: {
          href: 'https://example.com/checkout/order-pay/42/?key=wc_order_secret#payment',
          origin: 'https://example.com',
          pathname: '/checkout/order-pay/42/',
        },
      });

      document.getElementById(CSS_ID).onload();

      const payload = getMetricPayload(beaconSpy, 'load_super_token_bundle_css');
      expect(payload.platform.url).toBe('https://example.com/checkout/order-pay/42/');
      expect(payload.platform.url).not.toContain('wc_order_secret');
    });

    test('Given sendBeacon is unavailable, When a metric is emitted, Then the loader falls back to fetch (keepalive POST)', () => {
      const { beaconSpy, fetchSpy } = runLoaderScript({
        disableBeacon: true,
        scriptsParams: { plugin_version: '2.0.0', theme: 'flavor', platform_version: '10.0.0', site_id: 'MLB', cust_id: '456' },
      });

      document.getElementById(JS_ID).onerror();

      expect(beaconSpy).not.toHaveBeenCalled();
      const errorCall = fetchSpy.mock.calls.find(([url]) => url.endsWith('/load_super_token_bundle_js'));
      expect(errorCall).toBeDefined();
      const [url, opts] = errorCall;
      expect(url).toBe(`${MONITOR_URL}/load_super_token_bundle_js`);
      expect(opts.method).toBe('POST');
      expect(opts.keepalive).toBe(true);
      expect(JSON.parse(opts.body).value).toBe('false');
    });

    test('Given neither sendBeacon nor fetch is available, When a metric is emitted, Then the loader does not throw', () => {
      expect(() => {
        runLoaderScript({ disableBeacon: true, disableFetch: true });
        document.getElementById(CSS_ID)?.onerror?.();
      }).not.toThrow();
    });
  });
});
