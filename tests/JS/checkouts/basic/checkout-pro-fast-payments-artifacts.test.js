/**
 * The distributed Checkout Pro Fast Payments artifacts send the same metric values as the source.
 *
 * Merchants run the committed builds, not the sources: build/basic.block.js (Blocks, which bundles
 * the Classic controller) and mp-checkout-pro-fast-payments.min.js (Classic / Order Pay). A stale
 * Blocks bundle once sent the free-form `error.message` in MP_CHO_PRO_FAST_PAYMENTS_DESELECT_ERROR and
 * _FINALIZE_ERROR while the source sent `error.name` (PR #1517 review). A message can carry runtime
 * details, so these metrics must never send one. Rebuild with `npm run build`.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '../../../..');
const ARTIFACTS = [
  'build/basic.block.js',
  'assets/js/checkouts/basic/mp-checkout-pro-fast-payments.min.js',
];
// The optional third argument is the captured row context, not part of the metric value.
const METRIC_CALL = /sendMetric\(\s*["'](MP_CHO_PRO_FAST_PAYMENTS_[A-Z0-9_]+)["']\s*,([^,)]*)(?:,[^)]*)?\)/g;

function metricCalls(file) {
  const content = fs.readFileSync(path.join(ROOT, file), 'utf8');
  return Array.from(content.matchAll(METRIC_CALL), ([, name, value]) => ({ name, value: value.trim() }));
}

describe.each(ARTIFACTS)('distributed artifact %s', (file) => {
  test('reports the error metrics with the error name only', () => {
    const calls = metricCalls(file);
    ['MP_CHO_PRO_FAST_PAYMENTS_DESELECT_ERROR', 'MP_CHO_PRO_FAST_PAYMENTS_FINALIZE_ERROR'].forEach((name) => {
      const values = calls.filter((call) => call.name === name).map((call) => call.value);
      expect(values.length).toBeGreaterThan(0);
      values.forEach((value) => expect(value).toMatch(/^\w+\?\.name\|\|"unknown"$/));
    });
  });

  test('sends no error message in any Fast Payments metric', () => {
    const withMessage = metricCalls(file).filter((call) => /\.message\b/.test(call.value));

    expect(withMessage).toEqual([]);
  });
});
