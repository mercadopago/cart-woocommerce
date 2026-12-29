/**
 * CDN mitigation for plugins 8.11.0 and 8.11.1 (Classic and Order Pay checkouts).
 *
 * In the Checkout Pro Fast Payments treatment, those plugins move the card row's payment box (the
 * Super Token list) into the Mercado Pago row, mark it `mp-fp-cho-pro-host`, show it with inline
 * `display: flex !important` and hide the Checkout Pro box. A click on the Mercado Pago radio that
 * is already checked makes WooCommerce checkout.js (`payment_method_selected`) slide the visible
 * boxes up (the list) and the checked row's box down (the Checkout Pro content). The method did not
 * change, so the plugin is never told; its "Place order" then refuses the submit with a message
 * written into the hidden list. This guard shows the list again right after that handler.
 *
 * Inert when the plugin restores the list by itself: the plugin fix publishes
 * `wc_mercadopago_checkout_pro_fast_payments_params.host_guard`. The Blocks checkout has no payment
 * boxes, so nothing there matches. Only inline styles are compared: they are what the plugin writes,
 * so a restoration always ends consistent and its own mutations never restore again.
 */

/** The two jQuery effects calls the guard needs on WooCommerce's jQuery. */
export type ChoProHostJQuery = (element: Element) => {
  stop(clearQueue: boolean, jumpToEnd: boolean): unknown;
  is(selector: string): boolean;
};

export interface ChoProHostGuardDeps {
  document: Document;
  MutationObserver: typeof MutationObserver | undefined;
  /** Read when used: WooCommerce's jQuery may load after the runtime. */
  jQuery(): ChoProHostJQuery | undefined;
  /** The plugin restores the hosted list itself. */
  pluginGuardsHost(): boolean;
  reportRestored(): void;
}

export const CHO_PRO_HOST_SELECTORS = {
  basicRadio: '#payment_method_woo-mercado-pago-basic',
  basicBox: 'div.payment_box.payment_method_woo-mercado-pago-basic',
  host: 'div.payment_box.payment_method_woo-mercado-pago-custom.mp-fp-cho-pro-host',
} as const;

export class ChoProHostGuard {
  private observer: MutationObserver | null = null;

  // One report per page: without jQuery a running slide is restored on each of its frames.
  private reported = false;

  constructor(private readonly deps: ChoProHostGuardDeps) {}

  /** Watches the page's inline styles; false when nothing needs or allows watching. */
  start(): boolean {
    if (this.observer || this.deps.pluginGuardsHost()) return false;
    const Observer = this.deps.MutationObserver;
    // The document element exists even when the runtime loads before <body>; the payment section
    // is replaced on every updated_checkout, so no element of it can be observed directly.
    const root = this.deps.document.documentElement;
    if (!Observer || !root) return false;

    this.observer = new Observer((records) => this.onMutations(records));
    this.observer.observe(root, { subtree: true, attributes: true, attributeFilter: ['style'] });
    return true;
  }

  stop(): void {
    this.observer?.disconnect();
    this.observer = null;
  }

  /** Shows the hosted list again when the Mercado Pago row is still checked; true if it did. */
  restore(): boolean {
    const { basicRadio, basicBox, host } = CHO_PRO_HOST_SELECTORS;
    const doc = this.deps.document;
    const radio = doc.querySelector<HTMLInputElement>(basicRadio);
    const box = doc.querySelector<HTMLElement>(basicBox);
    const list = doc.querySelector<HTMLElement>(host);
    if (!radio?.checked || !box || !list) return false;
    // Hosted means inside the Mercado Pago row; elsewhere the plugin is giving it back.
    const row = box.closest('li');
    if (!row || list.closest('li') !== row) return false;
    if (this.isShown(list, box)) return false;

    // End any running slide first: jumping to its end applies its own display, overwritten below.
    const $ = this.deps.jQuery();
    $?.(box).stop(true, true);
    $?.(list).stop(true, true);
    box.style.display = 'none';
    list.style.setProperty('display', 'flex', 'important');
    if (!this.reported) {
      this.reported = true;
      this.deps.reportRestored();
    }
    return true;
  }

  private onMutations(records: MutationRecord[]): void {
    try {
      if (this.deps.pluginGuardsHost()) {
        this.stop();
        return;
      }
      if (!records.some((record) => this.isPaymentBox(record.target))) return;
      this.restore();
    } catch (error) {
      // The mitigation never breaks the checkout; the plugin's own flow stays as it was.
    }
  }

  private isPaymentBox(node: Node): boolean {
    const element = node as Element;
    return typeof element.matches === 'function'
      && (element.matches(CHO_PRO_HOST_SELECTORS.basicBox) || element.matches(CHO_PRO_HOST_SELECTORS.host));
  }

  private isShown(list: HTMLElement, box: HTMLElement): boolean {
    const $ = this.deps.jQuery();
    if ($ && ($(list).is(':animated') || $(box).is(':animated'))) return false;
    return box.style.display === 'none'
      && list.style.getPropertyValue('display') === 'flex'
      && list.style.getPropertyPriority('display') === 'important';
  }
}
