/* globals sendMetric, MPCheckoutErrorDispatcher */

import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { extensionCartUpdate } from '@woocommerce/blocks-checkout';
import { VALIDATION_STORE_KEY } from '@woocommerce/block-data';
import { getSetting } from '@woocommerce/settings';
import { select } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { addDiscountAndCommission, formatCartAmount, removeDiscountAndCommission } from './helpers/cart-update.helper';
import { MPCheckoutProFastPaymentsBlocks } from './helpers/checkout-pro-fast-payments.helper';
import { MPCheckoutProFastPaymentsAb } from '../checkouts/basic/mp-checkout-pro-fast-payments';

import RowImageSelect from './components/RowImageSelect';

const targetName = "mp_checkout_blocks";
const paymentMethodName = 'woo-mercado-pago-basic';

const settings = getSetting(`woo-mercado-pago-basic_data`, {});
const defaultLabel = decodeEntities(settings.title) || 'Checkout Pro';
// Fast Payments in this block (BasicGateway::getFastPaymentsBlockParams); `enabled` false keeps it as today.
const fastPayments = settings?.params?.fast_payments ?? { enabled: false };
// The content shows at once (the A/B arm is drawn after eligibility); the A/B state is read with the page.
if (fastPayments.enabled) {
  new MPCheckoutProFastPaymentsAb({ win: window }).isActive();
}

/**
 * A saved method chosen in this block is paid exactly as in the card block: same Super Token
 * finalizer, same hidden fields; the server hands the order to the Custom gateway.
 */
const finalizeFastPayments = async (controller, emitResponse, attempt) => {
  window.mpSuperTokenPaymentMethods?.hideSuperTokenError?.();

  const hasValidationErrors = () => select(VALIDATION_STORE_KEY).hasValidationErrors();
  // This submit's attempt: it clears the previous proof and is authorized only while still current.
  const response = await window.mpSuperTokenFinalizeBlocks({
    paymentMethods: window.mpSuperTokenPaymentMethods,
    authenticator: controller.attemptAuthenticator(attempt, window.mpSuperTokenAuthenticator),
    metrics: window.mpSuperTokenMetrics,
    // A late failure after an unmount or a newer submit must not reset the shared runtime.
    ...controller.attemptErrorHandlers(attempt, window.mpSuperTokenTriggerHandler, window.mpSuperTokenErrorHandler),
    emitResponse,
    hasValidationErrors,
    // No card form in this block, so there is no card form loader to remove.
    removeLoader: () => {},
  });

  if (response.type === emitResponse.responseTypes.ERROR) {
    return response;
  }

  // The buyer may switch to "Other payment methods" while the authorization runs: do not send the
  // saved method then; the next submit follows the current choice.
  if (!controller.shouldPayWithFastPayments()) {
    return { type: emitResponse.responseTypes.ERROR };
  }

  // With field errors the finalizer did not authorize and WooCommerce does not place the order.
  if (!hasValidationErrors()) {
    // Only the attempt's own proof, with its method and fields (the authorizer may resolve without
    // one, e.g. an expired simplified authentication): never an earlier attempt's proof.
    if (!controller.hasAttemptProof(attempt)) {
      // An obsolete attempt (unmounted block, newer submit) fails quietly, without touching the
      // shared runtime; a current one without its own proof shows the error.
      if (!controller.isCurrentAttempt(attempt)) return { type: emitResponse.responseTypes.ERROR };
      window.mpSuperTokenAuthenticator?.setSuperTokenValidation?.(false);
      // As the server rejection used to do (onCheckoutFail): a new session, the selection kept.
      window.mpSuperTokenTriggerHandler?.resetSuperTokenOnError?.(true);
      const message = window.wc_mercadopago_custom_checkout_params?.error_messages?.default;
      return {
        type: emitResponse.responseTypes.ERROR,
        messageContext: emitResponse.noticeContexts?.PAYMENTS,
        ...(typeof message === 'string' && message ? { message } : {}),
      };
    }
    controller.onFastPaymentsSubmitted();
  }

  return {
    type: emitResponse.responseTypes.SUCCESS,
    meta: {
      paymentMethodData: { ...window.mpHiddenInputDataFromBlocksCheckout, ...controller.paymentMethodData() },
    },
  };
};

const payWithFastPayments = async (controller, emitResponse) => {
  const attempt = controller.beginAttempt();
  try {
    return await finalizeFastPayments(controller, emitResponse, attempt);
  } catch (error) {
    if (!controller.isCurrentAttempt(attempt)) return { type: emitResponse.responseTypes.ERROR };
    controller.resetSubmission();
    controller.sendMetric('MP_CHO_PRO_FAST_PAYMENTS_FINALIZE_ERROR', error?.name || 'unknown');
    const message = controller.submissionErrorMessage('unavailable');
    return {
      type: emitResponse.responseTypes.ERROR,
      messageContext: emitResponse.noticeContexts?.PAYMENTS,
      ...(message ? { message } : {}),
    };
  }
};

