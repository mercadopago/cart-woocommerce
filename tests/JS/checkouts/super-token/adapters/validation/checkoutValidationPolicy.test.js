const {
  resolveCheckoutValidationResponse,
  serializeCheckoutPreValidation,
  isLegacyCardPreValidation,
} = require('@super-token/adapters/validation/checkoutValidationPolicy');
const { resolveCheckoutValidation } = require('@super-token/adapters/validation/checkoutValidationResolver');

afterEach(() => { document.body.innerHTML = ''; });

describe('shared checkout policy', () => {
  it.each([
    ['<input name="billing_city" value="">', 'BLOCK'],
    ['<input name="billing_city" value="filled">', 'PROCEED'],
    ['<div style="display:none"><input name="billing_city"></div>', 'PROCEED'],
    ['<textarea name="billing_city"></textarea>', 'BLOCK'],
    ['<input name="billing_city" type="checkbox" value="1">', 'BLOCK'],
    ['<input name="billing_city" type="radio"><input name="billing_city" type="radio" checked>', 'PROCEED'],
    ['', 'PROCEED'],
  ])('uses the same live-field decision as the card for %s', (html, action) => {
    document.body.innerHTML = `<input id="mp_checkout_type" value="super_token">${html}`;
    const response = { success: true, data: { valid: false, errors: [{ field: 'billing_city', message: 'Required' }] } };
    const { rescuedFields, ...shared } = resolveCheckoutValidationResponse(response, document);
    expect(shared.action).toBe(action);
    expect(shared).toEqual(resolveCheckoutValidation(response));
  });

  it('treats returned names as data instead of selectors and keeps technical errors separate', () => {
    document.body.innerHTML = '<input name="billing_city">';
    const response = { success: true, data: { valid: false, errors: [{ field: '"], input[name="billing_city' }] } };
    expect(resolveCheckoutValidationResponse(response, document).action).toBe('PROCEED');
    expect(resolveCheckoutValidationResponse({ success: false, data: { error: 'private value' } }, document))
      .toEqual({ action: 'FAIL_OPEN', reason: 'UNEXPECTED_RESPONSE', detail: 'UNEXPECTED_RESPONSE' });
    expect(resolveCheckoutValidationResponse({ success: true, data: { valid: false, errors: [] } }, document))
      .toEqual({ action: 'FAIL_OPEN', reason: 'EMPTY_ERRORS' });
  });
});

describe('single-use CAPTCHA preservation', () => {
  const serialize = (form) => new URLSearchParams(new FormData(form)).toString();
  it.each(['g-recaptcha-response', 'h-captcha-response', 'cf-turnstile-response'])
  ('omits %s only from the pre-validation body, without any card instance', (name) => {
    document.body.innerHTML = `<form class="checkout"><input name="${name}" value="captcha-fixture"><input name="woocommerce-process-checkout-nonce" value="nonce-fixture"></form>`;
    const form = document.querySelector('form');
    const body = serializeCheckoutPreValidation(form, () => serialize(form));
    expect(new URLSearchParams(body).has(name)).toBe(false);
    expect(new URLSearchParams(body).get('woocommerce-process-checkout-nonce')).toBe('nonce-fixture');
    expect(form.elements[name].disabled).toBe(false);
    expect(new URLSearchParams(serialize(form)).get(name)).toBe('captcha-fixture');
  });

  it('restores enabled fields on serializer/telemetry failures and preserves pre-disabled fields', () => {
    document.body.innerHTML = '<form><input name="g-recaptcha-response"><input name="h-captcha-response" disabled></form>';
    const form = document.querySelector('form');
    expect(() => serializeCheckoutPreValidation(form, () => { throw new Error('serialize'); }, () => { throw new Error('metric'); }))
      .toThrow('serialize');
    expect(form.elements['g-recaptcha-response'].disabled).toBe(false);
    expect(form.elements['h-captcha-response'].disabled).toBe(true);
  });

  it('never applies the legacy card wrapper to Pix, conventional Pix or Order Pay', () => {
    document.body.innerHTML = '<form class="checkout"><input name="payment_method" type="radio" value="woo-mercado-pago-custom" checked></form>';
    const form = document.querySelector('form');
    expect(isLegacyCardPreValidation(form, false)).toBe(true);
    expect(isLegacyCardPreValidation(form, true)).toBe(false);
    form.elements.payment_method.value = 'woo-mercado-pago-pix';
    expect(isLegacyCardPreValidation(form, false)).toBe(false);
    form.className = '';
    form.id = 'order_review';
    form.elements.payment_method.value = 'woo-mercado-pago-custom';
    expect(isLegacyCardPreValidation(form, false)).toBe(false);
  });
});
