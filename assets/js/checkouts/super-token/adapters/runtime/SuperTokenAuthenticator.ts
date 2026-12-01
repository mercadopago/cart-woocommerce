/**
 * Ported `MPSuperTokenAuthenticator` (v2.1/entities/super-token-authenticator.js) — the published
 * `window.mpSuperTokenAuthenticator` instance the Classic (`event-handler.js`) and Blocks
 * (`custom.block.js`) checkout consumers call (`authorizePayment`, `setSuperTokenValidation`) and
 * the `authenticator` dependency wired into the trigger handler and the checkout finalizers.
 *
 * It owns the load/submit *state* (the amount and e-mail last used, the SDK authenticator handle
 * and the fast payment token) and the *primitives* that build/verify/consume that handle. Its two
 * orchestrations delegate to the use cases that already own their order and fail-safe rules:
 * `getAccountPaymentMethods` → `GetAccountPaymentMethods`, `authorizePayment` → `AuthorizePayment`,
 * driven through `LegacyAuthenticatorSession` with `this` as the primitive source. Unlike the load,
 * the authorize is not fail-safe — its typed throw is the contract the callers branch on.
 *
 * Part of the port-then-flip deletion of `v2/`/`v2.1/`: inert until the flip (not yet constructed
 * or published at runtime; `.ts` is invisible to the CDN bundle concat), unit-tested for parity
 * with the legacy class. At the flip the bundle bootstrap constructs it with the ported TS
 * SDK/payment-methods/metrics collaborators and the localized `platform_id`, then publishes it
 * through `globalBridge.publish`. The raw ad-hoc `sendMetric` calls are kept verbatim; swapping
 * them for the adapter's semantic methods is a flip-time change (the active metrics instance today
 * is still the legacy one, which has no semantic methods).
 */
import { GetAccountPaymentMethods } from '@super-token/useCases/GetAccountPaymentMethods';
import type { AuthenticatorMetrics } from '@super-token/useCases/GetAccountPaymentMethods';
import { CoordinateAccountPaymentMethods } from '@super-token/useCases/CoordinateAccountPaymentMethods';
import { AuthorizePayment } from '@super-token/useCases/AuthorizePayment';
import type { AuthorizePaymentMetrics } from '@super-token/useCases/AuthorizePayment';
import {
  LegacyAuthenticatorSession,
  type LegacyAccountPaymentMethodsSource,
} from '@super-token/adapters/session/LegacyAuthenticatorSession';
import type {
  AccountPaymentMethod,
  PaymentMethod,
  SmartTransferPaymentMethod,
  RawSdkAuthenticator,
  RawMpSdkInstance,
} from '@super-token/types/external-globals';
import { partitionAccountPaymentMethods } from '@super-token/core/checkoutSession/AccountPaymentMethodsPartition';
import {
  isValidBuyerEmail,
  normalizeBuyerEmail,
} from '@super-token/core/checkoutSession/BuyerEmail';
import { SITES_WITHOUT_DECIMAL_AMOUNTS } from '@super-token/core/constants';
import {
  captureTelemetryMetrics,
  getCheckoutTelemetryContext,
} from '@super-token/adapters/platform/checkoutTelemetryContext';
import type { CheckoutTelemetryContext } from '@super-token/adapters/platform/checkoutTelemetryContext';

const ACCOUNT_PAYMENT_METHODS_FALLBACK_METRIC = 'super_token_account_payment_methods_fallback';

/** Superset of the metrics the load use case, the submit use case and the primitives emit. */
export interface SuperTokenAuthenticatorMetrics extends AuthenticatorMetrics, AuthorizePaymentMetrics {
  errorToBuildAuthenticator(error: unknown): void;
  errorToGetSimplifiedAuth(error: unknown): void;
  errorToGetFastPaymentToken(error: unknown): void;
  registerAuthorizedPseudotoken(authorizedPseudotokenInputExists: boolean): void;
}

export class SuperTokenAuthenticator {
  private readonly SUPER_TOKEN_VALIDATION_ELEMENT_ID = 'super_token_validation';
  private readonly AUTHORIZED_PSEUDOTOKEN_ELEMENT_ID = 'authorized_pseudotoken';
  private readonly AUTHENTICATOR_VERSION = 2;
  private readonly DEFAULT_AMOUNT_DECIMAL_PLACES = 2;
  private readonly INTEGER_AMOUNT_DECIMAL_PLACES = 0;