// Total of the extension cart update that applied this block's discount/commission (minor units).
const feesAppliedAmount = (result, currency) => {
  try {
    const value = Number.parseInt(result?.totals?.total_price, 10);
    return Number.isInteger(value) ? formatCartAmount(value, currency, fastPayments.currency_ratio) : null;
  } catch (error) {
    return null;
  }
};

const updateCart = (props, fastPaymentsRef) => {
  const { eventRegistration, emitResponse } = props;
  const { onPaymentSetup, onCheckoutSuccess, onCheckoutFail } = eventRegistration;

  useEffect(() => {
    // The Fast Payments decision waits for this: until then the cart total carries the previous
    // row's discount/commission (FastPaymentsContent starts its controller before this effect).
    const owner = fastPaymentsRef.current;
    const reportFees = (amount) => {
      if (owner && fastPaymentsRef.current === owner) owner.onFeesApplied(amount);
    };
    Promise.resolve(addDiscountAndCommission(extensionCartUpdate, paymentMethodName))
      .then((result) => reportFees(feesAppliedAmount(result, props.billing?.currency)))
      .catch(() => reportFees(null));

    const unsubscribe = onPaymentSetup(async () => {
      const controller = fastPaymentsRef.current;
      controller?.resetSubmission();
      const error = controller?.submissionError?.();
      if (error) {
        const message = controller.submissionErrorMessage(error);
        return {
          type: emitResponse.responseTypes.ERROR,
          messageContext: emitResponse.noticeContexts?.PAYMENTS,
          ...(message ? { message } : {}),
        };
      }
      if (controller?.shouldPayWithFastPayments()) {
        return payWithFastPayments(controller, emitResponse);
      }

      controller?.onCheckoutProSubmitted();
      return {
        type: emitResponse.responseTypes.SUCCESS,
        meta: {
          paymentMethodData: {...window.mpHiddenInputDataFromBlocksCheckout},
        },
      };
    });

    return () => {
      removeDiscountAndCommission(extensionCartUpdate, paymentMethodName);
      return unsubscribe();
    };
  }, [onPaymentSetup]);

  useEffect(() => {

    const unsubscribe = onCheckoutSuccess(async (checkoutResponse) => {
      const processingResponse = checkoutResponse.processingResponse;
      const paymentDetails = processingResponse?.paymentDetails;

      // A saved method paid through the Custom gateway may require 3DS, as in the card block.
      const controller = fastPaymentsRef.current;
      if (controller?.state.handingOff && paymentDetails?.three_ds_flow) {
        const threeDSHandler = window.mpCustomCheckoutHandler?.threeDSHandler;
        const failThreeDs = (message) => {
          controller.resetSubmission();
          return {
            type: emitResponse.responseTypes.FAIL,
            messageContext: emitResponse.noticeContexts.PAYMENTS,
            ...(message ? { message } : {}),
          };
        };

        // Without the card handler the challenge cannot run: fail instead of leaving it pending.
        if (typeof threeDSHandler?.load3DSFlow !== 'function') {
          sendMetric("MP_CHO_PRO_FAST_PAYMENTS_3DS_UNAVAILABLE", 'blocks', 'mp_checkout_pro_fast_payments');
          return failThreeDs();
        }

        let onCompleted;
        const threeDsPromise = new Promise((resolve, reject) => {
          onCompleted = (e) => {
            if (e.detail.error) {
              reject(e.detail.error);
            }
            resolve();
          };
          window.addEventListener('completed_3ds', onCompleted, { once: true });
        });

        threeDSHandler.load3DSFlow(paymentDetails.last_four_digits);

        // Closing the modal removes it without `completed_3ds`: end the challenge as a failure too.
        const cancelled = new Promise((resolve, reject) => {
          document.querySelector('#mp-3ds-modal-close')?.addEventListener('click', () => {
            window.removeEventListener('completed_3ds', onCompleted);
            reject(window.wc_mercadopago_custom_checkout_params?.threeDsText?.message_close);
          }, { once: true });
        });

        return Promise.race([threeDsPromise, cancelled])
          .then(() => ({ type: emitResponse.responseTypes.SUCCESS }))
          .catch((error) => failThreeDs(error));
      }

      sendMetric("MP_BASIC_BLOCKS_SUCCESS", processingResponse.paymentStatus, targetName,
        controller?.state.attempt?.telemetry ?? controller?.telemetryContext?.() ?? { checkout_row: 'chopro', ab_variant: 'not_available' });
      return { type: emitResponse.responseTypes.SUCCESS };
    });

    return () => unsubscribe();
  }, [onCheckoutSuccess]);

  useEffect(() => {
    const unsubscribe = onCheckoutFail(checkoutResponse => {
      if (typeof MPCheckoutErrorDispatcher !== 'undefined') {
        MPCheckoutErrorDispatcher.dispatchEventWhenBlocksCheckoutErrorOccurred(checkoutResponse);
      }

      const processingResponse = checkoutResponse.processingResponse;
      const controller = fastPaymentsRef.current;
      sendMetric("MP_BASIC_BLOCKS_ERROR", processingResponse.paymentStatus, targetName,
        controller?.state.attempt?.telemetry ?? controller?.telemetryContext?.() ?? { checkout_row: 'chopro', ab_variant: 'not_available' });
      if (controller?.state.handingOff) {
        // Same recovery as the card block: the saved methods stay, with the selection kept.
        controller.resetSubmission();
        window.mpSuperTokenTriggerHandler?.resetSuperTokenOnError(true);
        return {
          type: emitResponse.responseTypes.FAIL,
          messageContext: emitResponse.noticeContexts.PAYMENTS,
          message: processingResponse?.paymentDetails?.message,
        };
      }

      // A failed Checkout Pro submit: the block may still show the list if the buyer qualifies.
      controller?.resetSubmission();
      return {
        type: emitResponse.responseTypes.FAIL,
        messageContext: emitResponse.noticeContexts.PAYMENTS,
      };
    });

    return () => unsubscribe();
  }, [onCheckoutFail]);

};

