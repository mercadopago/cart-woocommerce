/* globals wc_mercadopago_custom_checkout_params, wc_mercadopago_custom_card_form_params, MercadoPago, CheckoutPage, jQuery, MPCheckoutFieldsDispatcher, sendMetric, MPCardFormErrorCodes, CARD_VALIDATION_REASON_BY_CODE */
// eslint-disable-next-line no-unused-vars, @typescript-eslint/no-unused-vars
class MPCardForm {
    TIMEOUT_TO_WAIT_INIT_CARD_FORM = 10000;

    static LOAD_SPINNER_FADE_OUT_DELAY = 800;

    // A closer waits for the Super Token load it shares the spinner with, at most 30 s (the cap of
    // the Super Token coordinator) of elapsed time, so throttled timers cannot stretch the wait.
    static SUPER_TOKEN_LOAD_POLL_INTERVAL = 100;

    static SUPER_TOKEN_LOAD_MAX_WAIT = 30000;

    constructor() {
        this.form = null;
        this.formMounted = false;
        this.mpFormId = 'checkout';
        this.amount = null;
        this.onReadyDebounce = null;
        this.fields = null;
        this.initCardFormTimeoutReference = null;
        this.isLoading = false;
        this.dispatcherMissingReported = false;
        this.hasFiredCheckoutOpenedEvent = false;
        this.hasReportedAmountTrackingDropped = false;
        this.lastTrackedAmount = null;
        this.cardBinIsValid = true;
        this.cardNumberValidity = null;
        this.cardNumberValidityMessage = null;
        this.cardBinInvalidMessage = null;
        this.lastVerdictBin = null;
        this.currentBin = null;

        this.sendMelidataTimeToLoadMetric();
    }

    async initCardForm(amount = this.getAmount()) {
        this.amount = amount;
        this.cardNumberFilledValidator = false;

        this.stabilizeZeroDollarInitialCitInstallments();

        this.dispatchCheckoutAmountEvent(amount);

        if (!window.mpSdkInstance) {
            const mp = new MercadoPago(wc_mercadopago_custom_checkout_params.public_key, {
                locale: wc_mercadopago_custom_checkout_params.locale,
            });

            window.mpSdkInstance = mp;
            document.dispatchEvent(new CustomEvent('mp_sdk_instance_ready'));
        }

        // Without the card fields (Fast Payments in the Mercado Pago row, card row off) the SDK mount
        // fails, and the SDK then returns that failed instance to every later cardForm() of the page.
        if (!this.hasCardFields()) return undefined;

        return new Promise((resolve, reject) => {
            this.createTimeoutToWaitInitCardForm(reject);

            this.form = window.mpSdkInstance.cardForm({
                amount: amount,
                iframe: true,
                form: this.getCardFormConfig(),
                callbacks: this.getCardFormCallbacks(resolve, reject)
            })
        }).then(() => {
            this.clearTimeoutToWaitInitCardForm();
            this.sendMetric('MP_CARDFORM_SUCCESS', 'Security fields loaded', 'mp_custom_checkout_security_fields_client');
            CheckoutPage.verifyCardholderNameOnFocus();
            CheckoutPage.clearDocumentLabelErrorOnInput();
            // onReady only fires once every field is mounted, so the iframes exist.
            CheckoutPage.setSecureFieldInstructions();
        })
        .catch((error) => {
            this.clearTimeoutToWaitInitCardForm();
            const parsedError = this.handleCardFormErrors(error);
            this.sendMetric('MP_CARDFORM_ERROR', parsedError, 'mp_custom_checkout_security_fields_client');
            console.error('Mercado Pago cardForm error: ', parsedError);
        });
    }

    hasCardFields() {
        return !!document.getElementById(this.getCardFormConfig().cardNumber.id);
    }

    createTimeoutToWaitInitCardForm(reject = () => {}) {
      this.initCardFormTimeoutReference = setTimeout(() => {
        this.removeLoadSpinner();
        reject(new Error(MPCardFormErrorCodes.INIT_CARD_FORM_TIMEOUT));
      }, this.TIMEOUT_TO_WAIT_INIT_CARD_FORM);
    }

    clearTimeoutToWaitInitCardForm() {
      clearTimeout(this.initCardFormTimeoutReference);
    }

