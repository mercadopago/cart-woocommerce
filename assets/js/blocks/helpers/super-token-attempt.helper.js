/**
 * One Super Token payment attempt of the card block (custom.block.js).
 *
 * Same consistency checks as the Mercado Pago row (MPCheckoutProFastPayments captureAttempt /
 * hasAttemptProof) and the Classic card row (event-handler.js captureSuperTokenContext /
 * completeSuperTokenRequest): an attempt is sent only with the method, fields and proof it was
 * authorized for. The authorizer can resolve without writing a proof (the simplified authentication
 * expired, AuthorizePayment.ts), so an earlier attempt's proof must never reach the payment data.
 * This is not an authorization control: the payment API stays the authority on the token
 * (docs/agent/traps.md).
 *
 * The fields are read as the Blocks payment data sends them: every input of #mercadopago-utilities,
 * also those disabled by the payment step's fieldset while onPaymentSetup runs.
 */
// Module constants, not static fields: the Blocks sources target ES2020.
const ATTEMPT_FIELDS = ['amount', 'payment_method_id', 'payment_type_id', 'installments'];
const PROOF_FIELD = 'authorized_pseudotoken';
// The SDK authorization in progress: the next one waits for it, since the authorizer writes the
// proof by id after awaiting the SDK (card row pattern, event-handler.js authorizeSuperTokenPayment).
let authorizationInProgress = null;

const readField = (scope, field) => {
  const inputs = scope?.querySelectorAll?.(`input[name="mercadopago_custom[${field}]"]`) ?? [];
  if (inputs.length !== 1) return '';
  const input = inputs[0];
  const value = field === 'amount' ? input.dataset?.mpFastPaymentsBlocksAmount ?? input.value : input.value;
  return typeof value === 'string' ? value.trim() : '';
};
const readSuperTokenAmount = (scope) => readField(scope, 'amount');

/**
 * Starts a new attempt and makes any earlier one obsolete.
 *
 * @param {object} options
 * @param {{ current: object|null }} options.ref holds the attempt in progress; set it to null when
 *   the payment method unmounts
 * @param {() => (Element|null)} options.inputs the #mercadopago-utilities element the payment data is read from
 * @param {object} options.paymentMethods the Super Token runtime (MPSuperTokenPaymentMethods)
 */
const beginSuperTokenAttempt = ({ ref, inputs, paymentMethods }) => {
  const capture = () => {
    const scope = inputs();
    return {
      scope,
      token: paymentMethods?.getActivePaymentMethod?.()?.token ?? '',
      fields: ATTEMPT_FIELDS.map((field) => readField(scope, field)),
    };
  };
  const start = capture();

  const attempt = {
    /** Another attempt started, the method unmounted, or the method or its fields changed. */
    isObsolete() {
      if (ref.current !== attempt || !start.scope?.isConnected) return true;
      const now = capture();
      return now.scope !== start.scope
        || now.token !== start.token
        || now.fields.some((value, index) => value !== start.fields[index]);
    },

    clearProof() {
      const name = `mercadopago_custom[${PROOF_FIELD}]`;
      start.scope?.querySelectorAll?.('input').forEach((input) => {
        if (input.name === name) input.value = '';
      });
    },

    /** Still current, with the proof of its own token and complete Super Token payment data. */
    hasProof() {
      if (!start.token || attempt.isObsolete()) return false;
      const field = (name) => readField(start.scope, name);
      const [amount, methodId, typeId, installments] = ATTEMPT_FIELDS.map(field);
      return field(PROOF_FIELD) === start.token
        && field('checkout_type') === 'super_token'
        && amount !== '' && methodId !== '' && typeId !== ''
        && (typeId !== 'credit_card' || Number(installments) > 0);
    },

    /**
     * The authenticator for the finalizer: an obsolete attempt or another token does not
     * authorize, an earlier authorization finishes first, and the previous proof is cleared right
     * before the SDK call.
     */
    authenticator(authenticator) {
      if (!authenticator) return authenticator;
      return {
        authorizePayment: async (token) => {
          if (token !== start.token || attempt.isObsolete()) return;
          const previous = authorizationInProgress;
          const authorization = (async () => {
            if (previous) await previous.catch(() => undefined);
            if (attempt.isObsolete()) return;
            attempt.clearProof();
            await authenticator.authorizePayment(token);
          })();
          authorizationInProgress = authorization;
          try {
            await authorization;
          } finally {
            if (authorizationInProgress === authorization) authorizationInProgress = null;
          }
        },
        setSuperTokenValidation: (value) => {
          if (!attempt.isObsolete()) authenticator.setSuperTokenValidation(value);
        },
      };
    },

    /**
     * The finalizer's error effects (list reset, last exception, error notice) for this attempt
     * only: the runtime is shared, so a late failure must not reset a newer selection or CVV.
     */
    errorHandlers(trigger, errorHandler) {
      // The reset runs before the exception is reported and can make the attempt look obsolete.
      let handlingCurrentError = false;
      return {
        triggerHandler: {
          resetSuperTokenOnError: (...args) => {
            if (attempt.isObsolete()) return;
            handlingCurrentError = true;
            trigger?.resetSuperTokenOnError?.(...args);
          },
          setLastException: (...args) => {
            if (handlingCurrentError) trigger?.setLastException?.(...args);
          },
        },
        errorHandler: {
          handleError: (error) => {
            if (!attempt.isObsolete()) errorHandler?.handleError?.(error);
          },
        },
      };
    },
  };

  ref.current = attempt;
  attempt.clearProof();
  return attempt;
};

export { beginSuperTokenAttempt, readSuperTokenAmount };