const Label = () => {
  const feeTitle = decodeEntities(settings?.params?.fee_title || '');
  const text = `${defaultLabel} ${feeTitle}`;

  return (
    <RowImageSelect
      text={text}
      imgSrc={settings.params.icon}
      id="mp-checkout-pro-label"/>
  );
};

const cartAmount = (billing) => {
  try {
    return formatCartAmount(billing.cartTotal.value, billing.currency, fastPayments.currency_ratio);
  } catch (error) {
    return null;
  }
};


/**
 * Loading → the Fast Payments list (eligible buyer) or the regular Checkout Pro content. The host
 * is where the Super Token runtime renders the list; React never re-renders its inner markup.
 */
const FastPaymentsContent = ({ billing, controllerRef }) => {
  const rootRef = useRef(null);
  const amount = cartAmount(billing);
  const email = billing?.billingAddress?.email ?? '';

  useEffect(() => {
    const controller = new MPCheckoutProFastPaymentsBlocks({
      win: window,
      doc: document,
      params: fastPayments,
      root: rootRef.current,
    });
    controllerRef.current = controller;
    controller.start({ amount, email, feesApplied: false });

    return () => {
      controller.destroy();
      controllerRef.current = null;
    };
  }, []);

  useEffect(() => {
    controllerRef.current?.setAmount(amount);
  }, [amount]);

  useEffect(() => {
    controllerRef.current?.setEmail(email);
  }, [email]);

  return (
    <div ref={rootRef} className="mp-fp-cho-pro-blocks">
      <div className="mp-fp-cho-pro-loader" role="status" aria-live="polite">
        <svg className="spinner-card-form" viewBox="0 0 50 50" aria-hidden="true">
          <circle className="spinner-path" cx="25" cy="25" r="20" fill="none" strokeWidth="3"></circle>
        </svg>
        <span className="mp-fp-cho-pro-loader__text">{fastPayments.loading_text}</span>
      </div>
      <div className="mp-fp-cho-pro-blocks__checkout-pro" dangerouslySetInnerHTML={{ __html: settings.params.content }} />
      <div
        className="mp-fp-cho-pro-blocks__host"
        data-fp-cho-pro-host=""
        dangerouslySetInnerHTML={{ __html: `<div id="mp-checkout-super-token-root">${fastPayments.host}</div>` }}
      />
    </div>
  );
};

const Content = (props) => {
  const fastPaymentsRef = useRef(null);
  updateCart(props, fastPaymentsRef);

  if (fastPayments.enabled && !props.isEditor) {
    return <FastPaymentsContent billing={props.billing} controllerRef={fastPaymentsRef} />;
  }

  return (
    <div dangerouslySetInnerHTML={{ __html: settings.params.content }} />
  );

};

const mercadopagoPaymentMethod = {
  name: paymentMethodName,
  label: <Label />,
  content: <Content />,
  edit: <Content isEditor />,
  canMakePayment: () => true,
  ariaLabel: defaultLabel,
  supports: {
    features: settings?.supports ?? [],
  },
};

registerPaymentMethod(mercadopagoPaymentMethod);
