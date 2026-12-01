const path = require('path');
const { loadFile } = require('../helpers/load-file');

const Dispatcher = loadFile(
  path.resolve(process.cwd(), 'assets/js/checkouts/mp-checkout-fields-dispatcher.js'),
  'MPCheckoutFieldsDispatcher',
);

describe('MPCheckoutFieldsDispatcher', () => {
  it.each(['dom', 'card-form', 'dispatch-only'])('preserves legacy events without detail in %s mode', (mode) => {
    const details = [];
    const listener = (event) => details.push(event.detail);
    document.addEventListener('mp_checkout_field_test', listener);
    try {
      const field = document.createElement('input');
      if (mode === 'dom') {
        Dispatcher.addEventListenerDispatcher(field, 'change', 'test');
        field.dispatchEvent(new Event('change'));
      } else if (mode === 'card-form') {
        let callback;
        Dispatcher.addEventListenerDispatcher({ on: (_, cb) => { callback = cb; } }, 'change', 'test', { isUsingCardForm: true });
        callback({});
      } else {
        Dispatcher.addEventListenerDispatcher(null, 'change', 'test', { onlyDispatch: true });
      }
      expect(details).toEqual([null]);
    } finally {
      document.removeEventListener('mp_checkout_field_test', listener);
    }
  });
});
