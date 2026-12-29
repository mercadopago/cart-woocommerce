/**
 * Builds the interactive consumer-credits (digital_currency) row in the tree: presentation +
 * selection wiring (buildInteractiveRow), the detail accordion (installments `<select>` with a
 * placeholder, plus hint / due-date / debit-auto / legal slots) and the asynchronous credits
 * behaviour. Ported from the legacy `createPaymentMethodElement` consumer-credits branch
 * (payment-methods.js:2081-2192), `buildConsumerCreditsDetailsInnerHTML` (1552-1606),
 * `buildConsumerCreditsDetailsDueDate` (1608-1623), `buildMLBConsumerCreditsLegalText` (1700-1710)
 * and `formatDateToDayAndMonth` (1080-1113).
 *
 * The site-specific hint (pure) is injected from the domain core; the SDK contract, the fast-payment
 * token and the metrics stay behind the injected session.
 */
import type { Installment, PaymentMethod } from '@super-token/types/external-globals';
import type { RenderRowSession } from '@super-token/ports';
import type { InstallmentOption } from '@super-token/core/paymentMethods/BasePaymentMethodWithInstallments';
import type { ConsumerCreditsHint } from '@super-token/core/paymentMethods/ConsumerCreditsMethod';
import { isConsumerCredits } from '@super-token/core/checkoutSession/PaymentMethodClassifier';
import { BRAZIL_ACCRONYM, CHILE_ACCRONYM } from '@super-token/core/constants';
import type { VariantViewDeps } from '../VariantViewDeps';
import { el } from './dom';
import { SHARED_STYLES } from './styles';
import type { RowPresentation } from './paymentMethodPresentation';
import { buildInteractiveRow } from './interactiveRow';
import { buildInputHelper } from './cardRow';
import { findInstallmentsSelect, installmentsErrorHelperId, installmentsSelectId, installmentsWasSelected, setInstallmentsErrorState, syncCardInstallments } from './installmentsDom';

const DISPATCHER_MISSING_CONTEXT = 'super_token_consumer_credits_installments_setup';
const CONTRACT_CUSTOMIZATION = { textColor: '#000000', textSize: '13px', linkColor: '#3483FA' };
const HINT_ID = 'mp-consumer-credits-hint';
const DUE_DATE_ID = 'mp-consumer-credits-due-date';
const DEBIT_AUTO_ID = 'mp-consumer-credits-debit-auto-text';
const LEGAL_TEXT_ID = 'mp-consumer-credits-legal-text';
const NO_HINT_CONTENT = 'no_hint_content_to_render';

const MONTHS_MAPPING: Record<string, string> = {
  '01': 'jan', '02': 'feb', '03': 'mar', '04': 'apr', '05': 'may', '06': 'jun',
  '07': 'jul', '08': 'aug', '09': 'sep', '10': 'oct', '11': 'nov', '12': 'dec',
};

function formatDateToDayAndMonth(isoDate: string | undefined, deps: VariantViewDeps): string {
  if (!isoDate) {
    return '';
  }
  const dateParts = isoDate.split('-');
  if (dateParts.length !== 3) {
    return isoDate;
  }
  const [, month, day] = dateParts;
  const monthText = deps.monthsAbbreviated[MONTHS_MAPPING[month]] ?? month;
  return `${parseInt(day, 10)}/${monthText}`;
}

