/**
 * Shared reader for the Consumer Credits installment labels and the MLC rate requirement.
 * Pure: used by the catalog (eligibility) and by ConsumerCreditsMethod (hint rendering), so
 * both read the same values the same way.
 */

import type { Installment } from '@super-token/types/external-globals';

export type MlcCreditsRatesIssue =
  | 'no_installments'
  | 'missing_labels'
  | 'missing_cae'
  | 'missing_tim'
  | 'missing_conditions'
  | 'invalid_total'
  | 'invalid_installment_count'
  | 'invalid_installment_amount';

const MLC_PERCENTAGE = /^\d+(?:[,.]\d+)?\s*%$/;
const DECIMAL_AMOUNT = /^\d+(?:\.\d+)?$/;

/**
 * The first pipe-separated label entry, lowercased; empty when the installment has none. The SDK
 * payload is external, so non-list labels and non-text entries count as missing labels.
 */
function findRawLabels(installment: Installment | null | undefined): string {
  const labels: unknown = installment?.labels;
  if (!Array.isArray(labels)) {
    return '';
  }
  const rawLabels = labels.find((label): label is string => typeof label === 'string' && label.includes('|'));
  return rawLabels?.toLowerCase() ?? '';
}

/**
 * Splits the first pipe-separated label entry into `key → value` (for example `cae → 10,80%`).
 * The dictionary has no prototype, so label keys never reach inherited properties.
 */
export function parseConsumerCreditsLabels(installment: Installment | null | undefined): Record<string, string> {
  return findRawLabels(installment).split('|').reduce<Record<string, string>>((accumulator, label) => {
    const [key, value] = label.split('_');
    accumulator[key] = value;
    return accumulator;
  }, Object.create(null));
}

export function parseMlcCreditsRate(value: string | undefined): string | null {
  const rate = value?.trim();
  return rate && MLC_PERCENTAGE.test(rate) ? rate : null;
}

function parsePositiveAmount(value: unknown): number | null {
  if (typeof value === 'string' && DECIMAL_AMOUNT.test(value.trim())) {
    value = Number(value);
  }
  return typeof value === 'number' && Number.isFinite(value) && value > 0 ? value : null;
}

/** Positive, finite authoritative total; the SDK can send it as a number or a decimal string. */
export function parseInstallmentTotal(installment: Installment | null | undefined): number | null {
  return parsePositiveAmount(installment?.total_amount);
}

/**
 * MLC requires each installment to have valid rates, a total, a count and the conditions
 * needed by the hint renderer. Split payments also show the amount per installment.
 */
export function findMlcCreditsRatesIssues(installments: Installment[] | null | undefined): MlcCreditsRatesIssue[] {
  if (!Array.isArray(installments) || installments.length === 0) {
    return ['no_installments'];
  }

  const issues = new Set<MlcCreditsRatesIssue>();
  installments.forEach((installment) => {
    if (!findRawLabels(installment)) {
      issues.add('missing_labels');
    } else {
      const conditions = parseConsumerCreditsLabels(installment);
      if (parseMlcCreditsRate(conditions.cae) === null) issues.add('missing_cae');
      if (parseMlcCreditsRate(conditions.tim) === null) issues.add('missing_tim');
    }
    if (parseInstallmentTotal(installment) === null) {
      issues.add('invalid_total');
    }
    if (!installment || typeof installment !== 'object') {
      return;
    }
    if (!installment.consumer_credits?.conditions) {
      issues.add('missing_conditions');
    }
    const count = installment.installments;
    if (!Number.isSafeInteger(count) || count < 1) {
      issues.add('invalid_installment_count');
    } else if (count > 1 && parsePositiveAmount(installment.installment_amount) === null) {
      issues.add('invalid_installment_amount');
    }
  });

  return [...issues].sort();
}
