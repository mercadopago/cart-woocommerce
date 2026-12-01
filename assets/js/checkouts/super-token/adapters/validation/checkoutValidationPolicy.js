/**
 * Shared Classic checkout policy. This source is also handed to the Scripts bundle so
 * Smart Pix uses the card's field rules without loading a card controller or globals.
 */
const MAX_ANCESTOR_DEPTH = 20;
const CAPTCHA_SELECTOR = '[name^="g-recaptcha-response"], '
  + '[name^="h-captcha-response"], [name^="cf-turnstile-response"]';

function isFieldVisible(field, documentRef) {
  const isWcField = field.closest('.form-row')?.id?.endsWith('_field') ?? false;
  let element = field;
  let depth = 0;
  while (element && element !== documentRef.body && depth < MAX_ANCESTOR_DEPTH) {
    const style = documentRef.defaultView.getComputedStyle(element);
    if (style.display === 'none' || style.opacity === '0') return false;
    if (isWcField && style.visibility === 'hidden') return false;
    element = element.parentElement;
    depth += 1;
  }
  return true;
}

function isFieldFilled(field) {
  return field.type === 'checkbox' || field.type === 'radio'
    ? !!field.checked
    : typeof field.value === 'string' && !!field.value.trim();
}

function shouldBlockField(fieldName, documentRef) {
  if (typeof fieldName !== 'string' || !fieldName) return false;
  // Compare names as data, never interpolate a server-returned name into a CSS selector.
  const nodes = Array.from(documentRef.querySelectorAll('[name]'))
    .filter((field) => field.getAttribute('name') === fieldName && isFieldVisible(field, documentRef));
  return nodes.length > 0 && !nodes.some(isFieldFilled);
}

/** The response and live-field decisions are identical for card and Smart Pix. */
function resolveCheckoutValidationResponse(
  response,
  documentRef,
  toErrorMessage = (_error, fallback) => fallback,
) {
  try {
    if (response?.success && response?.data?.valid === true) return { action: 'PROCEED' };
    if (response?.success && response?.data?.valid === false) {
      const { errors } = response.data;
      if (!Array.isArray(errors) || !errors.length) return { action: 'FAIL_OPEN', reason: 'EMPTY_ERRORS' };
      const realErrors = [];
      const rescuedFields = [];
      errors.forEach((error) => {
        if (shouldBlockField(error?.field, documentRef)) realErrors.push(error);
        else rescuedFields.push(typeof error?.field === 'string' ? error.field : 'unknown');
      });
      return realErrors.length
        ? { action: 'BLOCK', errors: realErrors, rescuedFields }
        : { action: 'PROCEED', rescuedFields };
    }
    return {
      action: 'FAIL_OPEN',
      reason: 'UNEXPECTED_RESPONSE',
      detail: toErrorMessage(response?.data?.error, 'UNEXPECTED_RESPONSE'),
    };
  } catch (error) {
    return { action: 'FAIL_OPEN', reason: 'UNEXPECTED_ERROR', detail: toErrorMessage(error, 'UNEXPECTED_ERROR') };
  }
}

function reportToggle(onToggle, action, field) {
  try { onToggle?.(action, field.name); } catch { /* Metrics must never alter CAPTCHA state. */ }
}

/**
 * Omit single-use CAPTCHA responses only while building the pre-validation body.
 * Restore the live fields even if serialization fails; the final WooCommerce submit
 * must still send its original token to the store's CAPTCHA plugin.
 */
function serializeCheckoutPreValidation(form, serialize, onToggle) {
  const fields = Array.from(form.querySelectorAll(CAPTCHA_SELECTOR))
    .filter((field) => !field.disabled);
  try {
    fields.forEach((field) => {
      const input = field;
      input.disabled = true;
      reportToggle(onToggle, 'disabled', field);
    });
    return serialize();
  } finally {
    fields.forEach((field) => {
      const input = field;
      input.disabled = false;
      reportToggle(onToggle, 'enabled', field);
    });
  }
}

/** Keep the old card serializer compatible without stripping tokens from a Pix submit. */
function isLegacyCardPreValidation(form, cardReady) {
  if (cardReady || !form?.matches?.('form.checkout')) return false;
  const selector = 'input[name="payment_method"]:checked, input[name="payment_method"][type="hidden"]';
  const method = form.querySelector(selector) || form.ownerDocument.querySelector(selector);
  return method?.value === 'woo-mercado-pago-custom';
}

/** Native errors own the verdict; address values only classify empty-field telemetry. */
function getBlocksCheckoutValidation(validation, revealErrors, getCustomer) {
  if (!validation.hasValidationErrors()) return { hasErrors: false, emptyFields: [] };
  // `hidden` on a native validation error means an unrevealed message.
  revealErrors();
  const customer = getCustomer();
  const emptyFields = [];
  [['billing', customer?.billingAddress], ['shipping', customer?.shippingAddress]]
    .forEach(([prefix, address]) => {
      Object.entries(address || {}).forEach(([name, value]) => {
        const field = `${prefix}_${name}`;
        if (typeof value === 'string' && !value.trim() && validation.getValidationError(field)) {
          emptyFields.push(field);
        }
      });
    });
  return { hasErrors: true, emptyFields };
}

module.exports = {
  resolveCheckoutValidationResponse,
  serializeCheckoutPreValidation,
  isLegacyCardPreValidation,
  getBlocksCheckoutValidation,
};
