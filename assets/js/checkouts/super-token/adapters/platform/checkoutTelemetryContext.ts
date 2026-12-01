export type CheckoutRow = string;
export type CheckoutAbVariant = 'cho_pro_A' | 'cho_pro_B' | 'not_available';

export interface CheckoutTelemetryContext {
  readonly checkout_row: CheckoutRow;
  readonly ab_variant: CheckoutAbVariant;
}

let current: CheckoutTelemetryContext = Object.freeze({
  checkout_row: 'chocustom',
  ab_variant: 'not_available',
});

export function getCheckoutTelemetryContext(): CheckoutTelemetryContext {
  return current;
}

/** The controller supplies a confirmed assignment, never a cookie or authorization data. */
export function setCheckoutTelemetryContext(input: {
  checkout_row?: CheckoutRow;
  ab_variant?: unknown;
}): void {
  const row = input?.checkout_row;
  const variant = input?.ab_variant;
  current = Object.freeze({
    checkout_row: row ?? current.checkout_row,
    ab_variant: variant === 'cho_pro_A' || variant === 'cho_pro_B' || variant === 'not_available'
      ? variant : current.ab_variant,
  });
}

/** Capture before an asynchronous operation so a later row switch cannot relabel it. */
export function captureTelemetryMetrics<T>(metrics: T, context?: CheckoutTelemetryContext): T {
  const source = metrics as T & { captureTelemetry?: (context?: CheckoutTelemetryContext) => T };
  return typeof source?.captureTelemetry === 'function' ? source.captureTelemetry(context) : metrics;
}