  private amountUsed: string | null = null;
  private emailUsed: string | null = null;
  private authenticator: RawSdkAuthenticator | null = null;
  private fastPaymentToken: string | null = null;
  private loadGeneration = 0;

  private readonly getAccountPaymentMethodsUseCase = new GetAccountPaymentMethods();
  private readonly coordinateAccountPaymentMethodsUseCase = new CoordinateAccountPaymentMethods();
  private readonly authorizePaymentUseCase = new AuthorizePayment();

  constructor(
    private readonly mpSdkInstance: RawMpSdkInstance,
    private readonly paymentMethods: LegacyAccountPaymentMethodsSource,
    private readonly metrics: SuperTokenAuthenticatorMetrics,
    private readonly platformId: string,
    private readonly siteId: string,
  ) {}

  reset(): void {
    this.loadGeneration++;
    this.authenticator = null;
    this.fastPaymentToken = null;
    this.coordinateAccountPaymentMethodsUseCase.invalidate();
    this.setSuperTokenValidation(false);

    const authorizedPseudotoken = document.getElementById(
      this.AUTHORIZED_PSEUDOTOKEN_ELEMENT_ID,
    ) as HTMLInputElement | null;
    if (authorizedPseudotoken) {
      authorizedPseudotoken.value = '';
    }
  }

  setSuperTokenValidation(value: boolean): void {
    const element = document.getElementById(this.SUPER_TOKEN_VALIDATION_ELEMENT_ID) as HTMLInputElement | null;
    if (element) {
      element.value = value ? 'true' : 'false';
    }
  }

  getAmountUsed(): string | null {
    return this.amountUsed;
  }

  getEmailUsed(): string | null {
    return this.emailUsed;
  }

  storeAuthenticator(authenticator: RawSdkAuthenticator): void {
    this.authenticator = authenticator;
  }

  getStoredAuthenticator(): RawSdkAuthenticator | null {
    return this.authenticator;
  }

  storeFastPaymentToken(token: string): void {
    this.fastPaymentToken = token;
  }

  formatAmount(amount: string | null | undefined = ''): string | null {
    if (typeof amount !== 'string') return null;

    const rawValue = amount.replace(/[^\d.,]/g, '');
    if (!rawValue) return null;

    const lastCommaIndex = rawValue.lastIndexOf(',');
    const lastDotIndex = rawValue.lastIndexOf('.');

    const isEuropean = lastCommaIndex > lastDotIndex;
    const normalizedValue = rawValue.replace(/[.,]/g, (match) => {
      if (isEuropean) {
        return match === ',' ? '.' : '';
      }
      return match === '.' ? '.' : '';
    });

    if (!/^\d+(?:\.\d+)?$/.test(normalizedValue)) return null;

    const value = Number(normalizedValue);
    const decimalPlaces = this.hasIntegerAmounts()
      ? this.INTEGER_AMOUNT_DECIMAL_PLACES
      : this.DEFAULT_AMOUNT_DECIMAL_PLACES;

    if (!Number.isFinite(value)) return null;

    const formatted = value.toFixed(decimalPlaces);
    return this.isNormalizedAmount(formatted) ? formatted : null;
  }

  // MLC and MCO have no decimal places; other sites use exactly two.
  private isNormalizedAmount(amount: string): boolean {
    const normalizedPattern = this.hasIntegerAmounts() ? /^(?:0|[1-9]\d*)$/ : /^(?:0|[1-9]\d*)\.\d{2}$/;
    return normalizedPattern.test(amount) && Number.isFinite(Number(amount));
  }

  private hasIntegerAmounts(): boolean {
    return SITES_WITHOUT_DECIMAL_AMOUNTS.includes(this.siteId);
  }

