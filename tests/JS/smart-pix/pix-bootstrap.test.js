const source = '../../../assets/js/checkouts/pix/mp-pix-bootstrap.js';
const attribute = 'data-mp-smart-pix-bootstrap';
const watchdogAttribute = 'data-mp-smart-pix-bootstrap-watching';

function mount(busy = null, id = 'mp-checkout-pix-root') {
  const host = document.createElement('div');
  host.id = id;
  host.setAttribute(attribute, 'pending');
  host.className = 'merchant-layout';
  host.style.setProperty('padding', '7px', 'important');
  if (busy !== null) host.setAttribute('aria-busy', busy);
  host.innerHTML = '<pix-template></pix-template><div id="mp-smart-pix-root" hidden></div>';
  document.body.appendChild(host);
  return host;
}

function failToLoad(tagName, id) {
  const asset = document.createElement(tagName);
  asset.id = id;
  document.head.appendChild(asset);
  asset.dispatchEvent(new Event('error'));
  return asset;
}

function start() {
  jest.isolateModules(() => require(source));
}

beforeEach(() => {
  jest.useFakeTimers();
  document.body.innerHTML = '';
  document.documentElement.removeAttribute(watchdogAttribute);
});

afterEach(() => {
  window.dispatchEvent(new Event('pagehide'));
  jest.useRealTimers();
  document.body.innerHTML = '';
});

it('bounds the handoff while preserving conventional Pix and its aria state', () => {
  const host = mount();
  start();
  expect(document.documentElement.hasAttribute(watchdogAttribute)).toBe(true);
  expect(host.getAttribute('aria-busy')).toBeNull();
  expect(host.getAttribute(attribute)).toBe('pending');
  jest.advanceTimersByTime(29999);
  expect(host.getAttribute(attribute)).toBe('pending');
  jest.advanceTimersByTime(1);
  expect(host.getAttribute(attribute)).toBe('fallback');
  expect(host.hasAttribute('aria-busy')).toBe(false);
  expect(host.className).toBe('merchant-layout');
  expect(host.style.getPropertyValue('padding')).toBe('7px');
  expect(host.style.getPropertyPriority('padding')).toBe('important');
  expect(host.querySelector('pix-template').hasAttribute('hidden')).toBe(false);
});

it('watches PHP fragments and later Blocks mounts without marking them busy', async () => {
  start();
  const container = document.createElement('section');
  container.appendChild(mount());
  document.body.appendChild(container);
  await Promise.resolve();
  const host = container.firstElementChild;
  expect(host.getAttribute('aria-busy')).toBeNull();
  jest.advanceTimersByTime(30000);
  expect(host.getAttribute(attribute)).toBe('fallback');
});

it.each([null, 'false', 'true'])('hands off without taking ownership of aria-busy=%s', async (busy) => {
  const host = mount(busy);
  start();
  expect(host.getAttribute('aria-busy')).toBe(busy);
  host.setAttribute(attribute, 'complete');
  await Promise.resolve();
  expect(host.getAttribute('aria-busy')).toBe(busy);
  expect(jest.getTimerCount()).toBe(0);
  jest.advanceTimersByTime(30000);
  expect(host.getAttribute(attribute)).toBe('complete');
});

it('preserves an accessibility update made by another consumer', async () => {
  const host = mount();
  start();
  host.setAttribute('aria-busy', 'false');
  host.setAttribute(attribute, 'complete');
  await Promise.resolve();
  expect(host.getAttribute('aria-busy')).toBe('false');
});

it('cleans detached hosts and arms a new bounded wait if they are inserted again', async () => {
  const host = mount();
  start();
  host.remove();
  await Promise.resolve();
  expect(jest.getTimerCount()).toBe(0);
  expect(host.hasAttribute('aria-busy')).toBe(false);
  document.body.appendChild(host);
  await Promise.resolve();
  expect(host.getAttribute('aria-busy')).toBeNull();
  jest.advanceTimersByTime(30000);
  expect(host.getAttribute(attribute)).toBe('fallback');
});

it('leaves unrelated elements and completed presentations unchanged', async () => {
  const other = mount(null, 'another-gateway');
  const complete = mount();
  complete.setAttribute(attribute, 'complete');
  start();
  document.body.appendChild(document.createTextNode('theme content'));
  await Promise.resolve();
  expect(other.hasAttribute('aria-busy')).toBe(false);
  expect(complete.hasAttribute('aria-busy')).toBe(false);
  expect(jest.getTimerCount()).toBe(0);
});

