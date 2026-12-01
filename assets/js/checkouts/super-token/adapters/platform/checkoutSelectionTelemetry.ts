import type { CheckoutRow } from './checkoutTelemetryContext';

export interface CheckoutSelectionTelemetry {
  readonly checkout_row: CheckoutRow;
  readonly payment_method_element_id: string;
}

/** Resolve the displayed option's owner, independently of the experiment cookie. */
export function checkoutRowFromElement(element: Element | null | undefined): CheckoutRow {
  return element?.closest('.mp-fp-cho-pro-host') ? 'chopro' : 'chocustom';
}

/** Capture before selection work can move the list or await the SDK. */
export function captureSelectionTelemetry(element: HTMLElement): CheckoutSelectionTelemetry {
  return Object.freeze({
    checkout_row: checkoutRowFromElement(element),
    payment_method_element_id: element.id,
  });
}
