import type { CheckoutValidationVerdict } from './checkoutValidationResolver';

export function resolveCheckoutValidationResponse(
  response: unknown,
  documentRef: Document,
  toErrorMessage?: (error: unknown, fallback: string) => string,
): CheckoutValidationVerdict & { rescuedFields?: string[] };

export function serializeCheckoutPreValidation(
  form: HTMLFormElement,
  serialize: () => string,
  onToggle?: (action: string, fieldName: string) => void,
): string;

export function isLegacyCardPreValidation(form: HTMLFormElement | undefined, cardReady: boolean | undefined): boolean;

export function getBlocksCheckoutValidation(
  validation: { hasValidationErrors(): boolean; getValidationError(id: string): unknown },
  revealErrors: () => void,
  getCustomer: () => {
    billingAddress?: Record<string, unknown>;
    shippingAddress?: Record<string, unknown>;
  },
): { hasErrors: boolean; emptyFields: string[] };