it('does not duplicate ownership if the head script is included twice', () => {
  mount();
  start();
  start();
  expect(jest.getTimerCount()).toBe(1);
});

it('releases pending presentation when leaving', () => {
  const host = mount('false');
  start();
  window.dispatchEvent(new Event('pagehide'));
  expect(host.getAttribute(attribute)).toBe('fallback');
  expect(host.getAttribute('aria-busy')).toBe('false');
  expect(document.documentElement.hasAttribute(watchdogAttribute)).toBe(false);
  expect(jest.getTimerCount()).toBe(0);
});

it('recovers observation for new checkout fragments after history-cache restoration', async () => {
  const old = mount();
  start();
  window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
  expect(old.getAttribute(attribute)).toBe('fallback');
  window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
  old.remove();
  const fresh = mount();
  await Promise.resolve();
  expect(document.documentElement.hasAttribute(watchdogAttribute)).toBe(true);
  expect(fresh.getAttribute('aria-busy')).toBeNull();
  jest.advanceTimersByTime(30000);
  expect(fresh.getAttribute(attribute)).toBe('fallback');
});

it('keeps conventional Pix available when observation is unsupported', () => {
  const observer = global.MutationObserver;
  try {
    global.MutationObserver = undefined;
    const host = mount();
    start();
    expect(document.documentElement.hasAttribute(watchdogAttribute)).toBe(false);
    expect(host.hasAttribute('aria-busy')).toBe(false);
    expect(jest.getTimerCount()).toBe(0);
  } finally {
    global.MutationObserver = observer;
  }
});

it('ends the handoff immediately when the Smart Pix script fails to load', () => {
  const host = mount();
  start();

  failToLoad('script', 'wc_mercadopago_smart_pix-js');

  expect(host.getAttribute(attribute)).toBe('fallback');
  expect(host.hasAttribute('aria-busy')).toBe(false);
  expect(jest.getTimerCount()).toBe(0);
});

it('lets the bundle recover a CSS error for present and later hosts', async () => {
  const host = mount();
  start();
  failToLoad('link', 'wc_mercadopago_smart_pix-css');
  host.remove();
  const replacement = mount();
  await Promise.resolve();

  expect(replacement.getAttribute(attribute)).toBe('pending');
  expect(replacement.hasAttribute('aria-busy')).toBe(false);
  expect(replacement.hasAttribute('data-mp-smart-pix-fallback-reason')).toBe(false);
  expect(replacement.querySelector('pix-template').hasAttribute('hidden')).toBe(false);
  replacement.setAttribute(attribute, 'complete');
  await Promise.resolve();
  expect(jest.getTimerCount()).toBe(0);
});

it('keeps waiting for the bundle when another asset fails to load', () => {
  // Given a pending Pix host waiting for the bundle
  const host = mount();
  start();

  // When an unrelated script fails to load
  failToLoad('script', 'theme-analytics-js');

  // Then the Smart Pix presentation keeps its bounded wait
  expect(host.getAttribute(attribute)).toBe('pending');
  expect(jest.getTimerCount()).toBe(1);
});

it('tags hosts released by an asset failure with the asset reason', () => {
  // Given a pending Pix host waiting for the bundle
  const host = mount();
  start();

  // When the Smart Pix script fails to load
  failToLoad('script', 'wc_mercadopago_smart_pix-js');

  // Then the bundle can tell an asset failure from a slow page
  expect(host.getAttribute('data-mp-smart-pix-fallback-reason')).toBe('asset_load_failed');
});

it('releases a host mounted after an asset failure at once', async () => {
  // Given the Smart Pix script already failed to load
  start();
  failToLoad('script', 'wc_mercadopago_smart_pix-js');

  // When Blocks mounts, or Classic re-renders, the Pix host afterwards
  const host = mount('false');
  await Promise.resolve();

  // Then conventional Pix shows without the 30-second wait
  expect(host.getAttribute(attribute)).toBe('fallback');
  expect(host.getAttribute('data-mp-smart-pix-fallback-reason')).toBe('asset_load_failed');
  expect(host.getAttribute('aria-busy')).toBe('false');
  expect(jest.getTimerCount()).toBe(0);
});

it('leaves no reason when the wait ends without an asset failure', () => {
  // Given a pending Pix host and no asset failure
  const host = mount();
  start();

  // When the wait reaches its cap
  jest.advanceTimersByTime(30000);

  // Then only the fallback marker is set, so the bundle reports a slow page
  expect(host.getAttribute(attribute)).toBe('fallback');
  expect(host.hasAttribute('data-mp-smart-pix-fallback-reason')).toBe(false);
});