  async buildAuthenticator(amount: string | null, buyerEmail: string, context?: CheckoutTelemetryContext): Promise<RawSdkAuthenticator | null> {
    const metrics = captureTelemetryMetrics(this.metrics, context);
    if (amount === null || !this.isNormalizedAmount(amount)) {
      metrics.sendMetric('super_token_skipped_invalid_amount', 'true', '');
      return null;
    }

    try {
      this.amountUsed = amount;
      this.emailUsed = buyerEmail;

      const callWithMetrics =
        window.callSdkWithMetrics ?? (<T>(sdkCall: () => Promise<T>): Promise<T> => sdkCall());
      const authenticator = await callWithMetrics(
        () =>
          this.mpSdkInstance.authenticator(amount, buyerEmail, {
            platformId: this.platformId,
            version: this.AUTHENTICATOR_VERSION,
          }),
        'buildAuthenticator',
      );

      if (!authenticator) {
        metrics.sendMetric('super_token_authenticator_falsy', String(authenticator), `typeof:${typeof authenticator}`);
        return null;
      }

      return authenticator;
    } catch (error) {
      metrics.errorToBuildAuthenticator(error);
      return null;
    }
  }

  async getSimplifiedAuth(authenticator: RawSdkAuthenticator, context?: CheckoutTelemetryContext): Promise<boolean> {
    const metrics = captureTelemetryMetrics(this.metrics, context);
    try {
      if (!authenticator) {
        metrics.sendMetric('super_token_authenticator_null', 'getSimplifiedAuth', '');
        return false;
      }

      return await authenticator.getSimplifiedAuth();
    } catch (error) {
      metrics.errorToGetSimplifiedAuth(error);
      return false;
    }
  }

  async getFastPaymentToken(authenticator: RawSdkAuthenticator, context?: CheckoutTelemetryContext): Promise<string | null> {
    const metrics = captureTelemetryMetrics(this.metrics, context);
    try {
      if (!authenticator) {
        metrics.sendMetric('super_token_authenticator_null', 'getFastPaymentToken', '');
        return null;
      }

      return await authenticator.getFastPaymentToken();
    } catch (error) {
      metrics.errorToGetFastPaymentToken(error);
      return null;
    }
  }

  storeAuthorizedPseudotoken(pseudotoken: string, context?: CheckoutTelemetryContext): void {
    const element = document.getElementById(this.AUTHORIZED_PSEUDOTOKEN_ELEMENT_ID) as HTMLInputElement | null;

    captureTelemetryMetrics(this.metrics, context).registerAuthorizedPseudotoken(element ? true : false);

    if (element) {
      element.value = pseudotoken;
    }
  }

  getCoordinatedAccountPaymentMethods(
    amount: string | null,
    buyerEmail: string,
  ): Promise<AccountPaymentMethod[] | null> {
    const normalizedEmail = normalizeBuyerEmail(buyerEmail);
    if (!isValidBuyerEmail(normalizedEmail)) {
      return Promise.resolve(null);
    }

    const context = getCheckoutTelemetryContext();
    const metrics = captureTelemetryMetrics(this.metrics, context);
    return this.coordinateAccountPaymentMethodsUseCase.execute({
      amount,
      buyerEmail: normalizedEmail,
      onTimeout: () => this.metrics.sendMetric(ACCOUNT_PAYMENT_METHODS_FALLBACK_METRIC, 'timeout', ''),
      fetch: (signal) => {
        // A reset or a newer fetch supersedes this one even if its SDK call is still pending.
        const generation = ++this.loadGeneration;
        return this.getAccountPaymentMethodsUseCase.execute({
          session: new LegacyAuthenticatorSession(
            this,
            this.paymentMethods,
            () => generation === this.loadGeneration,
            context,
          ),
          metrics,
          amount,
          buyerEmail: normalizedEmail,
          signal,
        });
      },
    });
  }

  getAccountPaymentMethods(amount: string | null, buyerEmail: string): Promise<PaymentMethod[] | null> {
    return this.getCoordinatedAccountPaymentMethods(amount, buyerEmail)
      .then((methods) => methods ? partitionAccountPaymentMethods(methods).superToken : null);
  }

  getSmartTransferPaymentMethods(
    amount: string | null,
    buyerEmail: string,
  ): Promise<SmartTransferPaymentMethod[] | null> {
    return this.getCoordinatedAccountPaymentMethods(amount, buyerEmail)
      .then((methods) => methods ? partitionAccountPaymentMethods(methods).smartTransfer : null);
  }

  authorizePayment(pseudotoken: string): Promise<void> {
    const context = getCheckoutTelemetryContext();
    return this.authorizePaymentUseCase.execute({
      session: new LegacyAuthenticatorSession(this, this.paymentMethods, undefined, context),
      metrics: captureTelemetryMetrics(this.metrics, context),
      pseudotoken,
    });
  }
}