    getCardFormConfig() {
        const baseStyle = {
            fontSize: '16px',
            height: '48px',
            padding: '14px',
            textAlign: 'left',
            fontFamily: 'Inter ',
            fontWeight: '400',
            placeholderColor: '#0000008C',
        };

        const baseCustomFonts = {
            src: 'https://fonts.googleapis.com/css2?family=Inter'
        };

        return {
            id: this.mpFormId,
            cardNumber: {
                id: 'form-checkout__cardNumber-container',
                placeholder: '1234 1234 1234 1234',
                style: baseStyle,
                customFonts: [baseCustomFonts],
                enableLuhnValidation: true
            },
            cardholderName: {
                id: 'form-checkout__cardholderName',
                placeholder: wc_mercadopago_custom_checkout_params.placeholders['cardholderName'],
            },
            cardExpirationDate: {
                id: 'form-checkout__expirationDate-container',
                placeholder: wc_mercadopago_custom_checkout_params.placeholders['cardExpirationDate'],
                mode: 'short',
                style: baseStyle,
                customFonts: [baseCustomFonts]
            },
            securityCode: {
                id: 'form-checkout__securityCode-container',
                placeholder: wc_mercadopago_custom_card_form_params.security_code_placeholder_text_3_digits,
                style: baseStyle,
                customFonts: [baseCustomFonts]
            },
            identificationType: {
                id: 'form-checkout__identificationType',
            },
            identificationNumber: {
                id: 'form-checkout__identificationNumber',
            },
            issuer: {
                id: 'form-checkout__issuer',
                placeholder: wc_mercadopago_custom_checkout_params.placeholders['issuer'],
            },
            installments: {
                id: 'form-checkout__installments',
                placeholder: wc_mercadopago_custom_checkout_params.placeholders['installments'],
            },
        };
    }

