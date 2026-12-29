/**
 * Consumer credits ("digital_currency") — has installments (RN-8). Decorated with the
 * approved Credits thumbnail and a site-specific product name, independent of store language.
 *
 * Preserved from MPSuperTokenPaymentMethods (v2.1): buildConsumerCreditsName 1018-1027,
 * normalize consumer-credits branch 2264-2267.
 */

import type { Installment, PaymentMethod } from '@super-token/types/external-globals';
import {
  BRAZIL_ACCRONYM,
  CHILE_ACCRONYM,
  MEXICO_ACCRONYM,
} from '@super-token/core/constants';
import { isConsumerCredits } from '@super-token/core/checkoutSession/PaymentMethodClassifier';
import { formatCurrency } from '@super-token/core/shared/formatting';
import {
  parseConsumerCreditsLabels,
  parseInstallmentTotal,
  parseMlcCreditsRate,
} from '@super-token/core/shared/consumerCreditsConditions';
import { resolveConsumerCreditsName } from '@super-token/core/shared/consumerCreditsName';
import { BasePaymentMethodWithInstallments } from '@super-token/core/paymentMethods/BasePaymentMethodWithInstallments';

const TWO_DECIMALS = 2;

export type ConsumerCreditsHint = string | { emphasis: string; suffix: string };

export class ConsumerCreditsMethod extends BasePaymentMethodWithInstallments {
  matches(paymentMethod: PaymentMethod): boolean {
    return isConsumerCredits(paymentMethod);
  }

  decorate(paymentMethod: PaymentMethod): PaymentMethod {
    if (!isConsumerCredits(paymentMethod)) return paymentMethod;

    paymentMethod.thumbnail = this.config.thumbnails.yellowMoneyPath;
    paymentMethod.name = this.buildConsumerCreditsName();
    return paymentMethod;
  }

  private buildConsumerCreditsName(): string {
    return resolveConsumerCreditsName(this.config.siteId);
  }

  /**
   * The site-specific legal hint as plain text, with a separate emphasized prefix when needed.
   * Throws when the installment carries no conditions.
   */
  buildConsumerCreditsHint(installment: Installment): ConsumerCreditsHint {
    const conditions = parseConsumerCreditsLabels(installment);

    if (!installment?.consumer_credits?.conditions) {
      throw new Error('no_installment_conditions');
    }

    const copy = this.config.copy.consumerCreditsHint;

    switch (this.config.siteId) {
      case BRAZIL_ACCRONYM: {
        const parts: string[] = [];
        if (conditions.tem && conditions.tea) {
          parts.push(`${copy.interestRateMlb}: ${conditions.tem} ${copy.perMonth} ${conditions.tea} ${copy.perYear}`);
        }
        if (conditions.cetm && conditions.ceta) {
          parts.push(`${copy.effectiveTotalCostMlb}: ${conditions.cetm} ${copy.perMonth} ${conditions.ceta} ${copy.perYear}`);
        }
        if (conditions.iof) {
          const iofAmount = installment.installment_iof_amount || 0;
          if (iofAmount > 0) {
            const iofAmountFormatted = iofAmount.toFixed(TWO_DECIMALS).replace('.', ',');
            parts.push(`${copy.iofMlb}: R$ ${iofAmountFormatted} (${conditions.iof})`);
          }
        }
        const borrowedAmount = Number(installment.total_amount) - (installment.installment_iof_amount || 0);
        parts.push(`${copy.borrowedAmountMlb}: R$ ${borrowedAmount.toFixed(TWO_DECIMALS).replace('.', ',')}`);
        return `${parts.join('. ')}.`;
      }
      case MEXICO_ACCRONYM: {
        const mexParts: string[] = [];
        if (conditions.cat) {
          mexParts.push(`${copy.catMlm}: ${conditions.cat} ${copy.noIvaMlm}`);
        }
        if (conditions.tna) {
          mexParts.push(`${copy.tnaMlm}: ${conditions.tna}`);
        }
        if (mexParts.length > 0) {
          mexParts.push(`${copy.systemAmortizationMlm}`);
          return `${mexParts.join('. ')}.`;
        }
        return '';
      }
      case CHILE_ACCRONYM: {
        const cae = parseMlcCreditsRate(conditions.cae);
        const tim = parseMlcCreditsRate(conditions.tim);
        const totalAmount = parseInstallmentTotal(installment);
        if (cae === null || tim === null || totalAmount === null || !copy.caeMlc || !copy.interestRateMlc || !copy.totalCostMlc) {
          return '';
        }
        const totalCost = formatCurrency(totalAmount, this.config);
        return `${copy.caeMlc} ${cae}. ${copy.interestRateMlc} ${tim}. ${copy.totalCostMlc} ${totalCost}.`;
      }
      default: {
        const argParts: string[] = [];
        if (conditions.tna) {
          argParts.push(`${copy.tnaMla}: ${conditions.tna}`);
        }
        if (conditions.tea) {
          argParts.push(`${copy.teaMla}: ${conditions.tea}`);
        }
        const remainingRates = argParts.join(' - ');
        const fixedRate = `. ${copy.fixedRate}`;
        if (conditions.cftea) {
          return {
            emphasis: `${copy.cfteaMla}: ${conditions.cftea}`,
            suffix: remainingRates ? ` - ${remainingRates}${fixedRate}` : fixedRate,
          };
        }
        return remainingRates ? `${remainingRates}${fixedRate}` : '';
      }
    }
  }
}