function buildDetailsSection(
  paymentMethod: PaymentMethod,
  deps: VariantViewDeps,
  options: InstallmentOption[],
): HTMLElement {
  const selectId = installmentsSelectId(paymentMethod);
  return el('section', {
    classes: [SHARED_STYLES.PAYMENT_METHOD_DETAILS, SHARED_STYLES.PAYMENT_METHOD_HIDE],
    children: [
      el('div', {
        classes: [SHARED_STYLES.INSTALLMENTS_SELECT_CONTAINER],
        children: [
          el('label', {
            classes: [SHARED_STYLES.INPUT_LABEL],
            attrs: { for: selectId },
            text: deps.copy.installmentsInputTitle,
          }),
          el('select', {
            classes: [SHARED_STYLES.SELECT_INPUT],
            attrs: { 'data-checkout': 'installments', name: 'installments', id: selectId },
            children: [
              el('option', { attrs: { disabled: '', selected: '', value: '' }, text: deps.copy.installmentsPlaceholder }),
              ...options.map((option) => el('option', { attrs: { value: option.value }, text: option.title })),
            ],
          }),
          buildInputHelper(deps.copy.installmentsRequiredMessage, installmentsErrorHelperId(paymentMethod)),
        ],
      }),
      el('div', { attrs: { id: HINT_ID, style: 'display: none;' } }),
      el('div', { classes: ['mp-consumer-credits-due-date'], attrs: { id: DUE_DATE_ID, style: 'display: none;' } }),
      el('div', {
        classes: ['mp-consumer-credits-debit-auto-text'],
        attrs: { id: DEBIT_AUTO_ID, style: 'display: none; text-align: center;' },
      }),
      el('div', { attrs: { id: LEGAL_TEXT_ID, style: 'display: none;' } }),
    ],
  });
}

// Only the catalog's exact bold markers create elements; all other content stays text.
function buildDueDateCopy(copy: string): Node[] {
  let bold = false;
  return (typeof copy === 'string' ? copy : '').split(/(<\/?b>)/).flatMap((part): Node[] => {
    if (part === '<b>') {
      bold = true;
      return [];
    }
    if (part === '</b>') {
      bold = false;
      return [];
    }
    return [bold
      ? el('b', { attrs: { style: 'font-weight: 600 !important;' }, text: part })
      : document.createTextNode(part)];
  });
}

// Fills the due-date slot via DOM APIs (the date comes from the SDK, so it must never reach an
// HTML sink); throws when the slot is absent (mirrors the legacy method, whose throw is caught
// by the change handler to record the due-date failure metric).
function renderDueDate(row: HTMLElement, paymentMethod: PaymentMethod, deps: VariantViewDeps): void {
  const element = row.querySelector<HTMLElement>(`#${DUE_DATE_ID}`);
  if (!element) {
    throw new Error('Consumer credits due date element not found');
  }
  const nextDueDate = 'next_due_date' in paymentMethod ? paymentMethod.next_due_date : undefined;
  element.textContent = '';
  element.appendChild(
    el('span', {
      attrs: { style: 'font-weight: 400 !important;' },
      children: [
        ...buildDueDateCopy(deps.copy.consumerCreditsDueDateText),
        document.createTextNode(' '),
        el('b', {
          attrs: { style: 'font-weight: 600 !important;' },
          text: formatDateToDayAndMonth(nextDueDate, deps),
        }),
        document.createTextNode('.'),
      ],
    }),
  );
  element.style.display = 'block';
}

function renderMlbLegalText(row: HTMLElement, deps: VariantViewDeps): void {
  const element = row.querySelector<HTMLElement>(`#${DEBIT_AUTO_ID}`);
  if (!element) {
    return;
  }
  element.textContent = '';
  element.appendChild(el('span', { text: deps.copy.consumerCreditsDebitAutoText }));
  element.style.display = 'block';
}