    getCardFormCallbacks(resolve, reject) {
        return {
            onReady: (fields) => {
                this.fields = fields;
                this.cardBinIsValid = true;
                this.cardNumberValidity = null;
                this.cardNumberValidityMessage = null;
                this.cardBinInvalidMessage = null;
                this.lastVerdictBin = null;
                this.currentBin = null;
                this.setupSecureFieldsStylesAndAddListeners();
                resolve();
            },
            onFormMounted: (error) => {
                // The SDK also calls this when the mount failed; unmount() throws in that case.
                this.formMounted = !error;
                document.dispatchEvent(new CustomEvent('mp_card_form_mounted'));
                resolve();

                if (error) {
                    this.sendMetric('MP_CARDFORM_MOUNT_ERROR', error?.message || 'unknown', 'mp_custom_checkout_security_fields_client');
                }
            },
            onFormUnmounted: (error) => {
                this.formMounted = false;
                CheckoutPage.clearInputs();
                this.stabilizeZeroDollarInitialCitInstallments();
                resolve();

                if (error) {
                    this.sendMetric('MP_CARDFORM_UNMOUNT_ERROR', error?.message || 'unknown', 'mp_custom_checkout_security_fields_client');
                }
            },
            onInstallmentsReceived: (error, installments) => {
                const isExpectedZeroDollarInstallmentsResult = this.isZeroDollarInitialCitContext()
                    && (!error || error?.message?.includes('payer_costs'));

                if (isExpectedZeroDollarInstallmentsResult) {
                    this.stabilizeZeroDollarInitialCitInstallments();
                    return;
                }

                if (error) {
                    const messages = wc_mercadopago_custom_checkout_params.error_messages;
                    this.addErrorAlert(messages.installments[error.message] ?? messages.default);
                    console.warn('Installments handling error: ', error);
                    return;
                }

                CheckoutPage.setChangeEventOnInstallments(installments);
            },
            onCardTokenReceived: (error) => {
                if (error) {
                    console.error('Token handling error: ', error);
                    return;
                }
            },
            onBinChange: (bin) => {
                // onBinChange fires ~200ms before onPaymentMethodsReceived, with the raw BIN string.
                // On a BIN change a fresh verdict is on the way, so clear the previous (now stale) card-number error and residual payment method id optimistically instead of waiting for it — mirrors the optimistic reset in onReady. Editing within the same BIN (or Super Token, which owns the shared field) keeps them. See docs/agent/traps.md.
                const value = typeof bin === 'string' ? bin : (bin && bin.bin) || '';
                this.currentBin = value;
                if (value && value !== this.lastVerdictBin) {
                    this.cardBinIsValid = true;
                    this.cardBinInvalidMessage = null;
                    CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'remove', 'mp-error');
                    CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'none');
                    if (document.querySelector('#mp_checkout_type')?.value !== 'super_token') {
                        CheckoutPage.setValueOn('paymentMethodId', '');
                    }
                }
            },
            onPaymentMethodsReceived: (error, paymentMethods) => {
                // Record the BIN this verdict is for, so onBinChange can tell a real BIN change from an edit within the same BIN (which must keep the current error state — see traps.md).
                this.lastVerdictBin = this.currentBin;
                if (error) {
                    console.error('Payment methods handling error: ', error);
                    this.cardBinIsValid = false;
                    const isInvalidBin = error?.message?.includes(MPCardFormErrorCodes.NO_PAYMENT_METHODS_FOUND)
                        || error?.toString?.().includes(MPCardFormErrorCodes.NO_PAYMENT_METHODS_FOUND);
                    // invalid-BIN gate has no SDK code (plain Error) — carry the error's own message
                    // (minus the SDK prefix), or 'unknown error message' when the error has no message.
                    this.cardBinInvalidMessage = (error?.message || '').replace('MercadoPago.js - ', '') || 'unknown error message';
                    CheckoutPage.clearCardState();
                    this.stabilizeZeroDollarInitialCitInstallments();
                    const helperMsg = CheckoutPage.getHelperMessage('cardNumber');
                    if (helperMsg) {
                        helperMsg.innerHTML = isInvalidBin
                            ? wc_mercadopago_custom_checkout_params.input_helper_message?.cardNumber?.invalid_value
                                ?? wc_mercadopago_custom_checkout_params.input_helper_message?.cardNumber?.invalid_length
                                ?? ''
                            : wc_mercadopago_custom_checkout_params.input_helper_message?.cardNumber?.invalid_length
                                ?? '';
                    }
                    CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'add', 'mp-error');
                    CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'flex');
                    return;
                }
                try {
                    if (paymentMethods) {
                        this.cardBinIsValid = true;
                        CheckoutPage.clearInputs();
                        const paymentMethod = paymentMethods[0];

                        CheckoutPage.setValueOn('paymentMethodId', paymentMethod.id);
                        CheckoutPage.setCvvConfig(paymentMethod.settings[0].security_code);
                        CheckoutPage.setImageCard(paymentMethod.secure_thumbnail || paymentMethod.thumbnail, paymentMethod.name);
                        // Amex changes both digit counts.
                        CheckoutPage.setSecureFieldInstructions(
                            paymentMethod.settings[0].card_number?.length,
                            paymentMethod.settings[0].security_code?.length
                        );
                        const additionalInfo = CheckoutPage.loadAdditionalInfo(paymentMethod.additional_info_needed);
                        CheckoutPage.additionalInfoHandler(additionalInfo);
                        CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'remove', 'mp-error');
                        CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'none');
                        CheckoutPage.setDisplayOfError('mpCardholderNameInputLabel', 'remove', 'mp-label-error');
                        CheckoutPage.setDisplayOfError('mpDocumentInputLabel', 'remove', 'mp-label-error');
                        CheckoutPage.setDisplayOfInputHelper('mp-card-holder-name', 'none');
                        CheckoutPage.setDisplayOfInputHelperInfo('mp-card-holder-name', 'flex');
                        CheckoutPage.shouldEnableInstallmentsComponent(paymentMethod.payment_type_id);
                        this.stabilizeZeroDollarInitialCitInstallments();
                    } else {
                        this.cardBinIsValid = false;
                        CheckoutPage.clearCardState();
                        this.stabilizeZeroDollarInitialCitInstallments();
                        CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'add', 'mp-error');
                        CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'flex');
                    }
                } catch (err) {
                    if (err) {
                        console.error('Payment methods handling error: ', err);
                        return;
                    }
                    this.cardBinIsValid = false;
                    CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'add', 'mp-error');
                    CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'flex');
                }
            },
            onSubmit: (event) => {
                event.preventDefault();
            },
            onValidityChange: (error, field) => {
                if (field === 'cardNumber') {
                    this.cardNumberFilledValidator = true;
                    if (error && !error[0]) {
                        if (typeof sendMetric === 'function') {
                            sendMetric('MP_CUSTOM_CHECKOUT_CARD_VALIDATION_BLOCKED', 'unexpected_error_format',
                                'mp_custom_card_validation', { reason: 'unexpected_error_format' });
                        }
                        this.cardNumberValidity = null;
                        this.cardNumberValidityMessage = null;
                        return;
                    }
                    this.cardNumberValidity = error ? error[0].code : null;
                    this.cardNumberValidityMessage = error ? error[0].message : null;
                }

                if (error) {
                    let helper_message = CheckoutPage.getHelperMessage(field);
                    let message = wc_mercadopago_custom_checkout_params.input_helper_message[field][error[0].code];

                    if (helper_message) {
                        if (message) {
                            helper_message.innerHTML = message;
                        } else {
                            helper_message.innerHTML = wc_mercadopago_custom_checkout_params.input_helper_message[field]['invalid_length'];
                        }
                    }

                    if (field === 'cardNumber') {
                        // Only the empty state (invalid_type) resets the derived fields; a Luhn failure (invalid_value) keeps a valid BIN, so preserve installments/issuer.
                        if (error[0].code === 'invalid_type') {
                            const isSuperToken = document.querySelector('#mp_checkout_type')?.value === 'super_token';
                            CheckoutPage.setBackground('fcCardNumberContainer', 'no-repeat #fff');
                            CheckoutPage.removeAdditionFields(!isSuperToken);
                            CheckoutPage.clearInputs();
                            this.stabilizeZeroDollarInitialCitInstallments();
                        }
                        if (!CheckoutPage.cardholderNameHasError()) {
                            CheckoutPage.setDisplayOfInputHelperInfo('mp-card-holder-name', 'flex');
                        }
                    }

                    let containerField = CheckoutPage.findContainerField(field);
                    CheckoutPage.setDisplayOfError(containerField, 'add', 'mp-error');

                    if (field === 'cardholderName') {
                        CheckoutPage.verifyCardholderName();
                    }

                    return CheckoutPage.setDisplayOfInputHelper(CheckoutPage.inputHelperName(field), 'flex');
                }

                if (field === 'cardholderName' && !CheckoutPage.verifyCardholderName()) {
                   return;
                }

                if (field === 'cardNumber' && !this.cardBinIsValid) {
                    return;
                }

                let containerField = CheckoutPage.findContainerField(field);
                CheckoutPage.setDisplayOfError(containerField, 'removed', 'mp-error');

                return CheckoutPage.setDisplayOfInputHelper(CheckoutPage.inputHelperName(field), 'none');
            },
            onError: (errors) => {
                const hasOnlyExpectedZeroDollarInstallmentsErrors = this.isZeroDollarInitialCitContext()
                    && errors.length > 0
                    && errors.every((error) => error?.message?.includes('payer_costs'));

                // The zero-dollar installments TypeError can also reach this global callback.
                // Ignore only that isolated SDK failure here; all other errors keep the
                // existing holder-name validation path.
                if (!hasOnlyExpectedZeroDollarInstallmentsErrors) {
                    CheckoutPage.verifyCardholderName();
                }

                errors.forEach((error) => {
                    this.removeBlockOverlay();

                    if (error.message.includes(MPCardFormErrorCodes.TIMED_OUT)) {
                        return reject(error);
                    } else if (error.message.includes('cardNumber')) {
                        CheckoutPage.setDisplayOfError('fcCardNumberContainer', 'add', 'mp-error');
                        return CheckoutPage.setDisplayOfInputHelper('mp-card-number', 'flex');
                    } else if (error.message.includes('cardholderName')) {
                        CheckoutPage.setDisplayOfError('fcCardholderName', 'add', 'mp-error');
                        CheckoutPage.setDisplayOfInputHelperInfo('mp-card-holder-name', 'none');
                        CheckoutPage.setDisplayOfError('mpCardholderNameInputLabel', 'add', 'mp-label-error');
                        return CheckoutPage.setDisplayOfInputHelper('mp-card-holder-name', 'flex');
                    } else if (error.message.includes('expirationMonth') || error.message.includes('expirationYear')) {
                        CheckoutPage.setDisplayOfError('fcCardExpirationDateContainer', 'add', 'mp-error');
                        return CheckoutPage.setDisplayOfInputHelper('mp-expiration-date', 'flex');
                    } else if (error.message.includes('securityCode')) {
                        if (error.message.includes(MPCardFormErrorCodes.SECURITY_CODE_INVALID_NUMBER) || error.message.includes(MPCardFormErrorCodes.SECURITY_CODE_INVALID_LENGTH)) {
                            CheckoutPage.setDisplayOfInputHelperMessage('mp-security-code', wc_mercadopago_custom_checkout_params.input_helper_message.securityCode.invalid_length);
                        } else {
                            CheckoutPage.setDisplayOfInputHelperMessage('mp-security-code', wc_mercadopago_custom_checkout_params.input_helper_message.securityCode.invalid_type);
                        }
                        CheckoutPage.setDisplayOfError('fcSecurityNumberContainer', 'add', 'mp-error');
                        return CheckoutPage.setDisplayOfInputHelper('mp-security-code', 'flex');
                    } else if (error.message.includes('identificationNumber')) {
                        CheckoutPage.setDisplayOfError('fcIdentificationNumberContainer', 'add', 'mp-error');
                        return CheckoutPage.setDisplayOfInputHelper('mp-doc-number', 'flex');
                    } else {
                        return reject(error);
                    }
                });
            },
        };
    }

    scrollToCardForm() {
      const cardFormContainer = document.querySelector('#mp-checkout-custom-root.mp-checkout-container');
      if (!cardFormContainer) return;

      cardFormContainer.scrollIntoView({ behavior: 'smooth' });
    }

    getCardValidationReason() {
        const mappedReason = CARD_VALIDATION_REASON_BY_CODE[this.cardNumberValidity];
        if (mappedReason) {
            return mappedReason;
        }
        if (this.cardBinIsValid === false) {
            return 'invalid_bin';
        }
        return this.cardNumberValidity || 'empty_field';
    }

    // Raw SDK verdict for the card number as `code:message` for observability alongside the classified reason.
    // The invalid-BIN case has no SDK code (it is a plain Error), so it carries just the (bounded) message.
    getCardValidationDetail() {
        if (this.cardNumberValidity) {
            return this.cardNumberValidityMessage
                ? `${this.cardNumberValidity}:${this.cardNumberValidityMessage}`
                : this.cardNumberValidity;
        }
        if (this.cardBinIsValid === false) {
            return this.cardBinInvalidMessage || 'invalid_bin';
        }
        return '';
    }

    getAmount() {
        const amountElement = document.getElementById('mp-amount');

        if (!amountElement) {
            return this.amount;
        }

        const amount = parseFloat(amountElement.value.replace(',', '.'));
        return String(amount);
    }

    isZeroDollarInitialCitContext() {
        const amountElement = document.getElementById('mp-amount');
        const checkoutType = document.querySelector('#mp_checkout_type')?.value;
        const rawAmount = this.amount;

        // This is only a client-side UX exception. The server-derived flag narrows it
        // to the initial CIT route; the backend remains authoritative for amount/installments.
        if (
            checkoutType !== 'custom'
            || amountElement?.dataset.mpCitInitialContext !== 'true'
            || (typeof rawAmount !== 'string' && typeof rawAmount !== 'number')
            || (typeof rawAmount === 'string' && rawAmount.trim() === '')
        ) {
            return false;
        }

        const amount = Number(rawAmount);
        return Number.isFinite(amount) && amount === 0;
    }

    stabilizeZeroDollarInitialCitInstallments() {
        if (!this.isZeroDollarInitialCitContext()) {
            return false;
        }

        CheckoutPage.setZeroDollarInitialCitInstallmentsState();
        return true;
    }

    formatTrackingAmount(amount = '') {
        const rawValue = String(amount ?? '').replace(/[^\d.,]/g, '');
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

        const value = parseFloat(normalizedValue);
        return isNaN(value) ? null : value.toFixed(2);
    }

    reportAmountTrackingDroppedOnce(eventOrigin, error) {
        if (this.hasReportedAmountTrackingDropped) return;
        this.hasReportedAmountTrackingDropped = true;
        this.sendMetric(
            'true',
            `melidataReady rejected on ${eventOrigin}: ${error?.message || 'unknown error'}`,
            'mp_checkout_amount_tracking_dropped'
        );
    }

    emitWhenMelidataReady(eventName, detail) {
        const melidataReady = window.melidataReady;

        if (!melidataReady || typeof melidataReady.then !== 'function') {
            this.reportAmountTrackingDroppedOnce(eventName, new Error('melidataReady is not a Promise'));
            return;
        }

        melidataReady
            .then(() => document.dispatchEvent(new CustomEvent(eventName, { detail })))
            .catch((error) => this.reportAmountTrackingDroppedOnce(eventName, error));
    }

    dispatchCheckoutAmountEvent(rawAmount) {
        const amount = this.formatTrackingAmount(rawAmount);
        const previousAmount = this.lastTrackedAmount;

        if (!this.hasFiredCheckoutOpenedEvent) {
            this.hasFiredCheckoutOpenedEvent = true;
            this.lastTrackedAmount = amount;
            this.emitWhenMelidataReady('mp_checkout_opened', { amount });
        } else if (previousAmount && previousAmount !== amount) {
            this.lastTrackedAmount = amount;
            this.emitWhenMelidataReady('mp_amount_changed', { amount, oldAmount: previousAmount });
        }
    }

    handleCardFormErrors(cardFormErrors) {
        if (cardFormErrors.length) {
            const errors = [];
            cardFormErrors.forEach((e) => {
                errors.push(e.description || e.message);
            });

            return errors.join(',');
        }

        return cardFormErrors.description || cardFormErrors.message;
    }

    sendMetric(action, label, target) {
        if (typeof window.sendMetric === 'function') {
            window.sendMetric(action, label, target);
        }
    }

    isClassicCheckout() {
        return !!document.querySelector('.payment_method_woo-mercado-pago-custom');
    }

    startLoadingOnClassicCheckout() {
        jQuery('form.checkout')?.block({
            message: null,
            overlayCSS: {
                background: '#fff',
                opacity: 0.6
            }
        });
    }

    stopLoadingOnClassicCheckout() {
        jQuery('form.checkout')?.unblock();
    }

    getMelidataReadyPromise() {
        if (!window.melidataReady) {
            return Promise.reject(new Error('melidataReady is undefined'));
        }
        return window.melidataReady;
    }

    suppressSuperTokenLoadingTelemetry() {
        const form = document.querySelector('form#order_review') || document.querySelector('form.checkout');
        const selectedMethod = form?.querySelector('input[name="payment_method"]:checked');
        // The card handler can run before CHO Pro updates the presentation marker.
        if (selectedMethod?.value === 'woo-mercado-pago-custom') return false;
        const host = document.querySelector('div.payment_box.payment_method_woo-mercado-pago-custom[data-mp-fast-payments-presentation], [data-fp-cho-pro-host] > [data-mp-fast-payments-presentation]');
        const presentation = host?.getAttribute('data-mp-fast-payments-presentation');
        return presentation === 'pending' || presentation === 'super_token_cho_pro' || presentation === 'cho_pro';
    }

    createLoadSpinner() {
        // A spinner reopened during the previous fade-out must not be hidden by that fade-out.
        clearTimeout(this.loadSpinnerFadeOut);
        this.loadSpinnerFadeOut = null;
        if (this.isLoading) return;

        const customContainer = document.querySelector('#mp-checkout-custom-root.mp-checkout-container');
        const loadSpinner = document.querySelector('.mp-checkout-custom-load');

        this.isLoading = true;
        const loadingTelemetry = { suppressed: this.suppressSuperTokenLoadingTelemetry() };
        this.loadingTelemetry = loadingTelemetry;
        customContainer?.classList.add('mp-hidden');
        customContainer?.classList.add('mp-display-none');
        loadSpinner?.classList.remove('mp-hidden');
        loadSpinner?.classList.remove('mp-display-none');

        const dateNowInMilliseconds = Date.now();
        const melidataWasReady = !!window.melidata;

        this.getMelidataReadyPromise()
          .then(() => {
            if (loadingTelemetry.suppressed) return;
            if (!melidataWasReady) {
              const durationInSeconds = Math.round((Date.now() - dateNowInMilliseconds) / 10) / 100;
              sendMetric(durationInSeconds, 'time in seconds waiting for melidata client at loading start', 'mp_custom_checkout_melidata_load_start_delay');
            }
            document.dispatchEvent(new CustomEvent('mp_super_token_loading_start', { detail: { dateNowInMilliseconds } }));
          })
          .catch((error) => {
            sendMetric('MP_MELIDATA_CLIENT_UNDEFINED', `Loading started but melidata client failed to load: ${error?.message || 'unknown error'}`, 'mp_custom_checkout_melidata_client_undefined');
          });
    }

    /**
     * Closes the loading cycle. The Classic refresh, the Blocks cart update and the Super Token
     * e-mail reset share this spinner, so by default the close waits while a Super Token load is
     * still fetching: closing earlier shows the card form before the saved methods and reports the
     * cycle as `cho_custom`. Pass `{ immediate: true }` where the buyer must see a field error now.
     */
    removeLoadSpinner(options) {
        const loadingElement = document.querySelector('.mp-checkout-custom-load');
        const loadingIsVisible = loadingElement && window.getComputedStyle(loadingElement).display !== 'none';

        if (!this.isLoading && !loadingIsVisible) return;

        if (options?.immediate !== true && this.isLoading && this.isSuperTokenLoadPending()) {
            this.waitForSuperTokenLoadThenClose();
            return;
        }

        this.closeLoadSpinner();
    }

    isSuperTokenLoadPending() {
        return window.mpSuperTokenTriggerHandler?.isFetchingPaymentMethods === true;
    }

    waitForSuperTokenLoadThenClose() {
        // Every closer of the same cycle joins the wait already scheduled: one cycle, one close.
        if (this.superTokenLoadWait) return;

        let awaitedLoad = this.getSuperTokenLoadGeneration();
        let startedAt = Date.now();
        this.superTokenLoadWait = setInterval(() => {
            // A load that replaces the awaited one (another e-mail) gets its own deadline.
            const currentLoad = this.getSuperTokenLoadGeneration();
            if (currentLoad !== awaitedLoad) {
                awaitedLoad = currentLoad;
                startedAt = Date.now();
            }
            const pending = this.isSuperTokenLoadPending();
            const timedOut = pending && Date.now() - startedAt >= MPCardForm.SUPER_TOKEN_LOAD_MAX_WAIT;
            if (pending && !timedOut) return;

            if (timedOut) this.reportSuperTokenLoadWaitTimeout();
            // Any close stops this wait, so it only runs while its own cycle is open.
            this.closeLoadSpinner();
        }, MPCardForm.SUPER_TOKEN_LOAD_POLL_INTERVAL);
    }

    getSuperTokenLoadGeneration() {
        return window.mpSuperTokenTriggerHandler?.loadGeneration;
    }

    reportSuperTokenLoadWaitTimeout() {
        // The timeout exists to release the buyer: a telemetry failure must not keep the spinner open.
        try {
            if (typeof sendMetric === 'function') {
                sendMetric('MP_SUPER_TOKEN_LOAD_WAIT_TIMEOUT', 'removeLoadSpinner', 'mp_cardform_super_token_load_wait_timeout');
            }
        } catch {
            // Ignored: closing the spinner is what releases the buyer.
        }
    }

    stopWaitingForSuperTokenLoad() {
        clearInterval(this.superTokenLoadWait);
        this.superTokenLoadWait = null;
    }

    closeLoadSpinner() {
        // A wait left from this cycle must not close a cycle opened after this close.
        this.stopWaitingForSuperTokenLoad();
        const loadSpinner = document.querySelector('.mp-checkout-custom-load');

        // Only the call that closes an open cycle reports its end. A spinner still visible without
        // an open cycle (fade-out tail, out-of-sync state) is hidden, but has no start to pair with.
        const closesOpenCycle = this.isLoading;
        this.isLoading = false;
        // Read at the end of the fade-out: a Classic refresh can replace these nodes meanwhile.
        const onTransitionEnd = () => {
          const currentSpinner = document.querySelector('.mp-checkout-custom-load');
          const customContainer = document.querySelector('#mp-checkout-custom-root.mp-checkout-container');
          currentSpinner?.classList.add('mp-hidden');
          currentSpinner?.classList.add('mp-display-none');
          customContainer?.classList.remove('mp-hidden');
          customContainer?.classList.remove('mp-display-none');
        };

        if (window.mpSuperTokenTriggerHandler) {
          if (window.mpSuperTokenTriggerHandler.isSuperTokenPaymentMethodsLoaded()) {
            loadSpinner?.classList.add('mp-hidden');
          }
        } else if (typeof sendMetric === 'function') {
          sendMetric('MP_SUPER_TOKEN_TRIGGER_HANDLER_MISSING', 'removeLoadSpinner', 'mp_cardform_trigger_handler_missing');
        }

        // A later closer (the e-mail reset tail) keeps the running fade-out: restarting it would keep
        // the saved methods hidden longer. createLoadSpinner() cancels it when a cycle reopens.
        if (!this.loadSpinnerFadeOut) {
          this.loadSpinnerFadeOut = setTimeout(() => {
            this.loadSpinnerFadeOut = null;
            onTransitionEnd();
          }, MPCardForm.LOAD_SPINNER_FADE_OUT_DELAY);
        }

        const loadingTelemetry = this.loadingTelemetry;
        const suppressTelemetry = loadingTelemetry?.suppressed || (!loadingTelemetry && this.suppressSuperTokenLoadingTelemetry());
        this.loadingTelemetry = null;
        if (!closesOpenCycle || suppressTelemetry) return;

        const dateNowInMilliseconds = Date.now();
        const melidataWasReady = !!window.melidata;

        this.getMelidataReadyPromise()
          .then(() => {
            if (loadingTelemetry?.suppressed) return;
            if (!melidataWasReady) {
              const durationInSeconds = Math.round((Date.now() - dateNowInMilliseconds) / 10) / 100;
              sendMetric(durationInSeconds, 'time in seconds waiting for melidata client at loading end', 'mp_custom_checkout_melidata_load_end_delay');
            }
            document.dispatchEvent(new CustomEvent('mp_super_token_loading_end', { detail: { dateNowInMilliseconds } }));
          })
          .catch((error) => {
            sendMetric('MP_MELIDATA_CLIENT_UNDEFINED', `Loading ended but melidata client failed to load: ${error?.message || 'unknown error'}`, 'mp_custom_checkout_melidata_client_undefined');
          });

    }

    removeBlockOverlay() {
        if (jQuery('form#order_review').length > 0) {
            jQuery('.blockOverlay').css('display', 'none');
        }
    }

    addErrorAlert(message) {
        this.removeElementsByClass('woocommerce-NoticeGroup-checkout');
        jQuery(window.mpCheckoutForm).prepend(`
            <div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">
                <ul class="woocommerce-error" role="alert">
                    <li>${message}<li>
                </ul>
            </div>
        `);
        window.scrollTo(0, 0);
    }

    removeElementsByClass(className) {
        const elements = document.getElementsByClassName(className);
        while (elements.length > 0) {
            elements[0].parentNode.removeChild(elements[0]);
        }
    }

    setupSecureFieldsStylesAndAddListeners() {
        if (!this.fields) {
            return;
        }

        if (typeof MPCheckoutFieldsDispatcher === 'undefined' && typeof sendMetric === 'function' && !this.dispatcherMissingReported) {
            sendMetric('MP_CHECKOUT_FIELDS_DISPATCHER_MISSING', 'setupSecureFieldsStylesAndAddListeners', 'mp_checkout_init_error');
            this.dispatcherMissingReported = true;
        }

        const secureFieldsConfiguration = [
            {
                field: this.fields.cardNumber,
                fieldName: 'cardNumber',
                containerId: 'form-checkout__cardNumber-container',
                focusEventName: 'card_number_focused',
                blurEventName: 'card_number_filled',
                validator: () => this.cardNumberFilledValidator
            },
            {
                field: this.fields.expirationDate,
                containerId: 'form-checkout__expirationDate-container'
            },
            {
                field: this.fields.securityCode,
                containerId: 'form-checkout__securityCode-container'
            }
        ];

        for (const config of secureFieldsConfiguration) {
            if (!config.field || typeof config.field.on !== 'function') {
              continue;
            }

            // sdk listener functions will only run once, so we need to do both things, add the css class and dispatch the events
            config.field.on('focus', () => {
                this.addOrRemoveCssClass(
                  config.containerId,
                  'mp-checkout-custom-card-form-focus',
                  'add'
                );

                if(config.focusEventName && typeof MPCheckoutFieldsDispatcher !== 'undefined') {
                  MPCheckoutFieldsDispatcher.addEventListenerDispatcher(
                    null,
                    "focus",
                    config.focusEventName,
                    {
                      onlyDispatch: true
                    }
                  );
                }
            });

            config.field.on('blur', () => {
                let isValid = false;
                this.addOrRemoveCssClass(
                  config.containerId,
                  'mp-checkout-custom-card-form-focus'
                );

                if(config.validator) {
                  if (typeof config.validator === 'function') {
                    isValid = config.validator();
                  } else {
                    isValid = config.validator;
                  }
                }

                if(config.blurEventName && isValid && typeof MPCheckoutFieldsDispatcher !== 'undefined') {
                  MPCheckoutFieldsDispatcher.addEventListenerDispatcher(
                    null,
                    "blur",
                    config.blurEventName,
                    {
                      onlyDispatch: true
                    }
                  );

                  if(config.fieldName) {
                    this.updateFieldValidator(config.fieldName);
                  }
                }
            });
        }
    }

    addOrRemoveCssClass(element, className, action = 'remove') {
      const input = document.getElementById(element);
      input?.classList[action === 'add' ? 'add' : 'remove'](className);
    }

    updateFieldValidator(fieldName) {
      if(fieldName !== 'cardNumber') return;
      this.cardNumberFilledValidator = false;
    }

    sendMelidataTimeToLoadMetric() {
      const startTime = Date.now();

      const interval = setInterval(() => {
        if (window.melidata) {
          clearInterval(interval);

          const endTime = Date.now();
          const durationInSeconds = (endTime - startTime) / 1000;

          sendMetric(
            durationInSeconds,
            'time in seconds to load melidata client',
            'mp_custom_checkout_melidata_time_to_load',
          );
        }
      }, 100);

      setTimeout(() => {
        clearInterval(interval);
      }, 20000); // 20 seconds
    }
}
