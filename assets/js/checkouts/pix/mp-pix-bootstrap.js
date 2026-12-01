/* Keep a bounded handoff to the Smart Pix bundle while conventional Pix is available. */
(() => {
  const watchdogAttribute = 'data-mp-smart-pix-bootstrap-watching';
  const attribute = 'data-mp-smart-pix-bootstrap';
  const reasonAttribute = 'data-mp-smart-pix-fallback-reason';
  const assetLoadFailedReason = 'asset_load_failed';
  const selector = `#mp-checkout-pix-root[${attribute}="pending"]`;
  const pending = new Map();
  // Preserve the deadline for taking over the current checkout without a new buyer intent.
  const maxWaitMs = 30000;
  const smartPixScriptId = 'wc_mercadopago_smart_pix-js';
  let scriptLoadFailed = false;

  if (document.documentElement.hasAttribute(watchdogAttribute)
    || typeof MutationObserver !== 'function') return;

  document.documentElement.setAttribute(watchdogAttribute, '');

  const release = (host) => {
    if (!pending.has(host)) return;
    clearTimeout(pending.get(host));
    pending.delete(host);
  };

  const fallBack = (host, reason = null) => {
    if (host.getAttribute(attribute) === 'pending') {
      if (reason) host.setAttribute(reasonAttribute, reason);
      host.setAttribute(attribute, 'fallback');
    }
    release(host);
  };

  const fallBackAll = (reason = null) => pending.forEach((timer, host) => fallBack(host, reason));

  const observeHost = (host) => {
    if (!host.isConnected || pending.has(host) || !host.matches(selector)) return;
    // A script failure is terminal for this page, including hosts mounted later.
    if (scriptLoadFailed) {
      fallBack(host, assetLoadFailedReason);
      return;
    }
    pending.set(host, setTimeout(() => fallBack(host), maxWaitMs));
  };

  // The bundle can recover CSS independently. Only a script error ends this handoff early.
  const onAssetError = (event) => {
    if (event.target?.tagName !== 'SCRIPT' || event.target.id !== smartPixScriptId) return;
    scriptLoadFailed = true;
    fallBackAll(assetLoadFailedReason);
  };

  const discover = (node) => {
    if (node.nodeType !== 1) return;
    if (node.matches(selector)) observeHost(node);
    node.querySelectorAll(selector).forEach(observeHost);
  };

  const observer = new MutationObserver((records) => {
    pending.forEach((timer, host) => {
      if (!host.isConnected || host.getAttribute(attribute) !== 'pending') release(host);
    });
    records.forEach((record) => record.addedNodes.forEach(discover));
  });

  const resume = () => {
    observer.observe(document.documentElement, {
      childList: true,
      subtree: true,
      attributes: true,
      attributeFilter: [attribute],
    });
    document.querySelectorAll(selector).forEach(observeHost);
  };

  const onPageShow = (event) => {
    if (event.persisted) resume();
  };
  const onPageHide = (event) => {
    observer.disconnect();
    fallBackAll();
    if (!event.persisted) {
      document.documentElement.removeAttribute(watchdogAttribute);
      window.removeEventListener('pagehide', onPageHide);
      window.removeEventListener('pageshow', onPageShow);
      document.removeEventListener('error', onAssetError, true);
    }
  };
  window.addEventListener('pagehide', onPageHide);
  window.addEventListener('pageshow', onPageShow);
  // Resource errors do not bubble; only the capture phase sees the failed script or stylesheet.
  document.addEventListener('error', onAssetError, true);
  resume();
})();
