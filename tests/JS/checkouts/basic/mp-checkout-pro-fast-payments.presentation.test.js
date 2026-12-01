const { MPCheckoutProFastPayments } = require('../../../../assets/js/checkouts/basic/mp-checkout-pro-fast-payments');
const { V21SavedCardsView } = require('@super-token/adapters/view/v2.1/SavedCardsView');
const { buildViewDeps, buildEmailListener } = require('../super-token/adapters/view/fixtures');
const { accountMoney } = require('../super-token/core/fixtures');

describe('Checkout Pro presentation over the real saved-method view', () => {
  let controller;

  afterEach(() => {
    controller?.undecorateHost(document.body);
    jest.restoreAllMocks();
    delete window.wc_mercadopago_supertoken_bundle_params;
    document.body.replaceChildren();
  });

  test('one non-card method uses the plural saved-method title only while hosted in Checkout Pro', () => {
    const root = document.createElement('div');
    document.body.appendChild(root);
    const deps = buildViewDeps({ emailListener: buildEmailListener() });
    const view = new V21SavedCardsView(deps);
    view.render({ container: root, paymentMethods: [accountMoney()] });
    const block = root.querySelector('.mp-super-token-block--other-mp');
    const title = block.querySelector('.mp-super-token-block__title');
    const email = block.querySelector('.mp-super-token-block__email');
    const originalLabel = block.getAttribute('aria-label');
    expect(title.textContent).toBe('Meio de pagamento salvo');

    window.wc_mercadopago_supertoken_bundle_params = { payment_methods_list_text: 'Meios de pagamento salvos' };
    controller = new MPCheckoutProFastPayments({ win: window, doc: document, params: {}, $: null });
    controller.placeOtherOption(root);
    controller.placeOtherOption(root);

    expect(title.textContent).toBe('Meios de pagamento salvos');
    expect(block.getAttribute('aria-label')).toBe('Meios de pagamento salvos');
    expect(block.querySelector('.mp-super-token-block__email')).toBe(email);
    expect(block.querySelectorAll('.mp-fp-cho-pro-other')).toHaveLength(1);
    expect(block.lastElementChild.classList.contains('mp-fp-cho-pro-other')).toBe(true);

    controller.undecorateHost(root);
    expect(title.textContent).toBe('Meio de pagamento salvo');
    expect(block.getAttribute('aria-label')).toBe(originalLabel);
    expect(root.querySelector('.mp-fp-cho-pro-other')).toBeNull();
  });
});