function wireConsumerCredits(
  row: HTMLElement,
  paymentMethod: PaymentMethod,
  deps: VariantViewDeps,
  session: RenderRowSession,
  hint: (installment: Installment) => ConsumerCreditsHint,
): void {
  const select = findInstallmentsSelect(row, paymentMethod);
  if (!select || !isConsumerCredits(paymentMethod)) {
    return;
  }

  select.addEventListener('blur', () => {
    setInstallmentsErrorState(paymentMethod, !installmentsWasSelected(paymentMethod));
  });

  const isMlc = deps.siteId === CHILE_ACCRONYM;
  const findInstallment = (count: number) => paymentMethod.installments?.find(
    (installment) => installment.installments === count,
  );

  select.addEventListener('change', () => {
    if (!select.isConnected || !row.classList.contains(SHARED_STYLES.PAYMENT_METHOD_SELECTED)) {
      return;
    }

    const installments = parseInt(select.value, 10);
    if (installments > 0) {
      syncCardInstallments(String(installments), 'change');
      const selectedInstallment = isMlc ? findInstallment(installments) : undefined;
      if (selectedInstallment) {
        renderInstallmentHint(row, session, hint, selectedInstallment);
      }
    }
  });

  session.reportInstallmentDispatcherMissing(DISPATCHER_MISSING_CONTEXT);

  const parameters = {
    fastPaymentToken: session.getFastPaymentToken(),
    pricingId: paymentMethod.credits_pricing_id,
    pseudotoken: paymentMethod.token,
    customization: CONTRACT_CUSTOMIZATION,
  };

  session
    .renderCreditsContract(LEGAL_TEXT_ID, parameters)
    .then((contractController) => {
      // A checkout reset removes this select even when the SDK contract is still pending.
      if (!select.isConnected) {
        return;
      }
      session.recordCreditsContractRendered(true);

      row.querySelector(`#${LEGAL_TEXT_ID}`)?.addEventListener('click', (event) => {
        const target = event.target as HTMLElement;
        if (target.tagName === 'A') {
          session.recordOpenCreditsInfoModal(target.textContent?.trim() ?? '');
        }
      });

      const updateSelectedContract = () => {
        const selectedValue = select.value;
        if (!select.isConnected || !selectedValue) {
          return;
        }
        session.dispatchInstallmentsFilledField();

        if (deps.siteId === BRAZIL_ACCRONYM) {
          renderMlbLegalText(row, deps);
        }

        const selectedInstallment = findInstallment(parseInt(selectedValue, 10));
        if (selectedInstallment) {
          if (!isMlc) {
            renderInstallmentHint(row, session, hint, selectedInstallment);
          }
          applySelectedInstallmentDetails(row, paymentMethod, deps, session);
        }

        session.updateCreditsContract(contractController, selectedValue);
      };

      select.addEventListener('change', updateSelectedContract);
      // Apply any selection made or restored while the contract was loading.
      updateSelectedContract();
    })
    .catch((error) => {
      if (select.isConnected) {
        session.recordCreditsContractRendered(false, error);
      }
    });
}

function renderInstallmentHint(
  row: HTMLElement,
  session: RenderRowSession,
  hint: (installment: Installment) => ConsumerCreditsHint,
  selectedInstallment: Installment,
): void {
  const hintElement = row.querySelector<HTMLElement>(`#${HINT_ID}`);
  if (!hintElement) {
    return;
  }

  try {
    const hintContent = hint(selectedInstallment);
    if (typeof hintContent === 'string') {
      hintElement.textContent = hintContent;
    } else {
      hintElement.replaceChildren(el('strong', { text: hintContent.emphasis }), hintContent.suffix);
    }
    hintElement.style.display = hintContent ? 'block' : 'none';
    session.recordConsumerCreditsHint(!!hintContent, hintContent ? undefined : NO_HINT_CONTENT);
  } catch (error) {
    hintElement.textContent = '';
    hintElement.style.display = 'none';
    session.recordConsumerCreditsHint(false, error);
  }
}

function applySelectedInstallmentDetails(
  row: HTMLElement,
  paymentMethod: PaymentMethod,
  deps: VariantViewDeps,
  session: RenderRowSession,
): void {
  try {
    renderDueDate(row, paymentMethod, deps);
    session.recordConsumerCreditsDueDate(true);
  } catch (error) {
    session.recordConsumerCreditsDueDate(false, error);
  }

  const legal = row.querySelector<HTMLElement>(`#${LEGAL_TEXT_ID}`);
  if (legal) {
    legal.style.display = 'block';
  }
}

export function buildConsumerCreditsRow(
  paymentMethod: PaymentMethod,
  deps: VariantViewDeps,
  presentation: RowPresentation,
  session: RenderRowSession,
  installmentOptions: (paymentMethod: PaymentMethod) => InstallmentOption[],
  hint: (installment: Installment) => ConsumerCreditsHint,
): HTMLElement {
  const row = buildInteractiveRow(paymentMethod, deps, presentation, session);
  try {
    row.appendChild(buildDetailsSection(paymentMethod, deps, installmentOptions(paymentMethod)));
    session.recordConsumerCreditsDetails(true);
  } catch (error) {
    session.recordConsumerCreditsDetails(false);
    throw error;
  }
  wireConsumerCredits(row, paymentMethod, deps, session, hint);
  return row;
}
