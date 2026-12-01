/**
 * Shared DOM helpers for the installments `<select>` of card and consumer-credits rows: the id
 * conventions and the error-state / selected / shared-field operations. All checkout-DOM only (no
 * globals). Ported from the legacy `setInstallmentsErrorState` (payment-methods.js:1681-1698),
 * `installmentsWasSelected` (1675-1678) and the `#cardInstallments` mirroring in the change handler.
 */
import type { PaymentMethod } from '@super-token/types/external-globals';
import { paymentMethodIdentifier } from '@super-token/core/checkoutSession/PaymentMethodClassifier';
import { SHARED_STYLES } from './styles';

const CARD_INSTALLMENTS_FIELD_ID = 'cardInstallments';
const WRITE_SOURCE_ATTRIBUTE = 'data-mp-installments-source';
const NO_INSTALLMENTS_SOURCE = 'none';
// Methods without an installments select (debit, prepaid, account money) post the template's default.
const NO_INSTALLMENTS_VALUE = '1';

/** What last wrote `#cardInstallments`: the row mount, the select `change`, or the saved-method selection. */
export type CardInstallmentsWriteSource = 'mount' | 'change' | 'selection';

export function installmentsSelectId(paymentMethod: PaymentMethod): string {
  return `mp-super-token-installments-select-${paymentMethodIdentifier(paymentMethod)}`;
}

export function installmentsErrorHelperId(paymentMethod: PaymentMethod): string {
  return `mp-super-token-installments-error-${paymentMethodIdentifier(paymentMethod)}`;
}

export function taxInfoElementId(paymentMethod: PaymentMethod): string {
  return `mp-super-token-installments-tax-info-${paymentMethodIdentifier(paymentMethod)}`;
}

export function findInstallmentsSelect(row: HTMLElement, paymentMethod: PaymentMethod): HTMLSelectElement | null {
  return row.querySelector<HTMLSelectElement>(`#${CSS.escape(installmentsSelectId(paymentMethod))}`);
}

export function setInstallmentsErrorState(paymentMethod: PaymentMethod, hasError: boolean): void {
  const selectId = installmentsSelectId(paymentMethod);
  const select = document.getElementById(selectId);
  const label = document.querySelector(`label[for="${selectId}"]`);
  const errorHelper = document.getElementById(installmentsErrorHelperId(paymentMethod));
  if (!select || !label || !errorHelper) {
    return;
  }
  if (hasError) {
    (errorHelper as HTMLElement).style.display = 'flex';
    select.classList.add(SHARED_STYLES.INSTALLMENTS_ERROR);
    label.classList.add(SHARED_STYLES.INSTALLMENTS_LABEL_ERROR);
  } else {
    (errorHelper as HTMLElement).style.display = 'none';
    select.classList.remove(SHARED_STYLES.INSTALLMENTS_ERROR);
    label.classList.remove(SHARED_STYLES.INSTALLMENTS_LABEL_ERROR);
  }
}

export function installmentsWasSelected(paymentMethod: PaymentMethod): boolean {
  const select = document.getElementById(installmentsSelectId(paymentMethod));
  return !!(select as HTMLSelectElement | null)?.value;
}

export function syncCardInstallments(value: string, source: CardInstallmentsWriteSource): void {
  const field = document.getElementById(CARD_INSTALLMENTS_FIELD_ID) as HTMLInputElement | null;
  if (field) {
    field.value = value;
    field.setAttribute(WRITE_SOURCE_ATTRIBUTE, source);
  }
}

/** The posted `#cardInstallments` value and what last wrote it; the source lives on the field, so a re-render resets it. */
export function readCardInstallments(): { value: string | null; source: string } {
  const field = document.getElementById(CARD_INSTALLMENTS_FIELD_ID) as HTMLInputElement | null;
  return {
    value: field?.value || null,
    source: field?.getAttribute(WRITE_SOURCE_ATTRIBUTE) || NO_INSTALLMENTS_SOURCE,
  };
}

/**
 * The installments a row shows: its select's value as an integer, the default when the row has no
 * select, or null when the select has no valid choice yet (the submit validation reports that case).
 */
export function visibleInstallmentsValue(row: HTMLElement, paymentMethod: PaymentMethod): string | null {
  const select = findInstallmentsSelect(row, paymentMethod);
  if (!select) {
    return NO_INSTALLMENTS_VALUE;
  }
  const installments = parseInt(select.value, 10);
  return installments > 0 ? `${installments}` : null;
}
