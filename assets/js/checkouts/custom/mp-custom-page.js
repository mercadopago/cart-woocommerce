/* globals wc_mercadopago_custom_checkout_params, wc_mercadopago_custom_page_params, CheckoutElements, sendMetric */

const CheckoutPage = {
  installmentsEnabled: false,
  INSTALLMENTS_SELECT_PLACHOLDER_TEXT: wc_mercadopago_custom_page_params.installments_select_placeholder_text,
  TAX_TYPES: {
    cft: { key: 'CFT_', label: 'CFTEA', bold: true },
    tna: { key: 'TNA_', label: 'TNA', bold: false },
    tea: { key: 'TEA_', label: 'TEA', bold: false },
  },

  // Error class -> what exposes it to screen readers. sdkField means the control
  // is inside the SDK iframe, so validity is pushed through the SDK instead.
  A11Y_ERROR_TARGETS: {
    fcCardholderName: {
      control: 'fcCardholderName',
      describedBy: 'mp-card-holder-name-helper',
      describedByDefault: 'mp-card-holder-name-helper-info',
      // Kept in every state: describedby displaces the placeholder — see traps.md.
      describedByAlways: 'mp-card-holder-name-example',
    },
    // No describedBy: InputDocument owns this field's description (per-instance ids).
    // The control is the visible input, not the hidden value field — see traps.md.
    fcIdentificationNumberContainer: {
      control: 'fcIdentificationNumberInput',
    },
    // Cross-origin control: the SDK carries aria-invalid, the container carries the
    // message — see traps.md.
    fcCardNumberContainer: { sdkField: 'cardNumber', describedBy: 'mp-card-number-helper' },
    fcCardExpirationDateContainer: { sdkField: 'cardExpirationDate', describedBy: 'mp-expiration-date-helper' },
    fcSecurityNumberContainer: { sdkField: 'securityCode', describedBy: 'mp-security-code-helper' },
  },

  setElementDisplay(element, operator) {
    const elementToSet = document.querySelector(CheckoutElements[element]);
    if (!elementToSet) return;

    elementToSet.style.display = operator;
  },

  setText(element, text) {
    const elementToSet = document.querySelector(CheckoutElements[element]);
    if (!elementToSet) return;

    elementToSet.innerHTML = text;
  },

  setValueOn(element, value) {
    const elementToSet = document.querySelector(CheckoutElements[element]);
    if (!elementToSet) return;

    elementToSet.value = value;
  },

  setBackground(element, background) {
    const elementToSet = document.querySelector(CheckoutElements[element]);
    if (!elementToSet) return;

    elementToSet.style.setProperty('background', background, 'important');
  },

  setImageCard(secureThumbnail, cardName) {
    const cardNumberContainer = document.querySelector(CheckoutElements.fcCardNumberContainer);
    if (!cardNumberContainer) return;

    cardNumberContainer.style.setProperty('--card-brand-icon', `url(${secureThumbnail})`, 'important');
    cardNumberContainer.classList.add('mp-card-icon-detected');
    this.announceDetectedCard(cardName);
  },

  // The brand icon is a CSS background, invisible to screen readers.
  announceDetectedCard(cardName) {
    const region = document.querySelector(CheckoutElements.mpDetectedCardAnnouncement);
    if (!region) return;

    const label = wc_mercadopago_custom_page_params.detected_card_label;
    region.textContent = cardName ? `${label} ${cardName}` : '';
  },

  // The iframe title is the only description we can give these fields — see traps.md.
  SECURE_FIELD_INSTRUCTIONS: {
    fcCardNumberContainer: { param: 'card_number_instruction', defaultDigits: 16 },
    fcCardExpirationDateContainer: { param: 'card_expiration_instruction' },
    fcSecurityNumberContainer: { param: 'security_code_instruction', defaultDigits: 3 },
  },

  setSecureFieldInstruction(elementName, digits) {
    const config = this.SECURE_FIELD_INSTRUCTIONS[elementName];
    if (!config) return;

    const container = document.querySelector(CheckoutElements[elementName]);
    const iframe = container?.querySelector('iframe');
    if (!iframe) return;

    const template = wc_mercadopago_custom_page_params[config.param];
    if (!template) return;

    // Falsy, not nullish: the API can report a length of 0, and substituting it
    // would leave the {digits} placeholder unreplaced for a screen reader to read.
    const value = digits || config.defaultDigits;
    iframe.title = value ? template.replace('{digits}', value) : template;
  },

  // Called with defaults when the fields mount, then per brand (Amex uses 15/4).
  setSecureFieldInstructions(cardNumberDigits, securityCodeDigits) {
    this.setSecureFieldInstruction('fcCardNumberContainer', cardNumberDigits);
    this.setSecureFieldInstruction('fcCardExpirationDateContainer');
    this.setSecureFieldInstruction('fcSecurityNumberContainer', securityCodeDigits);
  },

  findContainerField(field) {
    let id = field === 'cardholderName' ? `#form-checkout__${field}` : `#form-checkout__${field}-container`;

    return Object.keys(CheckoutElements).find((key) => CheckoutElements[key] === id);
  },

  setDisplayOfError(elementName, operator, className, checkoutSelector = 'customContent') {
    const checkoutContent = document.querySelector(CheckoutElements[checkoutSelector]);
    if (!checkoutContent) return;

    const element = checkoutContent.querySelector(CheckoutElements[elementName]);

    if (element) {
      if (operator === 'add') {
        element.classList.add(`${className}`);
      } else {
        element.classList.remove(`${className}`);
      }

      // Only the field classes mean "this field is invalid"; mp-label-error* are cosmetic.
      if (className === 'mp-error' || className === 'mp-error-2px') {
        this.syncFieldValidity(elementName, element);
      }
    }
  },

  // Reads the resulting classes, not the operator — see traps.md.
  syncFieldValidity(elementName, element) {
    const target = this.A11Y_ERROR_TARGETS[elementName];
    if (!target) return;

    const hasError = element.classList.contains('mp-error') || element.classList.contains('mp-error-2px');

    if (target.sdkField) {
      this.setSecureFieldValidity(target.sdkField, hasError);
      // aria-invalid is all the SDK can carry, so the message is attached here.
      this.setDescription(element, hasError ? target.describedBy : null);
      return;
    }

    const control = document.querySelector(CheckoutElements[target.control]);
    this.setControlValidity(control, hasError, target);
  },

  setDescription(element, describedById) {
    if (!element) return;

    if (describedById) {
      element.setAttribute('aria-describedby', describedById);
    } else {
      element.removeAttribute('aria-describedby');
    }
  },

  setControlValidity(control, hasError, target = {}) {
    if (!control) return;

    control.setAttribute('aria-invalid', hasError ? 'true' : 'false');

    // Fields whose component owns the description (the document) declare no ids
    // here, and must be left alone instead of having it stripped.
    if (!target.describedBy && !target.describedByDefault && !target.describedByAlways) {
      return;
    }

    // The error reference is toggled, describedByAlways is not — see traps.md.
    const state = hasError ? target.describedBy : target.describedByDefault;
    const ids = [state, target.describedByAlways].filter(Boolean);

    if (ids.length) {
      control.setAttribute('aria-describedby', ids.join(' '));
    } else {
      control.removeAttribute('aria-describedby');
    }
  },

  // Cross-origin input: only the SDK can forward aria-invalid. Never let it throw.
  setSecureFieldValidity(sdkField, hasError) {
    const cardForm = window.mpCustomCheckoutHandler?.cardForm;

    // The SDK keeps the form wrapper after unmount, but update() logs warnings for missing Secure Fields.
    if (cardForm?.formMounted !== true) return;

    try {
      cardForm.form?.update(sdkField, { invalid: hasError });
    } catch (error) {
      // Field not mounted yet or SDK unavailable: nothing to annotate.
    }
  },

  getInputHelperElement(elementName, helperType, checkoutSelector = 'customContent') {
    const checkoutContent = document.querySelector(CheckoutElements[checkoutSelector]);
    if (!checkoutContent) return;

    return checkoutContent.querySelector(`input-helper[input-id=${elementName}-${helperType}]`);
  },

  setDisplayOfInputHelperInfo(elementName, operator, checkoutSelector = 'customContent') {
    let divInputHelper = this.getInputHelperElement(elementName, 'helper-info', checkoutSelector);

    if(divInputHelper) {
      divInputHelper.childNodes[1].style.display = operator;
    }
  },

  setDisplayOfInputHelper(elementName, operator, checkoutSelector = 'customContent') {
    let divInputHelper = this.getInputHelperElement(elementName, 'helper', checkoutSelector);

    if (divInputHelper) {
      let inputHelper = divInputHelper.querySelector('div');
      inputHelper.style.display = operator;
    }
  },

  setDisplayOfInputHelperMessage(elementName, message, checkoutSelector = 'customContent') {
    let divInputHelper = this.getInputHelperElement(elementName, 'helper', checkoutSelector);

    if (divInputHelper) {
      let inputHelperMessage = divInputHelper.querySelector('div').childNodes[1];
      inputHelperMessage.innerHTML = message;
    }
  },

  setCvvConfig(securityCode) {
    this.setCvvHint(securityCode.length);
    this.changeCvvPlaceHolder(securityCode.length);
  },

  changeCvvPlaceHolder(cvvLength) {
    if (cvvLength === 3) {
      window.mpCustomCheckoutHandler.cardForm.form.update('securityCode', { placeholder: wc_mercadopago_custom_page_params.security_code_placeholder_text_3_digits });
    } else {
      window.mpCustomCheckoutHandler.cardForm.form.update('securityCode', { placeholder: wc_mercadopago_custom_page_params.security_code_placeholder_text_4_digits });
    }
  },

  setCvvHint(cvvLength) {
    const tooltip = document.querySelector(CheckoutElements.mpSecurityCodeInfo);
    if (!tooltip) return;

    const hint = cvvLength === 3
      ? wc_mercadopago_custom_page_params.security_code_tooltip_text_3_digits
      : wc_mercadopago_custom_page_params.security_code_tooltip_text_4_digits;

    // data-tooltip is the visual text; aria-label is what the screen reader reads.
    // Updating only the first left Amex announcing "3 digits" — see traps.md.
    tooltip.setAttribute('data-tooltip', hint);
    tooltip.setAttribute('aria-label', hint);
  },

  additionalInfoHandler(additionalInfoNeeded) {
    // The cardholder name is always shown and always required, whatever the catalog says.
    // The Payments gateway rejects every card token created without it, but the BIN catalog
    // (`additional_info_needed`) omits `cardholder_name` for some issuer ranges (and omitted it
    // for every BIN on 11/08/2026). Hiding the field here let the SDK tokenize without a name and
    // the payment failed server-side.
    this.setElementDisplay('fcCardholderName', 'block');

    if (additionalInfoNeeded.issuer) {
      this.setElementDisplay('mpIssuerContainer', 'block');
    } else {
      this.setElementDisplay('mpIssuerContainer', 'none');
    }

    if (additionalInfoNeeded.cardholder_identification_type && additionalInfoNeeded.cardholder_identification_number) {
      this.setElementDisplay('mpDocumentContainer', 'block');
    } else {
      this.setElementDisplay('mpDocumentContainer', 'none');
    }
  },

  getCountry() {
    return wc_mercadopago_custom_checkout_params.site_id;
  },

  formatCurrency(value) {
    const formatter = new Intl.NumberFormat(wc_mercadopago_custom_checkout_params.intl, {
      currency: wc_mercadopago_custom_checkout_params.currency_code,
      style: 'currency',
      currencyDisplay: 'narrowSymbol',
    });

    let formattedValue = formatter.format(value);

    if (this.getCountry() === 'MLM') {
      formattedValue = formattedValue.replace(/^(\D+)/, '$1 ');
    }

    return formattedValue;
  },

  inputHelperName(field) {
    let inputHelperName = {
      cardNumber: CheckoutElements.mpCardNumber,
      cardholderName: CheckoutElements.mpCardholderName,
      expirationDate: CheckoutElements.mpExpirationDate,
      securityCode: CheckoutElements.mpSecurityCode,
      identificationNumber: CheckoutElements.mpIdentificationNumber,
    };

    return inputHelperName[field];
  },

  removeAdditionFields(clearInstallmentsValue = true) {
    this.setElementDisplay('mpDocumentContainer', 'none');
    this.setElementDisplay('mpInstallmentsCard', 'none');
    this.setElementDisplay('mpIssuerContainer', 'none');
    if (clearInstallmentsValue) {
      this.setValueOn('cardInstallments', '');
    }
  },

  getHelperMessage(field) {
    let query = 'input-helper[input-id=' + this.inputHelperName(field) + '-helper]';
    let divInputHelper = document.querySelector(query);
    let helper = divInputHelper?.querySelector('div[class=mp-helper]');
    return helper?.childNodes[1] ?? null;
  },

  verifyDocument() {
    let input = document.querySelector(CheckoutElements.fcIdentificationNumber);
    let inputContainer = document.querySelector(CheckoutElements.mpDocumentContainer);

    if (inputContainer.style.display === 'none' || inputContainer.style.display === '') {
      return true;
    }

    if (input.value === '-1' || input.value === '') {
      return false;
    }

    let inputHelper = document.querySelector('input-helper[input-id=mp-doc-number-helper]');

    return inputHelper.querySelector('div').style.display !== 'flex';
  },

  loadAdditionalInfo(sdkAdditionalInfoNeeded) {
    const additionalInfoNeeded = {
      issuer: false,
      cardholder_name: false,
      cardholder_identification_type: false,
      cardholder_identification_number: false,
    };

    for (let i = 0; i < sdkAdditionalInfoNeeded.length; i++) {
      if (sdkAdditionalInfoNeeded[i] === 'issuer_id') {
        additionalInfoNeeded.issuer = true;
      }

      if (sdkAdditionalInfoNeeded[i] === 'cardholder_name') {
        additionalInfoNeeded.cardholder_name = true;
      }

      if (sdkAdditionalInfoNeeded[i] === 'cardholder_identification_type') {
        additionalInfoNeeded.cardholder_identification_type = true;
      }

      if (sdkAdditionalInfoNeeded[i] === 'cardholder_identification_number') {
        additionalInfoNeeded.cardholder_identification_number = true;
      }
    }
    return additionalInfoNeeded;
  },

  clearInstallmentsComponent() {
    const selectorInstallments = document.querySelector(CheckoutElements.mpInstallmentsContainer);

    selectorInstallments?.classList?.remove(CheckoutElements.mpInstallmentsContainer);

    if (selectorInstallments?.firstElementChild) {
      selectorInstallments?.removeChild(selectorInstallments?.firstElementChild);
    }
  },

  showInstallmentsComponent(child) {
    const selectorInstallments = document.querySelector(CheckoutElements.mpInstallmentsContainer);

    selectorInstallments.classList.add(CheckoutElements.mpInstallmentsContainer);

    selectorInstallments.appendChild(child);
  },

  shouldEnableInstallmentsComponent(paymentTypeId) {
    if (paymentTypeId === 'debit_card') {
      this.clearInstallmentsComponent();
      this.installmentsEnabled = false;
      return;
    }
    this.installmentsEnabled = true;
  },

  hideErrors() {
    const customContent = document.querySelector('.mp-checkout-custom-container');
    if (!customContent) return;

    const inputHelpers = customContent.querySelectorAll('input-helper');
    if (!inputHelpers) return;

    inputHelpers.forEach((inputHelper) => {
      inputHelper.querySelector('div').style.display = 'none';
    });
  },

  clearCardState() {
    // In Super Token the Custom card form is unmounted as part of the ST takeover, but
    // #paymentMethodId and #cardInstallments are owned by the Super Token flow
    // (super-token-payment-methods sets #paymentMethodId; the trigger handler sets
    // #cardInstallments). Wiping them on that unmount blanks the values the server needs
    // and the payment is rejected before reaching the API.
    const isSuperToken = document.querySelector('#mp_checkout_type')?.value === 'super_token';

    if (!isSuperToken) {
      this.setValueOn('paymentMethodId', '');
    }
    this.setValueOn('fcCardholderName', '');
    this.setBackground('fcCardNumberContainer', 'no-repeat #fff');

    const cardNumberContainer = document.querySelector(CheckoutElements.fcCardNumberContainer);
    if (cardNumberContainer) {
      cardNumberContainer.classList.remove('mp-card-icon-detected');
    }

    // Both are brand-specific and must not describe a card that is gone.
    this.announceDetectedCard('');
    this.setSecureFieldInstructions();

    this.setInstallmentsErrorState(false);
    this.clearInstallmentsComponent();
    this.removeAdditionFields(!isSuperToken);
  },

  clearInputs() {
    this.hideErrors();
    this.clearCardState();

    const cardNumberContainer = document.querySelector(CheckoutElements.fcCardNumberContainer);
    if (cardNumberContainer) {
      this.setValueOn('fcCardNumberContainer', '');
      this.setDisplayOfError('fcCardNumberContainer', 'removed', 'mp-error');
    }

    this.setDisplayOfError('fcCardholderName', 'removed', 'mp-error');

    this.setValueOn('fcCardExpirationDateContainer', '');
    this.setDisplayOfError('fcCardExpirationDateContainer', 'removed', 'mp-error');

    this.setValueOn('fcSecurityNumberContainer', '');
    this.setDisplayOfError('fcSecurityNumberContainer', 'removed', 'mp-error');

    this.setValueOn('fcIdentificationNumber', '');
    this.setElementDisplay('mpDocumentContainer', 'none');

    this.setDisplayOfError('fcIdentificationNumberContainer', 'removed', 'mp-error');

    this.setDisplayOfError('mpCardholderNameInputLabel', 'removed', 'mp-label-error');

    this.setDisplayOfInputHelper('mp-card-holder-name', 'none');

    this.setDisplayOfError('mpCardholderNameInputLabel', 'removed', 'mp-label-error-2x');

    const inputDocument = document.querySelector('input[data-cy=input-document]');
    if (inputDocument) {
      inputDocument.value = '';
    }
  },

  needsBankInterestDisclaimer() {
    const siteId = this.getCountry();
    return siteId.toUpperCase() === 'MLC' || siteId.toUpperCase() === 'MCO' || siteId.toUpperCase() === 'MPE';
  },

  getInstallments(response) {
    const installments = [];

    if (!response || !Array.isArray(response.payer_costs)) {
      return installments;
    }

    const payerCosts = this.getCountry() === 'MCO'
      ? response.payer_costs.slice(0, Math.min(6, response.payer_costs.length))
      : response.payer_costs;

    payerCosts.forEach((payerCost) => {
      const installment = payerCost.installments;
      const installmentAmount = this.formatCurrency(payerCost.installment_amount);
      const installmentRate = payerCost.installment_rate !== 0;
      const collector = payerCost?.installment_rate_collector;
      const installmentRateThirdParty = Array.isArray(collector) && collector.includes('THIRD_PARTY');
      const totalAmount = this.formatCurrency(payerCost.total_amount);

      let title = `${installment.toString()}x `;

      if (installment == 1) {
        title += totalAmount;
      } else if (installmentRate) {
        title += `${installmentAmount} (${totalAmount})`;
      } else if (this.needsBankInterestDisclaimer() && installmentRateThirdParty && !installmentRate) {
        title += `${installmentAmount} (${totalAmount})*`;
      } else {
        title += `${installmentAmount} ${wc_mercadopago_custom_checkout_params.input_helper_message.installments.interest_free_option_text}`;
      }

      const item = {
        value: installment.toString(),
        title: title,
      };

      if (this.getCountry() === 'MLA' && payerCost.labels) {
        const taxInfo = this.parseTaxInfo(payerCost.labels);
        if (taxInfo) {
          item.taxInfo = taxInfo;
        }
      }

      installments.push(item);
    });

    return installments;
  },

  parseTaxInfo(labels) {
    if (!labels || !Array.isArray(labels)) return null;

    const taxInfo = {
      cft: null,
      tna: null,
      tea: null
    };

    const validateAndCleanNumberFromLabel = (value) => {
      if (!value) return null;
      const cleaned = value.replace('%', '').trim();
      const numberPattern = /^\d+([,.]\d+)?$/;
      return numberPattern.test(cleaned) ? cleaned : null;
    };

    labels.forEach(label => {
      if (typeof label !== 'string') return;

      const parts = label.split('|');
      parts.forEach(part => {
        if (part.includes('CFT_')) {
          const splitResult = part.split('CFT_');
          if (splitResult.length > 1 && splitResult[1]) {
            const validatedValue = validateAndCleanNumberFromLabel(splitResult[1]);
            if (validatedValue) {
              taxInfo.cft = validatedValue;
            }
          }
        } else if (part.includes('TEA_')) {
          const splitResult = part.split('TEA_');
          if (splitResult.length > 1 && splitResult[1]) {
            const validatedValue = validateAndCleanNumberFromLabel(splitResult[1]);
            if (validatedValue) {
              taxInfo.tea = validatedValue;
            }
          }
        } else if (part.includes('TNA_')) {
          const splitResult = part.split('TNA_');
          if (splitResult.length > 1 && splitResult[1]) {
            const validatedValue = validateAndCleanNumberFromLabel(splitResult[1]);
            if (validatedValue) {
              taxInfo.tna = validatedValue;
            }
          }
        }
      });
    });

    return taxInfo;
  },

  verifyCardholderName() {
    const cardholderNameInput = document.querySelector(CheckoutElements.fcCardholderName);

    if (!cardholderNameInput) {
      return true;
    }

    const value = cardholderNameInput.value.trim();
    const regex = /[^a-zA-ZÀ-ÿ0-9 ]/;
    const isValid = value.length > 2 && !regex.test(value);

    this.updateCardholderNameState(cardholderNameInput, isValid);

    return isValid;
  },

  updateCardholderNameState(input, isValid) {
    const cardholderNameHelper = document.querySelector(CheckoutElements.mpCardHolderNameHelper);
    const cardholderNameLabel = document.querySelector(CheckoutElements.mpCardholderNameInputLabel);
    const cardholderNameHelperInfo = document.querySelector(CheckoutElements.mpCardHolderNameHelperInfo);


    if (isValid) {
      this.toggleErrorBorder(input);
      cardholderNameLabel?.classList.remove('mp-label-error');
      if (cardholderNameHelper) {
        cardholderNameHelper.style.display = 'none';
      }
      if (document.activeElement === input) {
        input.classList.add('mp-focus');
        if (cardholderNameHelperInfo) {
          cardholderNameHelperInfo.style.display = 'flex';
        }
      }
    } else {
      input.classList.remove('mp-focus');
      if (cardholderNameHelper) {
        cardholderNameHelper.style.display = 'flex';
      }
      if (cardholderNameLabel) {
        cardholderNameLabel.classList.add('mp-label-error');
      }
      // Templates without the informative helper must not break the submit path.
      if (cardholderNameHelperInfo) {
        cardholderNameHelperInfo.style.display = 'none';
      }
      this.toggleErrorBorder(input, document.activeElement === input);
    }

    // toggleErrorBorder bypasses setDisplayOfError, so sync it here — see traps.md.
    this.setControlValidity(input, !isValid, this.A11Y_ERROR_TARGETS.fcCardholderName);
  },

  verifyCardholderNameOnFocus() {
    const cardholderNameInput = document.querySelector(CheckoutElements.fcCardholderName);
    const cardholderNameHelper = document.querySelector(CheckoutElements.mpCardHolderNameHelper);
    const cardholderNameInputLabel = document.querySelector(CheckoutElements.mpCardholderNameInputLabel);
    const cardholderNameHelperInfo = document.querySelector(CheckoutElements.mpCardHolderNameHelperInfo);

    if (!cardholderNameInput) {
      return;
    }

    cardholderNameInput.addEventListener('focus', () => {
      if (!cardholderNameInput.classList.contains('mp-error') && !cardholderNameInput.classList.contains('mp-error-2px')) {
        cardholderNameInput.classList.add('mp-focus');
        cardholderNameHelperInfo.style.display = 'flex';
      } else if (cardholderNameInput.classList.contains('mp-error')) {
        this.toggleErrorBorder(cardholderNameInput, true);
        cardholderNameHelperInfo.style.display = 'none';
      }
    });

    cardholderNameInput.addEventListener('blur', () => {
      const hadError = cardholderNameInput.classList.contains('mp-error-2px');

      cardholderNameInput.classList.remove('mp-focus');
      this.toggleErrorBorder(cardholderNameInput);

      if (cardholderNameHelper) {
        cardholderNameHelper.style.display = 'none';
      }

      cardholderNameInputLabel?.classList.remove('mp-label-error');
      cardholderNameHelperInfo.style.display = 'flex';

      if (cardholderNameInput.value.trim() !== '' || hadError) {
        this.verifyCardholderName();
      }
    });

    cardholderNameInput.addEventListener('input', () => {
      if (cardholderNameInput.value.trim() !== '') {
        this.verifyCardholderName();
      } else {
        this.updateCardholderNameState(cardholderNameInput, true);
      }
    });
  },

  clearDocumentLabelErrorOnInput() {
    const docContainer = document.querySelector(CheckoutElements.mpDocumentContainer);
    if (!docContainer || docContainer.dataset.mpDocLabelClearBound) return;
    docContainer.dataset.mpDocLabelClearBound = 'true';

    docContainer.addEventListener('input', (event) => {
      if (event.target?.matches?.('[data-cy="input-document"]') && event.target.value.trim() !== '') {
        this.setDisplayOfError('mpDocumentInputLabel', 'remove', 'mp-label-error');
      }
    });
  },

  addDefaultOptionOnInstallmentsSelect(installmentsSelect) {
    const defaultOption = document.createElement('option');
    defaultOption.value = '';
    defaultOption.disabled = true;
    defaultOption.selected = true;
    defaultOption.innerHTML = this.INSTALLMENTS_SELECT_PLACHOLDER_TEXT;

    installmentsSelect.insertBefore(defaultOption, installmentsSelect.firstChild);
  },

  setChangeEventOnInstallments(installmentsData) {
    this.clearInstallmentsComponent();
    const installmentsSelect = document.getElementById('form-checkout__installments');

    if (!installmentsSelect) return;

    this.installmentsItemsData = installmentsData || [];

    this.addDefaultOptionOnInstallmentsSelect(installmentsSelect);

    if (!this.installmentsEnabled) {
      CheckoutPage.setValueOn('cardInstallments', '1');
      installmentsSelect.value = '1';
      return;
    }

    // PPSP-1207 regression fix: SDK populates <option>s with API's raw
    // `recommended_message`, which drops "sem juros" and the bank interest
    // disclaimer. Rebuild the options using the localized custom titles.
    this.replaceInstallmentsOptions(installmentsSelect, installmentsData);
    this.renderBankInterestDisclaimer(installmentsData);

    installmentsSelect.addEventListener('change', (event) => {
      const selectedValue = event.target.value;
      if (selectedValue) {
        CheckoutPage.setValueOn('cardInstallments', selectedValue);
        installmentsSelect.value = selectedValue;

        this.updateTaxInfoForSelect(selectedValue, 'mp-installments-tax-info');
        this.setInstallmentsErrorState(false);
      }
    });

    installmentsSelect.addEventListener('focus', () => {
      if (installmentsSelect.classList.contains('mp-error')) {
        this.toggleErrorBorder(installmentsSelect, true);
      }
    });

    installmentsSelect.addEventListener('blur', () => {
      if (this.installmentsWasSelected()) {
        this.setInstallmentsErrorState(false);
      } else {
        this.setInstallmentsErrorState(true);
      }
    });

    this.setElementDisplay('mpInstallmentsCard', 'block');
  },

  setZeroDollarInitialCitInstallmentsState() {
    // Keep this reset installments-only: issuer/document and Super Token own separate state.
    this.installmentsItemsData = [];
    this.setInstallmentsErrorState(false);
    this.clearInstallmentsComponent();

    const installmentsSelect = document.getElementById('form-checkout__installments');
    if (installmentsSelect) {
      while (installmentsSelect.firstChild) {
        installmentsSelect.removeChild(installmentsSelect.firstChild);
      }
    }

    document.getElementById('mp-installments-bank-interest-hint')?.remove();

    const taxInfo = document.getElementById('mp-installments-tax-info');
    if (taxInfo) {
      taxInfo.textContent = '';
      taxInfo.style.display = 'none';
    }

    this.setValueOn('cardInstallments', '1');
    this.setElementDisplay('mpInstallmentsCard', 'none');
  },

  replaceInstallmentsOptions(installmentsSelect, installmentsData) {
    const customItems = this.getInstallments(installmentsData);
    if (!customItems.length) return;

    Array.from(installmentsSelect.querySelectorAll('option'))
      .filter((option) => !option.disabled)
      .forEach((option) => option.remove());

    customItems.forEach(({ value, title }) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = title;
      installmentsSelect.appendChild(option);
    });
  },

  hasThirdPartyInterestFreeInstallment(installmentsData) {
    if (!installmentsData || !Array.isArray(installmentsData.payer_costs)) {
      return false;
    }

    return installmentsData.payer_costs.some((payerCost) => {
      const collector = payerCost?.installment_rate_collector;
      const isThirdParty = Array.isArray(collector) && collector.includes('THIRD_PARTY');
      const isInterestFree = payerCost?.installment_rate === 0;
      return isThirdParty && isInterestFree;
    });
  },

  renderBankInterestDisclaimer(installmentsData) {
    const existingHint = document.getElementById('mp-installments-bank-interest-hint');
    if (existingHint) existingHint.remove();

    if (!this.needsBankInterestDisclaimer()) return;
    if (!this.hasThirdPartyInterestFreeInstallment(installmentsData)) return;

    const hintText = wc_mercadopago_custom_checkout_params
      ?.input_helper_message?.installments?.bank_interest_hint_text;
    if (!hintText) return;

    const container = document.querySelector('.mp-checkout-custom-installments-select-container');
    if (!container) return;

    const hint = document.createElement('div');
    hint.id = 'mp-installments-bank-interest-hint';
    hint.className = 'mp-installments-bank-interest-hint';
    hint.textContent = `*${hintText}`;

    const taxInfo = document.getElementById('mp-installments-tax-info');
    if (taxInfo) {
      container.insertBefore(hint, taxInfo);
    } else {
      container.appendChild(hint);
    }
  },

  installmentsWasSelected() {
    const installmentsSelect = document.getElementById('form-checkout__installments');

    return !!installmentsSelect?.value;
  },

  cardNumberHasError() {
    const container = document.querySelector(CheckoutElements.fcCardNumberContainer);

    return !!container && (
      container.classList.contains('mp-error') || container.classList.contains('mp-error-2px')
    );
  },

  cardholderNameHasError() {
    const input = document.querySelector(CheckoutElements.fcCardholderName);

    return !!input && (
      input.classList.contains('mp-error') || input.classList.contains('mp-error-2px')
    );
  },

  scrollToCheckoutCustomContainer() {
    const checkoutCustomContainer = document.querySelector('.mp-checkout-custom-container');
    if (!checkoutCustomContainer) return;

    checkoutCustomContainer.scrollIntoView({ behavior: 'smooth' });
  },

  toggleErrorBorder(element, isFocused) {
    element.classList.remove('mp-error', 'mp-error-2px');
    if (isFocused === true) {
      element.classList.add('mp-error-2px');
    } else if (isFocused === false) {
      element.classList.add('mp-error');
    }
  },

  setInstallmentsErrorState(hasError) {
    const installmentsSelect = document.getElementById('form-checkout__installments');
    const installmentsLabel = document.querySelector('.mp-checkout-custom-installments-select-container .mp-input-label');
    const installmentsErrorHelper = document.querySelector('#mp-installments-error');

    if (!installmentsSelect || !installmentsLabel || !installmentsErrorHelper) return;

    this.setControlValidity(installmentsSelect, hasError, { describedBy: 'mp-installments-error' });

    if (hasError) {
      const isFocused = document.activeElement === installmentsSelect;

      installmentsErrorHelper.style.display = 'flex';
      installmentsLabel.classList.add('mp-label-error');
      this.toggleErrorBorder(installmentsSelect, isFocused);
    } else {
      installmentsErrorHelper.style.display = 'none';
      this.toggleErrorBorder(installmentsSelect);
      installmentsLabel.classList.remove('mp-label-error');
    }
  },

  emitGateBlockedMetric(gate, target, message, reason) {
    if (typeof sendMetric !== 'function') {
      return;
    }
    const metricName = `MP_CUSTOM_CHECKOUT_${gate}_VALIDATION_BLOCKED`;
    if (reason) {
      sendMetric(metricName, message, target, { reason });
    } else {
      sendMetric(metricName, message, target);
    }
  },

  // Clears WooCommerce's Order Pay block overlay after a gate short-circuit. Deferred to a microtask so it runs after WC's blockOnSubmit (a later submit handler). See docs/agent/traps.md.
  deferBlockOverlayRemoval(cardForm) {
    Promise.resolve().then(() => cardForm?.removeBlockOverlay());
  },

  // PSW-4385: the iOS picker auto-selects without firing `change`, so #cardInstallments
  // can be empty/stale vs. the visible select. Mirror the select (source of truth) into
  // the hidden at submit, unconditionally. Custom flow only — Super Token owns the field.
  // Full context: docs/agent/traps.md and .claude/rules/checkout-resilience.md.
  syncInstallmentsFromSelect() {
    const installmentsSelect = document.getElementById('form-checkout__installments');
    const cardInstallments = document.querySelector(CheckoutElements.cardInstallments);
    if (installmentsSelect?.value && cardInstallments) {
      cardInstallments.value = installmentsSelect.value;
    }
  },

  // True when the element or an ancestor is display:none / visibility:hidden by computed style.
  // Computed style (not getClientRects) so the check also holds in jsdom and before layout.
  isHiddenByStyle(element) {
    const view = element?.ownerDocument?.defaultView || window;
    let node = element;
    while (node && node.nodeType === 1 && node !== node.ownerDocument.body) {
      const style = view.getComputedStyle?.(node);
      if (style && (style.display === 'none' || style.visibility === 'hidden')) {
        return true;
      }
      node = node.parentElement;
    }
    return false;
  },

  // A blocked gate closes the spinner immediately: the spinner hides the card form, and the buyer
  // must see the field to fix it, even while a Super Token load is still pending.
  runPreSubmitGates(cardForm) {
    if (this.cardNumberHasError()) {
      const reason = typeof cardForm?.getCardValidationReason === 'function'
        ? cardForm.getCardValidationReason()
        : 'invalid_length';
      const detail = typeof cardForm?.getCardValidationDetail === 'function'
        ? cardForm.getCardValidationDetail()
        : '';
      this.emitGateBlockedMetric('CARD', 'mp_custom_card_validation', reason, detail);
      this.setDisplayOfError('fcCardNumberContainer', 'add', 'mp-error');
      this.setDisplayOfInputHelper('mp-card-number', 'flex');
      cardForm?.scrollToCardForm();
      cardForm?.removeLoadSpinner({ immediate: true });
      this.deferBlockOverlayRemoval(cardForm);
      return { passed: false, gate: 'card', reason };
    }

    // Cardholder gate: the SDK only validates `cardholderName` when the BIN catalog
    // lists `cardholder_name`, so an empty field would otherwise reach the API and be rejected by
    // the Payments gateway after the order was placed. Only an EMPTY name blocks here: format is
    // the SDK's call (its own rule accepts apostrophes, hyphens and dots that our visual helper
    // flags), and the gateway error this fixes is the missing name, not its spelling.
    // Absent input means a checkout without the field (third-party templates): nothing to gate.
    // An input hidden by theme CSS is not gated either (the buyer could not fix it); the metric
    // keeps that case visible.
    const cardholderNameInput = document.querySelector(CheckoutElements.fcCardholderName);
    if (cardholderNameInput && (cardholderNameInput.value ?? '').trim() === '') {
      if (this.isHiddenByStyle(cardholderNameInput)) {
        this.emitGateBlockedMetric('CARDHOLDER', 'mp_custom_cardholder_validation', 'hidden_field');
      } else {
        this.verifyCardholderName();
        this.emitGateBlockedMetric('CARDHOLDER', 'mp_custom_cardholder_validation', 'empty_field');
        cardholderNameInput.focus?.({ preventScroll: true });
        cardholderNameInput.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
        cardForm?.removeLoadSpinner({ immediate: true });
        this.deferBlockOverlayRemoval(cardForm);
        return { passed: false, gate: 'cardholder', reason: 'empty_field' };
      }
    }

    const isZeroDollarInitialCit = typeof cardForm?.isZeroDollarInitialCitContext === 'function'
      && cardForm.isZeroDollarInitialCitContext();

    if (isZeroDollarInitialCit) {
      // The SDK may return no payer_costs for a zero amount, but tokenization still needs the
      // server-required hidden value. Card and document gates remain unchanged.
      this.setZeroDollarInitialCitInstallmentsState();
    } else {
      this.syncInstallmentsFromSelect();

      if (!this.installmentsWasSelected()) {
        this.emitGateBlockedMetric('INSTALLMENTS', 'mp_custom_installments_validation', 'not_selected');
        this.setInstallmentsErrorState(true);
        this.scrollToCheckoutCustomContainer();
        cardForm?.removeLoadSpinner({ immediate: true });
        this.deferBlockOverlayRemoval(cardForm);
        return { passed: false, gate: 'installments', reason: 'not_selected' };
      }
    }

    const docContainers = document.querySelectorAll(CheckoutElements.fcIdentificationNumberContainer);
    const hasDocError = Array.from(docContainers).some(
      (el) => el.classList.contains('mp-error') || el.classList.contains('mp-error-2px')
    );

    if (!this.verifyDocument() || hasDocError) {
      const docInput = document.querySelector(CheckoutElements.fcIdentificationNumber);
      const reason = (!docInput?.value || docInput.value === '-1') ? 'empty_field' : 'invalid_format';
      this.emitGateBlockedMetric('DOCUMENT', 'mp_custom_document_validation', reason);
      this.setDisplayOfError('fcIdentificationNumberContainer', 'add', 'mp-error');
      this.setDisplayOfError('mpDocumentInputLabel', 'add', 'mp-label-error');
      this.setDisplayOfInputHelper('mp-doc-number', 'flex');
      // The component owns this field's description — see traps.md.
      document.querySelector(CheckoutElements.mpDocumentComponent)?.markInvalidFromSubmit?.();
      document.querySelector(CheckoutElements.mpDocumentContainer)?.scrollIntoView({ behavior: 'smooth' });
      cardForm?.removeLoadSpinner({ immediate: true });
      this.deferBlockOverlayRemoval(cardForm);
      return { passed: false, gate: 'document', reason };
    }

    return { passed: true };
  },

  updateTaxInfoForSelect(selectedValue, containerId, payerCosts) {
    const currentPayerCosts = payerCosts || this.installmentsItemsData?.payer_costs;
    const taxInfoContainer = document.getElementById(containerId);

    if (!taxInfoContainer) return;

    const shouldHide =
      this.getCountry() !== 'MLA' ||
      parseInt(selectedValue, 10) < 2;
    if (shouldHide) {
      taxInfoContainer.style.display = 'none';
      return;
    }

    const selectedItem = currentPayerCosts?.find(
      item => `${item.installments}` == `${selectedValue}`
    );
    const taxInfo = this.parseTaxInfo(selectedItem?.labels);
    const taxes = this.formatTaxDisplay(taxInfo);
    taxInfoContainer.style.display = taxes ? 'block' : 'none';
    if (taxes) taxInfoContainer.innerHTML = taxes;
  },

  parseTaxInfo(labels) {
    if (!Array.isArray(labels)) return {};

    const cleanNumber = (value) => {
      const cleaned = value?.replace('%', '').trim();
      return /^\d+([,.]\d+)?$/.test(cleaned) ? cleaned : null;
    };

    return labels
      .filter(label => typeof label === 'string')
      .flatMap(label => label.split('|'))
      .reduce((acc, part) => {
        for (const [type, { key }] of Object.entries(this.TAX_TYPES)) {
          if (part.includes(key)) {
            const value = cleanNumber(part.split(key)[1]);
            if (value) acc[type] = value;
          }
        }
        return acc;
      }, {});
  },

  formatTaxDisplay(taxInfo) {
    if (!taxInfo) return null;

    const taxes = Object.entries(this.TAX_TYPES)
      .filter(([type]) => taxInfo[type])
      .map(([type, { label, bold }]) => {
        const text = `${label}: ${taxInfo[type]}%`;
        return bold ? `<b>${text}</b>` : text;
      });

    return taxes.length ? `${taxes.join(' - ')}. Tasa fija.` : null;
  },
};
