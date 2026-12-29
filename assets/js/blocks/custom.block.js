/* globals jQuery, MPCheckoutErrorDispatcher, sendMetric, CheckoutPage, MPSuperTokenErrorCodes */
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { getSetting } from '@woocommerce/settings';
import { useEffect, useRef, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { addDiscountAndCommission, handleCartTotalChange, readFastPaymentsCartAmount, removeDiscountAndCommission } from './helpers/cart-update.helper';
import { VALIDATION_STORE_KEY } from '@woocommerce/block-data';
import { select, useSelect } from '@wordpress/data';
import { extensionCartUpdate } from '@woocommerce/blocks-checkout';
import { beginSuperTokenAttempt, readSuperTokenAmount } from './helpers/super-token-attempt.helper';

import RowImageSelect from './components/RowImageSelect';

const targetName = "mp_checkout_blocks";
const paymentMethodName = 'woo-mercado-pago-custom';

const settings = getSetting(`woo-mercado-pago-custom_data`, {});
const defaultLabel = decodeEntities(settings.title) || 'Checkout Custom';

const Label = () => {
  const feeTitle = decodeEntities(settings?.params?.fee_title || '');
  const text = `${defaultLabel} ${feeTitle}`;

  return (
    <RowImageSelect
      text={text}
      imgSrc={settings.params.icon} />
  );
};

const Content = (props) => {
  const { eventRegistration, emitResponse, onSubmit, checkoutStatus, activePaymentMethod } = props;
  const { onPaymentSetup, onCheckoutSuccess, onCheckoutFail } = eventRegistration;
  const [totalValue, setTotalValue] = useState(null);
  const cartTotal = props.billing.cartTotal.value;
  const fastPaymentsAmount = useSelect(
    (selectStore) => readFastPaymentsCartAmount(selectStore('wc/store/cart')?.getCartData?.(), cartTotal),
    [cartTotal]
  );
  const contentRef = useRef(null);
  const pendingCardholderFocus = useRef(null);
  // The Super Token attempt in progress (super-token-attempt.helper.js); any other one is obsolete.
  const superTokenAttempt = useRef(null);

  useEffect(() => () => {
    // An authorization belongs to the cart quote it started with.
    superTokenAttempt.current = null;
  }, [fastPaymentsAmount]);

  useEffect(() => {
    if (activePaymentMethod !== paymentMethodName) {
      pendingCardholderFocus.current = null;
      return;
    }

    if (!checkoutStatus?.isIdle || !pendingCardholderFocus.current) {
      return;
    }

    const focusOrigin = pendingCardholderFocus.current;
    pendingCardholderFocus.current = null;
    const checkoutType = document.querySelector('#mp_checkout_type')?.value;
    const input = contentRef.current?.querySelector('#form-checkout__cardholderName');
    const activeElement = input?.ownerDocument.activeElement;

    if (
      checkoutType === 'super_token'
      || checkoutType === 'wallet_button'
      || !input?.isConnected
      || input.matches(':disabled')
      || (input.value ?? '').trim() !== ''
      || typeof CheckoutPage === 'undefined'
      || typeof CheckoutPage.isHiddenByStyle !== 'function'
      || CheckoutPage.isHiddenByStyle(input)
      || (
        activeElement !== input.ownerDocument.body
        && activeElement !== input
        && activeElement !== focusOrigin.activeElement
        && !activeElement?.matches('.wc-block-components-checkout-place-order-button')
      )
    ) {
      return;
    }

    // Blocks disables the payment fieldset during setup. Retry only after its
    // idle commit has enabled the field, rather than racing that commit with a timer.
    input.focus?.({ preventScroll: true });
    input.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
  }, [checkoutStatus?.isIdle, activePaymentMethod]);

  useEffect(() => {
    addDiscountAndCommission(extensionCartUpdate, paymentMethodName)
      .then((result) => {
        setTotalValue(result?.totals?.total_price);
      })
      .catch((error) => {
        console.error(error);
      });

    return () => {
      removeDiscountAndCommission(extensionCartUpdate, paymentMethodName);
      return onPaymentSetup(() => {
        return { type: emitResponse.responseTypes.SUCCESS };
      })();
    };
  }, [onPaymentSetup]);

  useEffect(() => {
    if (cartTotal == totalValue) {
      handleCartTotalChange(cartTotal, props.billing.currency, settings.params.currencyRatio, fastPaymentsAmount)
    } else {
      addDiscountAndCommission(extensionCartUpdate, paymentMethodName)
        .then((result) => {
          setTotalValue(result?.totals?.total_price);
        })
        .catch((error) => {
          console.error(error);
        });
    }
  }, [cartTotal, totalValue, fastPaymentsAmount]);

  useEffect(() => {
    const beginAttempt = (paymentMethods) => beginSuperTokenAttempt({
      ref: superTokenAttempt,
      inputs: () => document.querySelector('#mercadopago-utilities'),
      paymentMethods,
    });
    // Authorized without the attempt's own proof (e.g. an expired simplified authentication): fail
    // instead of sending an earlier proof, and reset the runtime with the selection kept, as the
    // server rejection used to do through onCheckoutFail, so the next submit authenticates again.
    const rejectIncompleteSuperToken = () => {
      window.mpSuperTokenAuthenticator?.setSuperTokenValidation?.(false);
      window.mpSuperTokenTriggerHandler?.resetSuperTokenOnError?.(true);
      window.mpCustomCheckoutHandler?.cardForm?.removeLoadSpinner?.();
      const message = window.wc_mercadopago_custom_checkout_params?.error_messages?.default;
      return {
        type: emitResponse.responseTypes.ERROR,
        messageContext: emitResponse.noticeContexts?.PAYMENTS,
        ...(typeof message === 'string' && message ? { message } : {}),
      };
    };

    const unsubscribe = onPaymentSetup(async () => {
      const checkoutType = document.querySelector('#mp_checkout_type')?.value;
      let telemetryVariant = 'not_available';
      try {
        const variant = window.mpFastPaymentsGetTelemetryContext?.()?.ab_variant;
        if (variant === 'cho_pro_A' || variant === 'cho_pro_B') telemetryVariant = variant;
      } catch (error) {
        // Telemetry is optional for installed runtimes that predate this bridge.
      }
      pendingCardholderFocus.current = null;
      window.mpSuperTokenPaymentMethods?.hideSuperTokenError();

      switch (document.querySelector('#mp_checkout_type')?.value) {
        case 'super_token': {
          const appliedAmount = readSuperTokenAmount(document.querySelector('#mercadopago-utilities'));
          const sdkAmount = window.mpSuperTokenAuthenticator?.getAmountUsed?.();
          if (!fastPaymentsAmount || appliedAmount !== fastPaymentsAmount || (sdkAmount != null && sdkAmount !== fastPaymentsAmount)) {
            return rejectIncompleteSuperToken();
          }
          // Prefer the unified refactored finalization; fall back to the legacy inline flow if the
          // refactored bundle or its instances are absent, so the checkout never breaks. On success
          // we break (not return) to keep the common success tail that assembles
          // meta.paymentMethodData.
          const canUseRefactoredSuperToken =
            typeof window.mpSuperTokenFinalizeBlocks === 'function'
            && window.mpSuperTokenPaymentMethods
            && window.mpSuperTokenAuthenticator
            && window.mpSuperTokenMetrics;

          if (canUseRefactoredSuperToken) {
            // This submit's attempt: it clears the previous proof, authorizes only while current and
            // keeps a late failure from resetting the shared runtime.
            const attempt = beginAttempt(window.mpSuperTokenPaymentMethods);
            const response = await window.mpSuperTokenFinalizeBlocks({
              paymentMethods: window.mpSuperTokenPaymentMethods,
              authenticator: attempt.authenticator(window.mpSuperTokenAuthenticator),
              metrics: window.mpSuperTokenMetrics,
              ...attempt.errorHandlers(window.mpSuperTokenTriggerHandler, window.mpSuperTokenErrorHandler),
              emitResponse,
              hasValidationErrors: () => select(VALIDATION_STORE_KEY).hasValidationErrors(),
              removeLoader: () => {
                const cardForm = window.mpCustomCheckoutHandler?.cardForm;
                if (cardForm?.removeLoadSpinner) {
                  cardForm.removeLoadSpinner();
                  return;
                }
                // Preserve the legacy observability: with the handler absent the spinner cleanup
                // is a no-op, so surface it instead of failing silently (checkout-resilience).
                window.mpSuperTokenMetrics?.sendMetric?.(
                  'mp_custom_checkout_handler_missing',
                  'blocks_place_order_cleanup',
                  'mpCustomCheckoutHandler was undefined during Blocks place-order loader cleanup'
                );
              },
            });

            if (response.type === emitResponse.responseTypes.ERROR) {
              return response;
            }

            // With field errors the finalizer did not authorize and WooCommerce does not place the order.
            if (!select(VALIDATION_STORE_KEY).hasValidationErrors() && !attempt.hasProof()) {
              // An obsolete attempt fails quietly; a current one without its own proof shows the error.
              if (attempt.isObsolete()) return { type: emitResponse.responseTypes.ERROR };
              return rejectIncompleteSuperToken();
            }

            break;
          }

          let legacyAttempt = null;
          try {
            const superTokenPaymentMethods = window.mpSuperTokenPaymentMethods;
            const superTokenAuthenticator = window.mpSuperTokenAuthenticator;
            const superTokenMetrics = window.mpSuperTokenMetrics;

            if (!superTokenPaymentMethods) throw new Error(MPSuperTokenErrorCodes.SUPER_TOKEN_PAYMENT_METHODS_NOT_FOUND);
            if (!superTokenAuthenticator) throw new Error(MPSuperTokenErrorCodes.SUPER_TOKEN_AUTHENTICATOR_NOT_FOUND);
            if (!superTokenMetrics) throw new Error(MPSuperTokenErrorCodes.SUPER_TOKEN_METRICS_NOT_FOUND);

            legacyAttempt = beginAttempt(superTokenPaymentMethods);
            superTokenMetrics.registerClickOnPlaceOrderButton();

            const activeMethod = superTokenPaymentMethods.getActivePaymentMethod();
            const isSuperTokenValid = activeMethod && superTokenPaymentMethods.isSelectedPaymentMethodValid();

            if (activeMethod && !isSuperTokenValid) {
              superTokenPaymentMethods.forceShowValidationErrors();
            }

            if (select(VALIDATION_STORE_KEY).hasValidationErrors()) {
              superTokenPaymentMethods.selectLastPaymentMethodChoosen();

              break;
            }

            if (!activeMethod) throw new Error(MPSuperTokenErrorCodes.SELECT_PAYMENT_METHOD_ERROR);

            if (!isSuperTokenValid) throw new Error(MPSuperTokenErrorCodes.SELECT_PAYMENT_METHOD_NOT_VALID);

            if (!superTokenPaymentMethods.validateInstallmentSelection()) {
              if (!window.mpCustomCheckoutHandler) {
                superTokenMetrics.sendMetric(
                  'mp_custom_checkout_handler_missing',
                  'installment_validation_failed',
                  'mpCustomCheckoutHandler was undefined during installment validation cleanup'
                );
              } else {
                window.mpCustomCheckoutHandler.cardForm?.removeLoadSpinner();
              }
              return { type: emitResponse.responseTypes.ERROR };
            }

            await superTokenPaymentMethods.updateSecurityCode();

            await legacyAttempt.authenticator(superTokenAuthenticator).authorizePayment(activeMethod.token);

            if (!legacyAttempt.hasProof()) {
              // An obsolete attempt fails quietly; a current one without its own proof shows the error.
              if (legacyAttempt.isObsolete()) return { type: emitResponse.responseTypes.ERROR };
              return rejectIncompleteSuperToken();
            }

            window.mpSuperTokenAuthenticator?.setSuperTokenValidation(true);
          } catch (exception) {
            window.mpCustomCheckoutHandler?.cardForm?.removeLoadSpinner();

            // A late failure of an obsolete attempt (unmounted block, newer submit, other card) must
            // not reset the shared runtime of the current one.
            if (legacyAttempt?.isObsolete()) return { type: emitResponse.responseTypes.ERROR };

            if (exception?.message === MPSuperTokenErrorCodes.SELECT_PAYMENT_METHOD_NOT_VALID) {
              if (window.mpSuperTokenErrorHandler) {
                window.mpSuperTokenErrorHandler.handleError(exception);
              }
              return { type: emitResponse.responseTypes.ERROR };
            }

            const recoverableErrors = [
              MPSuperTokenErrorCodes.UPDATE_SECURITY_CODE_ERROR,
              MPSuperTokenErrorCodes.AUTHORIZE_PAYMENT_METHOD_ERROR,
              MPSuperTokenErrorCodes.AUTHORIZE_PAYMENT_METHOD_USER_CANCELLED,
            ];
            window.mpSuperTokenTriggerHandler?.resetSuperTokenOnError(recoverableErrors.includes(exception?.message));
            window.mpSuperTokenTriggerHandler?.setLastException(exception);
            window.mpSuperTokenAuthenticator?.setSuperTokenValidation(false);

            return { type: emitResponse.responseTypes.ERROR };
          }

          break;
        }
        case 'wallet_button':
          break;
        default:
          if (typeof CheckoutPage !== 'undefined' && typeof CheckoutPage.runPreSubmitGates === 'function') {
            const gate = CheckoutPage.runPreSubmitGates(window.mpCustomCheckoutHandler?.cardForm);
            if (!gate.passed) {
              const input = contentRef.current?.querySelector('#form-checkout__cardholderName');
              if (
                gate.gate === 'cardholder'
                && gate.reason === 'empty_field'
                && input?.matches(':disabled')
                && input.ownerDocument.activeElement !== input
              ) {
                pendingCardholderFocus.current = { activeElement: input.ownerDocument.activeElement };
              }
              return { type: emitResponse.responseTypes.ERROR };
            }
          }

          try {
            const callFn = window.callSdkWithMetrics || ((fn) => fn());
            const cardToken = await callFn(
              () => window.mpCustomCheckoutHandler.cardForm.form.createCardToken(),
              'createCardToken'
            );
            if (!cardToken?.token) {
              if (typeof CheckoutPage !== 'undefined' && typeof CheckoutPage.emitGateBlockedMetric === 'function') {
                CheckoutPage.emitGateBlockedMetric('CARD', 'mp_custom_card_validation', 'empty_token');
              }
              // The buyer must see the card form to fix it, even while a Super Token load is pending.
              window.mpCustomCheckoutHandler?.cardForm?.removeLoadSpinner({ immediate: true });
              window.mpCustomCheckoutHandler?.cardForm?.scrollToCardForm();
              return { type: emitResponse.responseTypes.ERROR };
            }
            document.querySelector('#cardTokenId').value = cardToken.token;
          } catch (error) {
            console.warn('token creation error after submit: ', error);
            window.mpCustomCheckoutHandler?.cardForm?.removeLoadSpinner({ immediate: true });
            window.mpCustomCheckoutHandler?.cardForm?.scrollToCardForm();
            return { type: emitResponse.responseTypes.ERROR };
          }
          break;
      }

      const sessionIdEl = document.querySelector('#mpCardSessionId');
      if (sessionIdEl && window.MP_DEVICE_SESSION_ID) {
        sessionIdEl.value = window.MP_DEVICE_SESSION_ID;
      }

      const checkoutInputs = document.querySelector('#mercadopago-utilities');
      const paymentMethodData = {};

      if (checkoutInputs) {
        checkoutInputs.querySelectorAll('input[name]').forEach((input) => {
          paymentMethodData[input.name] = input.value;
        });
      }
      if (checkoutType === 'super_token') {
        paymentMethodData['mercadopago_custom[amount]'] = readSuperTokenAmount(checkoutInputs);
        paymentMethodData['mercadopago_custom[fast_payments_ab_variant]'] = telemetryVariant;
      }

      const docTypeSelect = document.querySelector('#form-checkout__identificationType');
      const docNumberInput = document.querySelector('#form-checkout__identificationNumber');

      if (docTypeSelect && docTypeSelect.value) {
        paymentMethodData['mercadopago_custom[doc_type]'] = docTypeSelect.value;
      }

      if (docNumberInput && docNumberInput.value) {
        paymentMethodData['mercadopago_custom[doc_number]'] = docNumberInput.value;
      }

      return {
        type: emitResponse.responseTypes.SUCCESS,
        meta: {
          paymentMethodData: { ...window.mpHiddenInputDataFromBlocksCheckout, ...paymentMethodData },
        },
      };
    });

    return () => unsubscribe();
  }, [onPaymentSetup, fastPaymentsAmount]);

  useEffect(() => {
    return () => {
      pendingCardholderFocus.current = null;
      const paymentMethods = window.mpSuperTokenPaymentMethods;
      if (paymentMethods?.securityFieldsActiveInstance && typeof paymentMethods.unmountActiveSecurityCodeInstance === 'function') {
        paymentMethods.unmountActiveSecurityCodeInstance();
      }

      const cardForm = window.mpCustomCheckoutHandler?.cardForm;
      if (cardForm?.formMounted && cardForm?.form && typeof cardForm.form.unmount === 'function') {
        cardForm.form.unmount();
      }
    };
  }, []);

  useEffect(() => {
    const handle3ds = onCheckoutSuccess(async (checkoutResponse) => {
      const processingResponse = checkoutResponse.processingResponse;
      const paymentDetails = checkoutResponse.processingResponse.paymentDetails;

      if (paymentDetails.three_ds_flow) {
        const threeDsPromise = new Promise((resolve, reject) => {
          window.addEventListener('completed_3ds', (e) => {
            if (e.detail.error) {
              reject(e.detail.error);
            }
            resolve();
          });
        });

        window.mpCustomCheckoutHandler.threeDSHandler.load3DSFlow(paymentDetails.last_four_digits);

        // await for completed_3ds response
        return await threeDsPromise
          .then(() => {
            return {
              type: emitResponse.responseTypes.SUCCESS,
            };
          })
          .catch((error) => {
            return {
              type: emitResponse.responseTypes.FAIL,
              message: error,
              messageContext: emitResponse.noticeContexts.PAYMENTS,
            };
          });
      }
      sendMetric("MP_CUSTOM_BLOCKS_SUCCESS", processingResponse.paymentStatus, targetName);
      return { type: emitResponse.responseTypes.SUCCESS };
    });

    return () => handle3ds();
  }, [onCheckoutSuccess]);

  useEffect(() => {
    const unsubscribe = onCheckoutFail(checkoutResponse => {
      if (typeof MPCheckoutErrorDispatcher !== 'undefined') {
        MPCheckoutErrorDispatcher.dispatchEventWhenBlocksCheckoutErrorOccurred(checkoutResponse);
      }

      window.mpSuperTokenTriggerHandler?.resetSuperTokenOnError(true);

      const processingResponse = checkoutResponse.processingResponse;
      sendMetric("MP_CUSTOM_BLOCKS_ERROR", processingResponse.paymentStatus, targetName);
      return {
        type: emitResponse.responseTypes.FAIL,
        messageContext: emitResponse.noticeContexts.PAYMENTS,
        message: processingResponse.paymentDetails.message,
      };
    });

    return () => unsubscribe();
  }, [onCheckoutFail]);

  // Initialize form after content is rendered
  useEffect(() => {
    window.mpFormId = 'blocks_checkout_form';
    window.mpCheckoutForm = document.querySelector('.wc-block-components-form.wc-block-checkout__form');

    if (window.mpCheckoutForm) {
      jQuery(window.mpCheckoutForm).prop('id', window.mpFormId);
    }

    // Add wallet button click handler if it exists
    const walletButton = document.getElementById('mp-wallet-button');
    if (walletButton) {
      walletButton.addEventListener('click', (event) => {
        event.preventDefault();
        document.querySelector('#mp_checkout_type').value = 'wallet_button';
        onSubmit();
      });
    }
  }, []);

  return <div ref={contentRef} dangerouslySetInnerHTML={{ __html: settings.params.content }} />;
};

const mercadopagoPaymentMethod = {
  name: paymentMethodName,
  label: <Label />,
  content: <Content />,
  edit: <Content />,
  canMakePayment: () => true,
  ariaLabel: defaultLabel,
  supports: {
    features: settings?.supports ?? [],
  },
};

registerPaymentMethod(mercadopagoPaymentMethod);
