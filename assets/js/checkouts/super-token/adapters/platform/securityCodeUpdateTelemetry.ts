import { isClassicCheckoutByRegistry } from '@super-token/adapters/legacy/globalBridge';
import type { SubmittingCheckout } from '@super-token/useCases/FinalizeSuperTokenPayment';

export type SecurityCodeUpdateStage = 'get_card_id' | 'create_card_token' | 'update_pseudotoken';
type FailureReason = 'number_expiration_cvv_empty' | 'cardholder_name_required_221' | 'other_error';
type CheckoutLayout = SubmittingCheckout | 'order_pay' | 'unknown';

export interface ValidatedSecurityCodeField {
  host: HTMLElement;
  iframe: HTMLIFrameElement | null;
  conventionalIframe: HTMLIFrameElement | null;
}

export interface SecurityCodeUpdateObservation {
  cvv: 'valid' | 'unobserved';
  secureField: 'same' | 'changed' | 'missing' | 'unknown';
  cardForm: 'appeared' | 'replaced' | 'unchanged' | 'missing' | 'unknown';
}

export interface SecurityCodeUpdateAttempt {
  layout: CheckoutLayout;
  stage: SecurityCodeUpdateStage;
  cardId: 'not_checked' | 'present' | 'missing';
  reason: FailureReason | 'none';
  observation: SecurityCodeUpdateObservation;
}

const METRIC_NAME = 'super_token_cvv_update_attempt';
const UNKNOWN_OBSERVATION: SecurityCodeUpdateObservation = Object.freeze({
  cvv: 'unobserved',
  secureField: 'unknown',
  cardForm: 'unknown',
});

function conventionalCardNumberIframe(): HTMLIFrameElement | null {
  const iframe = document.getElementById('form-checkout__cardNumber-container')?.querySelector('iframe');
  return iframe?.isConnected ? iframe : null;
}

export function rememberValidatedSecurityCode(host: HTMLElement): ValidatedSecurityCodeField | undefined {
  try {
    return { host, iframe: host.querySelector('iframe'), conventionalIframe: conventionalCardNumberIframe() };
  } catch {
    return undefined;
  }
}

function conventionalFormChange(
  before: HTMLIFrameElement | null,
  current: HTMLIFrameElement | null,
): SecurityCodeUpdateObservation['cardForm'] {
  if (!current) return 'missing';
  if (!before) return 'appeared';
  return before === current ? 'unchanged' : 'replaced';
}

export function observeSecurityCodeUpdate(
  hostId: string | undefined,
  validated: ValidatedSecurityCodeField | undefined,
): SecurityCodeUpdateObservation {
  if (hostId === undefined) return UNKNOWN_OBSERVATION;
  try {
    const host = document.getElementById(hostId);
    const iframe = host?.querySelector('iframe');
    const secureField = !iframe ? 'missing'
      : !validated ? 'unknown'
        : validated.host === host && validated.iframe === iframe ? 'same' : 'changed';
    return {
      cvv: validated ? 'valid' : 'unobserved',
      secureField,
      cardForm: validated
        ? conventionalFormChange(validated.conventionalIframe, conventionalCardNumberIframe())
        : 'unknown',
    };
  } catch {
    return UNKNOWN_OBSERVATION;
  }
}

export function securityCodeCheckoutLayout(submittedFrom?: SubmittingCheckout): CheckoutLayout {
  try {
    if (document.body?.classList.contains('woocommerce-order-pay') || document.querySelector('form#order_review')) {
      return 'order_pay';
    }
    // Hybrid checkouts can fill the Blocks registry during a Classic submit.
    if (submittedFrom) return submittedFrom;
    return isClassicCheckoutByRegistry() ? 'classic' : 'blocks';
  } catch {
    return 'unknown';
  }
}

export function classifySecurityCodeUpdateError(stage: SecurityCodeUpdateStage, error: unknown): FailureReason {
  if (stage !== 'create_card_token') return 'other_error';
  try {
    const items = (Array.isArray(error) ? error : [error]) as Array<{
      code?: unknown;
      field?: unknown;
      details?: { reason?: unknown };
    } | null | undefined>;
    if (items.some(item => item?.code === '221' || item?.code === 221)) {
      return 'cardholder_name_required_221';
    }
    const emptyFields = new Set(
      items.filter(item => item?.details?.reason === 'empty_value').map(item => item?.field),
    );
    const expirationEmpty = ['expirationDate', 'expirationMonth', 'expirationYear'].some(field => emptyFields.has(field));
    if (emptyFields.has('cardNumber') && emptyFields.has('securityCode') && expirationEmpty) {
      return 'number_expiration_cvv_empty';
    }
  } catch {
    // Some SDK rejections have getters or other shapes outside the validation contract.
  }
  return 'other_error';
}

export function reportSecurityCodeUpdateAttempt(
  metrics: { sendMetric(name: string, value: string, message: string): void } | undefined,
  attempt: SecurityCodeUpdateAttempt,
): void {
  try {
    const { layout, stage, reason, cardId, observation } = attempt;
    const message = [layout, stage, reason, cardId, observation.cvv, observation.secureField, observation.cardForm].join('__');
    metrics?.sendMetric(METRIC_NAME, reason === 'none' ? 'success' : 'failure', message);
  } catch {
    // Diagnostics run independently of the checkout result.
  }
}
