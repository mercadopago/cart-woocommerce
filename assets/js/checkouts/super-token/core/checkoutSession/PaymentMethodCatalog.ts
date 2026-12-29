/**
 * Ordering and capping of the fetched account payment methods (RN-1). Caps saved
 * cards at MAX_CREDIT_CARDS (the single source, also reused by the view's grouping)
 * and orders cards-first (default) or account-money-first per store preference. Pure.
 *
 * Preserved from MPSuperTokenPaymentMethods (v2.1): reorderAccountPaymentMethods 2241-2255.
 */

import type { ConsumerCreditsPaymentMethod, PaymentMethod } from '@super-token/types/external-globals';
import {
  CHILE_ACCRONYM,
  MAX_CREDIT_CARDS,
  PAYMENT_METHODS_ORDER_TYPE_ACCOUNT_MONEY_FIRST,
  PAYMENT_METHODS_ORDER_TYPE_CARDS_FIRST,
} from '@super-token/core/constants';
import {
  isAccountMoney,
  isConsumerCredits,
  isCreditCard,
  isDebitCard,
  isPrepaidCard,
} from '@super-token/core/checkoutSession/PaymentMethodClassifier';
import { findMlcCreditsRatesIssues } from '@super-token/core/shared/consumerCreditsConditions';
import type { MlcCreditsRatesIssue } from '@super-token/core/shared/consumerCreditsConditions';

/** Receives the sorted reasons when MLC Consumer Credits is removed for incomplete installments. */
export type ConsumerCreditsDiscardListener = (issues: MlcCreditsRatesIssue[]) => void;

export class PaymentMethodCatalog {
  private readonly order: string;
  private readonly siteId: string;
  private readonly onConsumerCreditsDiscarded?: ConsumerCreditsDiscardListener;

  constructor(
    paymentMethodsOrder?: string,
    siteId?: string,
    onConsumerCreditsDiscarded?: ConsumerCreditsDiscardListener,
  ) {
    this.order = paymentMethodsOrder || PAYMENT_METHODS_ORDER_TYPE_CARDS_FIRST;
    this.siteId = (siteId ?? '').toUpperCase();
    this.onConsumerCreditsDiscarded = onConsumerCreditsDiscarded;
  }

  reorderAccountPaymentMethods(accountPaymentMethods: PaymentMethod[]): PaymentMethod[] {
    const limitedCards = this.limitCardOptions(accountPaymentMethods);
    const accountMoneyOption = accountPaymentMethods.find((pm) => isAccountMoney(pm));
    const consumerCreditsOption = this.eligibleConsumerCredits(
      accountPaymentMethods.find((pm) => isConsumerCredits(pm)),
    );

    const isAccountMoneyFirst =
      this.order === PAYMENT_METHODS_ORDER_TYPE_ACCOUNT_MONEY_FIRST && !!accountMoneyOption;

    const moneySpecializedOptions: PaymentMethod[] = [];
    if (accountMoneyOption) moneySpecializedOptions.push(accountMoneyOption);
    if (consumerCreditsOption) moneySpecializedOptions.push(consumerCreditsOption);

    const result: (PaymentMethod | PaymentMethod[])[] = isAccountMoneyFirst
      ? [moneySpecializedOptions, ...limitedCards]
      : [...limitedCards, moneySpecializedOptions];

    return result.flat();
  }

  /**
   * MLC requires complete installments for the rate disclosure; other sites keep the SDK offer as is.
   */
  private eligibleConsumerCredits(
    consumerCreditsOption: ConsumerCreditsPaymentMethod | undefined,
  ): ConsumerCreditsPaymentMethod | undefined {
    if (!consumerCreditsOption || this.siteId !== CHILE_ACCRONYM) {
      return consumerCreditsOption;
    }
    const issues = findMlcCreditsRatesIssues(consumerCreditsOption.installments);
    if (issues.length === 0) {
      return consumerCreditsOption;
    }
    this.onConsumerCreditsDiscarded?.(issues);
    return undefined;
  }

  /** Caps card-type methods (credit, debit, prepaid) at MAX_CREDIT_CARDS (RN-1). */
  private limitCardOptions(accountPaymentMethods: PaymentMethod[]): PaymentMethod[] {
    return accountPaymentMethods
      .filter((pm) => isCreditCard(pm) || isDebitCard(pm) || isPrepaidCard(pm))
      .slice(0, MAX_CREDIT_CARDS);
  }
}
