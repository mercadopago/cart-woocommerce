const React = require('react');

describe('Blocks register elements from the WordPress React instance', () => {
  const registerPaymentMethod = jest.fn();
  let createElement;

  beforeAll(() => {
    window.React = React;
    window.wp = { element: React, htmlEntities: { decodeEntities: value => value }, data: {} };
    window.wc = {
      wcBlocksRegistry: { registerPaymentMethod },
      wcSettings: { getSetting: () => ({ title: 'Test', params: {}, supports: [] }) },
      blocksCheckout: {},
      wcBlocksData: {},
    };
    createElement = jest.spyOn(React, 'createElement');
  });

  afterAll(() => {
    createElement.mockRestore();
    delete window.React;
    delete window.wp;
    delete window.wc;
  });

  test.each(['basic', 'credits', 'custom', 'pix', 'pse', 'ticket', 'yape'])('%s bundle', gateway => {
    registerPaymentMethod.mockClear();
    createElement.mockClear();
    require(`../../../build/${gateway}.block.js`);

    expect(registerPaymentMethod).toHaveBeenCalledTimes(1);
    const [method] = registerPaymentMethod.mock.calls[0];
    const hostElements = createElement.mock.results.map(result => result.value);
    for (const element of [method.label, method.content, method.edit]) {
      expect(React.isValidElement(element)).toBe(true);
      expect(hostElements).toContain(element);
    }
  });
});
