/* globals wc_mercadopago_woocommerce_scripts_params, wc_mercadopago_supertoken_params */
(function () {
    // Only fixed server-selected environments can influence the CDN namespace.
    const SUPER_TOKEN_BUNDLE_ENV = typeof wc_mercadopago_supertoken_params !== 'undefined'
        && wc_mercadopago_supertoken_params.environment === 'homologation' ? 'homol' : 'v1';
    const SUPER_TOKEN_STORAGE_BASE_URL = `https://http2.mlstatic.com/storage/${SUPER_TOKEN_BUNDLE_ENV}/mercadopago/woocommerce/scripts`;
    const SUPER_TOKEN_CSS_ID = 'wc_mercadopago_supertoken_bundle_css';
    const SUPER_TOKEN_JS_ID = 'wc_mercadopago_supertoken_bundle_js';
    const LOAD_SUPER_TOKEN = typeof wc_mercadopago_supertoken_params === 'undefined'
        || wc_mercadopago_supertoken_params.load_super_token !== 'disabled';
    const LOAD_SMART_PIX = typeof wc_mercadopago_supertoken_params !== 'undefined'
        && wc_mercadopago_supertoken_params.load_smart_pix === 'enabled';
    const SMART_PIX_METRIC_PAGE_PATH = LOAD_SMART_PIX
        ? wc_mercadopago_supertoken_params.smart_pix_metric_page_path : undefined;
    const CORE_MONITOR_URL = 'https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/big';

    const METRIC_LOAD_SUPER_TOKEN_BUNDLE_CSS = 'load_super_token_bundle_css';
    const METRIC_LOAD_SUPER_TOKEN_BUNDLE_JS = 'load_super_token_bundle_js';
    const METRIC_LOAD_SUPER_TOKEN_BUNDLE = 'load_super_token_bundle';
    const METRIC_STATUS_SUCCESS = 'true';
    const METRIC_STATUS_FAILURE = 'false';

    const SUPER_TOKEN_BUNDLE_CSS_FILENAME = '/super-token.bundle.min.css';
    const SUPER_TOKEN_BUNDLE_JS_FILENAME  = '/super-token.bundle.min.js';


    function getWooCommerceScriptsParams() {
        if (typeof wc_mercadopago_woocommerce_scripts_params === 'undefined') {
            return {};
        }

        return wc_mercadopago_woocommerce_scripts_params;
    }

    // Telemetry keeps the plugin-wide `prod`/`homol` tag (MetricContext) so dashboards keep matching.
    function getMetricEnvironment() {
        return SUPER_TOKEN_BUNDLE_ENV === 'homol' ? 'homol' : 'prod';
    }

    function getSmartPixMetricPagePath() {
        const orderPayPath = SMART_PIX_METRIC_PAGE_PATH;
        if (orderPayPath === undefined) {
            // Older parameters lack the canonical route for the default Order Pay endpoint.
            return window.location.pathname.replace(/\/order-pay\/\d+(?=\/|$)\/?/, '/order-pay/');
        }

        // The server supplies a relative route, including for a store's custom Order Pay slug.
        return typeof orderPayPath === 'string' && /^\/(?!\/)[A-Za-z0-9._~%/-]*$/.test(orderPayPath)
            ? orderPayPath : '/';
    }

    function sendMetric(metricName, payload) {
        const url = `${CORE_MONITOR_URL}/${metricName}`;
        const body = JSON.stringify(payload);

        try {
            if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
                navigator.sendBeacon(url, body);
                return;
            }

            if (typeof fetch === 'function') {
                fetch(url, {
                    method: 'POST',
                    body: body,
                    headers: { 'Content-Type': 'application/json' },
                    keepalive: true,
                });
                return;
            }
        } catch (error) {
            // Intentionally swallow telemetry errors to avoid breaking checkout flow.
        }
    }

    function buildMetricPayload(value, message, pagePath = window.location.pathname) {
        const scriptsParams = getWooCommerceScriptsParams();

        return {
            value: `${value}`,
            message: `${message}`,
            plugin_version: scriptsParams.plugin_version || '',
            platform: {
                name: 'woocommerce',
                uri: scriptsParams.theme || '',
                version: scriptsParams.platform_version || '',
                url: `${window.location.origin}${pagePath}`,
            },
            details: {
                site_id: scriptsParams.site_id || '',
                environment: getMetricEnvironment(),
                cust_id: scriptsParams.cust_id || '',
            },
        };
    }

    function trackMetric(metricName, value, message, pagePath) {
        const payload = buildMetricPayload(value, message, pagePath);
        sendMetric(metricName, payload);
    }

    function setAssetAttributes(element, attributes) {
        Object.keys(attributes).forEach(function (key) {
            element[key] = attributes[key];
        });
    }

    function loadAsset(config) {
        if (document.getElementById(config.id)) {
            return;
        }

        const assetTag = document.createElement(config.tagName);
        assetTag.setAttribute('id', config.id);
        setAssetAttributes(assetTag, config.attributes);

        assetTag.onerror = function () {
            trackMetric(config.metricName, METRIC_STATUS_FAILURE, config.errorMessage, config.metricPagePath?.());
        };

        assetTag.onload = function () {
            trackMetric(config.metricName, METRIC_STATUS_SUCCESS, config.successMessage, config.metricPagePath?.());
        };

        document.head.appendChild(assetTag);
    }

    function loadSuperTokenCss(baseUrl) {
        loadAsset({
            id: SUPER_TOKEN_CSS_ID,
            tagName: 'link',
            attributes: {
                rel: 'stylesheet',
                href: baseUrl + SUPER_TOKEN_BUNDLE_CSS_FILENAME,
                media: 'all',
            },
            metricName: METRIC_LOAD_SUPER_TOKEN_BUNDLE_CSS,
            successMessage: 'Super token bundle css loaded successfully',
            errorMessage: 'Unable to load super token bundle css on page',
        });
    }

    function loadSuperTokenJs(baseUrl) {
        loadAsset({
            id: SUPER_TOKEN_JS_ID,
            tagName: 'script',
            attributes: {
                src: baseUrl + SUPER_TOKEN_BUNDLE_JS_FILENAME,
                defer: true,
            },
            metricName: METRIC_LOAD_SUPER_TOKEN_BUNDLE_JS,
            successMessage: 'Super token bundle js loaded successfully',
            errorMessage: 'Unable to load super token bundle js on page',
        });
    }

    function loadSmartPixAssets(baseUrl) {
        loadAsset({
            id: 'wc_mercadopago_smart_pix-css',
            tagName: 'link',
            attributes: {
                rel: 'stylesheet',
                href: baseUrl + '/smart-pix.bundle.min.css',
                media: 'all',
                crossOrigin: 'anonymous',
            },
            metricName: 'load_smart_pix_bundle_css',
            metricPagePath: getSmartPixMetricPagePath,
            successMessage: 'Smart Pix bundle css loaded successfully',
            errorMessage: 'Unable to load Smart Pix bundle css on page',
        });
        loadAsset({
            id: 'wc_mercadopago_smart_pix-js',
            tagName: 'script',
            attributes: {
                src: baseUrl + '/smart-pix.bundle.min.js',
                defer: true,
            },
            metricName: 'load_smart_pix_bundle_js',
            metricPagePath: getSmartPixMetricPagePath,
            successMessage: 'Smart Pix bundle js loaded successfully',
            errorMessage: 'Unable to load Smart Pix bundle js on page',
        });
    }

    // The Super Token A/B is over: retire its arms before any new bundle or tracking runs. Only its
    // own values: the cookie now carries the cho_pro_* arm of the Fast Payments test in the Checkout
    // Pro row, which the scripts bundle writes and must survive every page load.
    try {
        if (LOAD_SUPER_TOKEN && /(?:^|;\s*)mp_st_variant=(?:v2|v2\.1|fetch_failed)(?:;|$)/.test(document.cookie)) {
            document.cookie = 'mp_st_variant=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/;SameSite=Lax;Secure';
        }
    } catch (_) {
        // Cookie restrictions must not block checkout assets.
    }

    try {
        if (LOAD_SUPER_TOKEN) {
            const baseUrl = SUPER_TOKEN_STORAGE_BASE_URL + '/v1';
            loadSuperTokenCss(baseUrl);
            loadSuperTokenJs(baseUrl);
        }
    } catch (error) {
        const message = error && typeof error.message === 'string'
            ? error.message
            : 'Unable to load super token bundle on page';
        trackMetric(METRIC_LOAD_SUPER_TOKEN_BUNDLE, METRIC_STATUS_FAILURE, message);
    }
    try {
        if (LOAD_SMART_PIX) loadSmartPixAssets(SUPER_TOKEN_STORAGE_BASE_URL + '/smart-pix/v1');
    } catch {
        trackMetric('load_smart_pix_bundle', METRIC_STATUS_FAILURE, 'Unable to load Smart Pix bundle on page',
            getSmartPixMetricPagePath());
    }
})();
