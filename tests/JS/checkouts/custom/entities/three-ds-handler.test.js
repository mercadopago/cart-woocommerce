const { resolveAlias } = require('../../../helpers/path-resolver');
const { loadFile } = require('../../../helpers/load-file');
const { readFileSync } = require('fs');
const { runInNewContext } = require('vm');

require('assets/js/checkouts/custom/entities/three-ds-handler.js');

const threeDsHandlerPath = resolveAlias('assets/js/checkouts/custom/entities/three-ds-handler.js');
const jQuery = runInNewContext(
  readFileSync(require.resolve('../../../admin/fixtures/jquery-3.7.1.min.js'), 'utf8') + '\nwindow.jQuery;',
  { window, get jQuery() { return window.jQuery; } },
).noConflict(true);

describe('MPThreeDSHandler', () => {
  let MPThreeDSHandler;
  let handler;

  beforeAll(() => {
    global.wc_mercadopago_custom_checkout_params = {};
    MPThreeDSHandler = loadFile(threeDsHandlerPath, 'MPThreeDSHandler', global);
  });

  beforeEach(() => {
    jest.clearAllMocks();
    handler = new MPThreeDSHandler();
  });

  afterEach(() => {
    global.sendMetric = jest.fn();
  });

  describe('sendMetric()', () => {
    test('Given window.sendMetric is available, When sendMetric() is called, Then it forwards the arguments to the global Datadog beacon', () => {
      const beacon = jest.fn();
      window.sendMetric = beacon;

      handler.sendMetric('MP_THREE_DS_SUCCESS', '3DS iframe Closed', 'mp_custom_checkout_security_fields_client');

      expect(beacon).toHaveBeenCalledTimes(1);
      expect(beacon).toHaveBeenCalledWith('MP_THREE_DS_SUCCESS', '3DS iframe Closed', 'mp_custom_checkout_security_fields_client');
    });

    test('Given window.sendMetric is undefined, When sendMetric() is called, Then it does not throw', () => {
      window.sendMetric = undefined;

      expect(() => {
        handler.sendMetric('TEST_ACTION', 'Test label', 'test_target');
      }).not.toThrow();
    });
  });
});


describe.each(['source', 'minified'])('Payments 3DS regression (%s)', (variant) => {
  let pendingRequests;
  let handler;
  let completed;
  let originalParams;
  let originalFormId;
  let originalMetric;
  let clearInputs;
  let messageListener;
  const message = 'Synthetic payment verification error';

  beforeAll(() => {
    jQuery.ajaxTransport('+*', (options) => ({
      send: (headers, complete) => pendingRequests.push({ options, complete }),
      abort: () => {},
    }));
  });

  beforeEach(() => {
    pendingRequests = [];
    messageListener = undefined;
    originalParams = window.wc_mercadopago_custom_checkout_params;
    originalFormId = window.mpFormId;
    originalMetric = window.sendMetric;
    window.sendMetric = jest.fn();
    window.wc_mercadopago_custom_checkout_params = { error_messages: { default: message }, threeDsText: {} };
    completed = jest.fn();
    window.addEventListener('completed_3ds', completed);
    clearInputs = jest.fn();
    jest.spyOn(window, 'scrollTo').mockImplementation(() => {});
    const path = variant === 'source' ? threeDsHandlerPath
      : resolveAlias('assets/js/checkouts/custom/entities/three-ds-handler.min.js');
    const Handler = loadFile(path, 'MPThreeDSHandler', {
      jQuery,
      CheckoutPage: { clearInputs },
      wc_mercadopago_custom_checkout_params: window.wc_mercadopago_custom_checkout_params,
      woocommerce_params: { wc_ajax_url: '/?wc-ajax=%%endpoint%%' },
    });
    handler = new Handler();
  });

  afterEach(() => {
    window.removeEventListener('completed_3ds', completed);
    if (messageListener) window.removeEventListener('message', messageListener);
    window.wc_mercadopago_custom_checkout_params = originalParams;
    window.mpFormId = originalFormId;
    window.sendMetric = originalMetric;
    window.history.replaceState({}, '', '/');
    document.body.replaceChildren();
    jest.restoreAllMocks();
  });

  function mount(mode) {
    window.mpFormId = mode === 'blocks' ? 'blocks_checkout_form' : mode;
    const form = document.createElement('form');
    if (mode === 'order-pay') form.id = 'order_review';
    else form.name = 'checkout';
    document.body.replaceChildren(form);
  }

  function respond(status, body, requestIndex = 0) {
    expect(pendingRequests).toHaveLength(requestIndex + 1);
    pendingRequests[requestIndex].complete(status, status ? 'Synthetic response' : 'error',
      { text: JSON.stringify(body) }, 'Content-Type: application/json\r\n');
  }

  const journeys = ['classic', 'blocks', 'order-pay'].flatMap((mode) =>
    [false, true].map((declined) => [mode, declined]));

  it.each(journeys)('%s Payments challenge completes with declined=%s', (mode, declined) => {
    mount(mode);
    const method = document.createElement('input');
    method.id = 'paymentMethodId';
    method.value = 'master';
    document.body.append(method);
    const submit = jest.fn();
    const nativeWindow = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'contentWindow').get;
    jest.spyOn(HTMLIFrameElement.prototype, 'contentWindow', 'get').mockImplementation(function () {
      const frame = nativeWindow.call(this);
      if (frame?.HTMLFormElement) frame.HTMLFormElement.prototype.submit = submit;
      return frame;
    });
    const listen = jest.spyOn(window, 'addEventListener');
    handler.set3dsStatusValidationListener();
    messageListener = listen.mock.calls.find(([event]) => event === 'message')[1];
    handler.load3DSFlow('5678');
    expect(pendingRequests[0].options.url).toContain('mp_get_3ds_from_session');
    const session = { '3ds_url': 'https://acs.example.test/challenge', '3ds_creq': 'synthetic-creq' };
    respond(200, { success: true, data: { result: 'success', data: session } });

    const iframe = document.getElementById('mp-3ds-frame');
    expect(iframe).not.toBeNull();
    expect(iframe.querySelector('form').method).toBe('post');
    expect(iframe.querySelector('form').action).toBe(session['3ds_url']);
    expect(iframe.querySelector('[name="creq"]').value).toBe('synthetic-creq');
    expect(submit).toHaveBeenCalledTimes(1);
    iframe.dispatchEvent(new Event('load'));
    expect(document.getElementById('mp-loading-container-3ds')).toBeNull();
    expect(pendingRequests).toHaveLength(1);
    window.dispatchEvent(new MessageEvent('message', { data: { status: 'COMPLETE' } }));
    expect(document.getElementById('mp-loading-container-3ds')).not.toBeNull();
    expect(pendingRequests).toHaveLength(2);
    expect(pendingRequests[1].options.url).toContain('mp_redirect_after_3ds_challenge');
    expect(pendingRequests[1].options.data).toBeUndefined();
    respond(200, declined
      ? { success: false, data: { data: { error: 'Synthetic decline' } } }
      : { success: true, data: { redirect: '#received' } }, 1);
    expect(completed).toHaveBeenCalledTimes(1);
    expect(completed.mock.calls[0][0].detail.error).toBe(declined ? 'Synthetic decline' : false);
    expect(document.getElementById('mp-3ds-modal-container')).toBeNull();
    expect(clearInputs).toHaveBeenCalledTimes(1);
    expect(window.location.hash).toBe(declined ? '' : '#received');
    expect(pendingRequests).toHaveLength(2);
  });
});
