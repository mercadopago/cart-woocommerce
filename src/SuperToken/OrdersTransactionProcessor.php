<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Core\Exceptions\ApiException;
use MercadoPago\Woocommerce\Api\Core\OrdersClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Api\Http\TransportException;
use MercadoPago\Woocommerce\Exceptions\RejectedPaymentException;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Helpers\Device;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Helpers\MetricContext;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Helpers\WebhookUrl;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

final class OrdersTransactionProcessor
{
    private TransactionAttemptRepository $repository;
    private TransactionRequestBuilder $builder;
    private OrdersTransactionResultAdapter $adapter;
    private TransactionCheckoutResultHandler $results;
    private HttpClientInterface $http;
    private RefundReconciliationLock $lock;

    public function __construct(
        TransactionAttemptRepository $repository,
        TransactionRequestBuilder $builder,
        OrdersTransactionResultAdapter $adapter,
        TransactionCheckoutResultHandler $results,
        HttpClientInterface $http,
        ?RefundReconciliationLock $lock = null
    ) {
        $this->repository = $repository;
        $this->builder = $builder;
        $this->adapter = $adapter;
        $this->results = $results;
        $this->http = $http;
        $this->lock = $lock ?? new RefundReconciliationLock();
    }

    public function process(AbstractGateway $gateway, WC_Order $order, array $checkout): array
    {
        $requestId = null;
        $duration = null;
        $result = null;
        $response = null;
        $client = new OrdersClient($this->http);
        $metricDetails = ['team' => 'big', 'api_route' => $client->basePath() . '/v1/orders'];
        try {
            $context = $this->context($gateway, $order, $checkout);
            try {
                $metricDetails = MetricContext::buildBaseMetricDetails($metricDetails['api_route'], $gateway->mercadopago);
                $metricDetails['sdk_instance_id'] = $context['flow_id'] ?? null;
                $metricDetails['device'] = Device::getDeviceType();
                (new SuperTokenValidator())->reportTelemetry(new SuperTokenCheckout($checkout), $gateway, $context['flow_id'] ?? 'Unknown');
            } catch (Throwable $telemetryFailure) {
                // Diagnostics cannot prevent payment processing.
            }
            $payload = $this->builder->build($context, $checkout);
            $key = wp_generate_uuid4();
            $headers = $this->headers($gateway) + ['x-idempotency-key' => $key];
            $startedAt = null;
            $apiFailure = null;
            try {
                $response = $client->create($payload, $headers, static function () use (&$startedAt): void {
                    $startedAt = microtime(true);
                });
            } catch (Throwable $failure) {
                $apiFailure = $failure;
                throw $failure;
            } finally {
                $duration = $startedAt === null ? null : max(0.0, microtime(true) - $startedAt);
                // Count the API call once, before local validation, persistence or presentation.
                if ($startedAt !== null) {
                    $this->observeApiResult($gateway, $metricDetails, $response, $apiFailure);
                }
            }
            $requestId = OrdersClient::requestId($response);
            try {
                $result = $this->adapter->adapt($response, $context);
            } catch (TransactionException $unverified) {
                $reference = $this->acceptedReference($response, $context);
                if ($reference === null) {
                    throw $unverified;
                }
                // The charge may exist: a refusal here would invite the buyer to pay twice.
                $this->observe(
                    $gateway,
                    $order->get_id(),
                    $unverified->category(),
                    $requestId,
                    $duration,
                    $metricDetails,
                    $unverified,
                    get_class($unverified),
                    $response->getStatus()
                );
                // The mark goes first: it must exist even when no read can be scheduled or saved.
                $this->holdAcceptedCharge($gateway, $order, $reference);
                [$fresh] = $this->recoverAcceptedOrder($gateway, $order, $reference, 'processing', $context, 'reconciliation_pending');
                return $this->present($gateway, $this->results->continueCheckout($gateway, $fresh));
            }
            [$fresh, $state, $responseIsCurrent] = $this->persistCheckoutResult($gateway, $order, $context, $result, $key);
            $return = $responseIsCurrent
                ? $this->results->present($gateway, $fresh, $result)
                : $this->results->continueCheckout($gateway, $fresh);
            $this->observe($gateway, $order->get_id(), $state, $requestId, $duration, $metricDetails);
            return $this->present($gateway, $return);
        } catch (Throwable $failure) {
            $error = $this->classifyFailure($failure);
            $this->observe($gateway, $order->get_id(), $error->category(), $requestId, $duration, $metricDetails, $error, get_class($failure), $response !== null ? $response->getStatus() : null, $result);
            $translations = $gateway->mercadopago->storeTranslations;
            $message = $translations->buyerRefusedMessages['buyer_default'];
            $checkoutError = $error;
            if ($error->category() === 'reconciliation_unavailable') {
                $message = 'cho_payment_processing_check_status';
            } elseif ($error->category() === 'declined' && $result !== null) {
                $detail = $result->toArray()['transaction_source_status_detail'] ?? '';
                $messageKey = $this->refusalMessageKey($result, $translations->buyerRefusedMessages);
                if ($messageKey !== 'buyer_default') {
                    // Reuse the existing refusal presentation, including Order Pay JSON.
                    $message = $messageKey;
                    $checkoutError = new RejectedPaymentException($messageKey, 0, null, $detail);
                }
            } elseif ($response !== null && $response->getStatus() >= 400 && $response->getStatus() < 500) {
                $messageKey = $this->apiErrorMessageKey($response, $translations);
                if ($messageKey !== null) {
                    $message = $messageKey;
                    // Only pass the known translation key into the shared checkout and Order Pay presentation.
                    $checkoutError = new ApiException($error->getMessage(), $messageKey, $response->getStatus(),
                        null, $response->getStatus());
                }
            }
            return $gateway->processReturnFail($checkoutError, $message, $gateway::LOG_SOURCE, ['reason' => $error->category()], true);
        }
    }

    private function apiErrorMessageKey(HttpResponse $response, StoreTranslations $translations): ?string
    {
        $data = $response->getData();
        if (!is_array($data)) {
            return null;
        }

        $known = $translations->superTokenOriginalMessageErrors + $translations->superTokenApiErrors;
        $original = $data['original_message'] ?? null;
        if (is_string($original)) {
            foreach (array_keys($known) as $key) {
                if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($key, '/') . '(?![A-Za-z0-9_])/', $original) === 1) {
                    return $key;
                }
            }
        }

        $code = $data['code'] ?? null;
        return is_string($code) && isset($known[$code]) ? $code : null;
    }

    private function classifyFailure(Throwable $failure): TransactionException
    {
        if ($failure instanceof TransactionException) {
            return $failure;
        }
        if ($failure instanceof \InvalidArgumentException || $failure instanceof \JsonException) {
            return new TransactionException('validation');
        }
        if ($failure instanceof TransportException) {
            $timeout = stripos($failure->getDiagnosticMessage(), 'timed out') !== false || stripos($failure->getTransportCode(), 'timeout') !== false;
            return new TransactionException($timeout ? 'timeout' : 'unavailable');
        }
        return new TransactionException('persistence');
    }

    private function refusalMessageKey(TransactionResult $result, array $messages): string
    {
        $data = $result->toArray();
        $detail = $data['transaction_source_status_detail'] ?? '';
        $keys = [
            'high_risk' => 'buyer_cc_rejected_high_risk',
            'bad_filled_card_data' => 'buyer_cc_rejected_bad_filled_other',
            'required_call_for_authorize' => 'buyer_cc_rejected_call_for_authorize',
            'rejected_by_issuer' => 'buyer_rejected_by_bank',
        ];
        if ($detail === 'insufficient_amount') {
            $keys[$detail] = ['credit_card' => 'buyer_cc_rejected_insufficient_amount', 'debit_card' => 'buyer_insufficient_amount'][$data['payment_type_id']] ?? 'buyer_default';
        }
        $key = $keys[$detail] ?? 'buyer_default';
        return isset($messages[$key]) ? $key : 'buyer_default';
    }

    private function persistCheckoutResult(
        AbstractGateway $gateway,
        WC_Order $order,
        array $context,
        TransactionResult $result,
        string $key
    ): array {
        $lease = $this->lock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT);
        if ($lease === null) {
            return $this->recoverAcceptedOrder($gateway, $order, $result->orderReference(), $result->state(), $context, 'busy');
        }

        try {
            // Flush checkout changes before repository writes, serialized with notification writes.
            $order->save();
            $stored = $this->recordResult($order, $context, $result, $key);
            $responseIsCurrent = $stored['state'] === $result->state();
            if (!$responseIsCurrent && $stored['state'] !== 'confirmed') {
                throw new TransactionException('stale_observation');
            }
            $fresh = $this->fresh($order);
            if ($responseIsCurrent) {
                $this->results->persist($gateway, $fresh, $result, $context);
            }
            return [$fresh, $stored['state'], $responseIsCurrent];
        } catch (Throwable $failure) {
            if ($failure instanceof TransactionException && $failure->category() === 'stale_observation') {
                // The attempt is already linked to this PPORD with a newer consolidated state.
                throw $failure;
            }
            // The Order was accepted: never present a local write failure as a refusal.
            $this->observe($gateway, $order->get_id(), 'checkout_persistence_failed', null, null, [], null, get_class($failure));
            return $this->recoverAcceptedOrder($gateway, $order, $result->orderReference(), $result->state(), $context, 'reconciliation_pending');
        } finally {
            $this->lock->release($lease);
        }
    }

    /** Identifies an Order accepted for this purchase whose financial facts could not be verified. */
    private function acceptedReference(HttpResponse $response, array $context): ?string
    {
        $data = $response->getData();
        if (
            !in_array($response->getStatus(), [200, 201], true) || !is_array($data)
            || !TransactionReferences::isOrderId($data['id'] ?? null) || ($data['site_id'] ?? null) !== $context['site_id']
            || ($data['external_reference'] ?? null) !== $context['external_reference']
            || !in_array($data['status'] ?? null, ['processed', 'created', 'processing', 'in_review'], true)
        ) {
            return null;
        }
        return $data['id'];
    }

    /** Keeps an accepted Order recoverable when checkout cannot verify it or record it locally. */
    private function recoverAcceptedOrder(AbstractGateway $gateway, WC_Order $order, string $reference, string $state, array $context, string $scheduledOutcome): array
    {
        $postPayment = $gateway->mercadopago->fastPaymentsPostPayment ?? null;
        $scheduled = false;
        try {
            $scheduled = $postPayment !== null && $postPayment->scheduleReconciliation($order->get_id(), $reference);
        } catch (Throwable $scheduleFailure) {
            // A throwing cron is the same as a rejected event: still try to save the recovery reference.
            $this->observe($gateway, $order->get_id(), 'reconciliation_schedule_failed', null, null, [], null, get_class($scheduleFailure));
        }
        if ($scheduled) {
            // The scheduled read must validate the Order against this attempt even if the order is edited first.
            $this->saveRecoveryContext($gateway, $order, $reference, $context, $state);
            return [$order, $scheduledOutcome, true];
        }
        if (!in_array($state, ['confirmed', 'processing', 'under_review'], true)) {
            return [$order, $state, true];
        }

        // Append a GET-only recovery reference without touching the indexes or the lock owner's attempt.
        try {
            $fresh = $this->fresh($order);
            $fresh->add_meta_data(TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, $reference);
            // A later historical read validates the Order against this attempt, not the order's current total.
            $fresh->add_meta_data(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, $this->recoveryContextRow($reference, $context));
            $fresh->save_meta_data();
            // Verify this fallback's marker. Its context can remain while reconciliation consumes the marker.
            $saved = $this->fresh($order)->get_meta(TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, false);
            if (in_array($reference, TransactionReferences::orderIds($saved), true)) {
                return [$fresh, 'reconciliation_pending', false];
            }
        } catch (Throwable $recoveryFailure) {
            $this->observe($gateway, $order->get_id(), 'reconciliation_not_saved', null, null, []);
        }
        // Reconciliation may have linked this PPORD and consumed the hint before the re-read.
        $linked = $this->linkedAttempt($order, $reference);
        if ($linked !== null && in_array($linked['state'], TransactionAttemptRepository::UNSUCCESSFUL_STATES, true)) {
            // Only a closed unsuccessful attempt proves a refusal.
            throw new TransactionException('stale_observation');
        }
        if ($linked !== null && ($linked['state'] === 'confirmed' || $linked['state'] === $state)) {
            try {
                $current = $this->fresh($order);
            } catch (Throwable $readFailure) {
                throw new TransactionException('reconciliation_unavailable');
            }
            return [$current, $linked['state'], $linked['state'] === $state];
        }
        // An open or unreadable link keeps the processing notice: the charge may already be confirmed.
        throw new TransactionException('reconciliation_unavailable');
    }

    /**
     * Keeps this charge in front of any later payment of the order (AbstractGateway::process_payment()), and takes the
     * order out of failed: WooCommerce asks for another payment on the receipt of a failed order.
     */
    private function holdAcceptedCharge(AbstractGateway $gateway, WC_Order $order, string $reference): void
    {
        $lease = null;
        $refused = false;
        try {
            $lease = $this->lock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT);
            // Read again under the lock: the notification of this charge may have applied its result already.
            $fresh = $this->fresh($order);
            $linked = $this->linkedAttempt($order, $reference);
            $refused = $linked !== null && in_array($linked['state'], TransactionAttemptRepository::UNSUCCESSFUL_STATES, true);
            if (!$refused && !$fresh->is_paid()) {
                $reopen = $lease !== null && $fresh->get_status() === 'failed';
                TransactionReferences::markUnsettledCharge($fresh, $reference, (string) $order->get_payment_method_title(), $reopen);
                $fresh->save_meta_data();
                if ($reopen) {
                    $gateway->mercadopago->orderStatus->setOrderStatus($fresh, 'failed', 'pending');
                }
            }
        } catch (Throwable $holdFailure) {
            // The recovery reference saved next still holds the order.
            $this->observe($gateway, $order->get_id(), 'accepted_charge_not_held', null, null, [], null, get_class($holdFailure));
        } finally {
            if ($lease !== null) {
                $this->lock->release($lease);
            }
        }
        if ($refused) {
            throw new TransactionException('stale_observation');
        }
    }

    private function recoveryContextRow(string $reference, array $context): array
    {
        return [
            'order_reference' => $reference, 'amount' => $context['amount'], 'currency' => $context['currency'],
            'ratio' => (float) $context['ratio'], 'native_currency' => $context['native_currency'],
        ];
    }

    /** Appends only the context row; the attempt and indexes belong to the reconciliation that reads it. */
    private function saveRecoveryContext(AbstractGateway $gateway, WC_Order $order, string $reference, array $context, string $state): void
    {
        try {
            $fresh = $this->fresh($order);
            $row = $this->recoveryContextRow($reference, $context);
            if (in_array($state, TransactionAttemptRepository::UNSUCCESSFUL_STATES, true)) {
                // The buyer already has this refusal: the pending read must not hold another payment.
                $row['refused'] = true;
            }
            $fresh->add_meta_data(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, $row);
            $fresh->save_meta_data();
        } catch (Throwable $contextFailure) {
            $this->observe($gateway, $order->get_id(), 'recovery_context_not_saved', null, null, [], null, get_class($contextFailure));
        }
    }

    private function linkedAttempt(WC_Order $order, string $reference): ?array
    {
        try {
            foreach ($this->repository->all($this->fresh($order)) as $attempt) {
                if ($attempt['order_reference'] === $reference) {
                    return $attempt;
                }
            }
        } catch (Throwable $readFailure) {
            // An unreadable order keeps the processing notice: the Order is not proven linked.
        }
        return null;
    }

    private function recordResult(WC_Order $order, array $context, TransactionResult $result, string $key): array
    {
        $data = $result->toArray();
        $record = null;
        foreach ($this->repository->all($order) as $existing) {
            if ($existing['order_reference'] === $result->orderReference()) {
                $record = $existing;
                break;
            }
        }
        if ($record === null) {
            $record = [
                'schema_version' => 1, 'attempt_id' => $result->orderReference(), 'order_id' => $order->get_id(),
                'gateway_id' => $context['gateway_id'], 'seller_reference' => $context['seller_reference'],
                'environment' => $context['environment'], 'external_reference' => $context['external_reference'],
                'amount' => $data['amount'], 'currency' => $data['currency'],
                'fingerprint' => hash('sha256', json_encode([$context['gateway_id'], $context['seller_reference'], $context['environment'],
                    $context['external_reference'], $data['amount'], $data['currency']], JSON_THROW_ON_ERROR)),
                'idempotency_key' => $key, 'order_reference' => $result->orderReference(), 'operations' => [],
            ];
        }
        $record['currency_ratio'] ??= $context['ratio'];
        $record['native_currency'] ??= $context['native_currency'];
        $record['payments'] = [['reference' => $result->transactionReference(), 'amount' => $data['amount'], 'currency' => $data['currency']]];
        $record['dispatch_state'] = 'resolved';
        foreach (['state', 'source_status', 'source_status_detail'] as $field) {
            $record[$field] = $data[$field];
        }
        return $this->repository->save($order, $record);
    }

    private function fresh(WC_Order $order): WC_Order
    {
        $fresh = wc_get_order($order->get_id());
        if (!$fresh instanceof WC_Order || $fresh === $order) {
            throw new TransactionException('persistence');
        }
        $fresh->read_meta_data(true);
        return $fresh;
    }

    private function present(AbstractGateway $gateway, array $result): array
    {
        return $gateway instanceof \MercadoPago\Woocommerce\Gateways\CustomGateway
            ? $gateway->returnTransactionCheckoutResult($result) : $result;
    }

    private function headers(AbstractGateway $gateway): array
    {
        $plugin = $gateway->mercadopago;
        $token = $plugin->sellerConfig->getCredentialsAccessToken();
        if ($token === '') {
            throw new TransactionException('authentication');
        }
        $platform = defined('MP_PLATFORM_ID') ? (string) constant('MP_PLATFORM_ID') : '';
        $product = Device::getDeviceProductId();
        if ($platform === '' || $product === '') {
            throw new TransactionException('validation');
        }
        return (new CoreRequestContext($token, $platform, $product, $plugin->storeConfig->getIntegratorId()))->toHeaders()
            + ['x-test-token' => $plugin->storeConfig->isTestMode() ? 'true' : 'false'];
    }

    private function context(AbstractGateway $gateway, WC_Order $order, array $checkout): array
    {
        $plugin = $gateway->mercadopago;
        $ratio = $plugin->helpers->currency->getRatio($gateway);
        if (!is_finite($ratio) || $ratio <= 0) {
            throw new TransactionException('invalid_amount');
        }
        $currency = $plugin->helpers->currency->getCurrencyCode($gateway);
        $amount = Numbers::formatByCurrency($currency, Numbers::calculateByCurrency($currency, (float) $order->get_total(), $ratio));
        $country = $plugin->helpers->country->getCountryConfigs();
        $type = $checkout['payment_type_id'] ?? '';
        $context = [
            'order_id' => $order->get_id(), 'gateway_id' => $gateway::ID,
            'site_id' => $plugin->sellerConfig->getSiteId(), 'seller_reference' => $plugin->sellerConfig->getCustIdFromAT(),
            'environment' => 'production', 'amount' => $amount, 'currency' => $currency, 'ratio' => $ratio,
            'native_currency' => $order->get_currency(),
            'external_reference' => $plugin->storeConfig->getStoreId() . $order->get_id(),
            'payment_method_id' => $checkout['payment_method_id'] ?? '', 'payment_type_id' => $type,
            'installments' => in_array($type, ['credit_card', 'digital_currency'], true) ? (int) ($checkout['installments'] ?? 0) : null,
            'binary_mode' => $plugin->hooks->options->getGatewayOption($gateway, 'binary_mode', 'no') !== 'no',
            'statement_descriptor' => $plugin->storeConfig->getStoreName('Mercado Pago'),
            'sponsor_id' => (string) ($country['sponsor_id'] ?? ''), 'item_type' => $plugin->storeConfig->getStoreCategory('others'),
            'payer' => ['email' => $order->get_billing_email(), 'first_name' => $order->get_billing_first_name(), 'last_name' => $order->get_billing_last_name()],
            'store' => ['id' => $plugin->storeConfig->getStoreId(), 'url' => home_url('/')],
            'seller' => ['referral_url' => home_url('/'), 'website' => home_url('/')],
            'platform' => ['environment' => ['platform_version' => $plugin->woocommerce->version, 'module_version' => defined('MP_VERSION') ? (string) constant('MP_VERSION') : '', 'runtime_version' => PHP_VERSION]],
            'metadata' => ['checkout' => 'custom', 'checkout_type' => 'super_token'],
        ];
        $context['notification_url'] = WebhookUrl::build($plugin->storeConfig->getCustomDomain(), $plugin->storeConfig->getCustomDomainOptions(),
            static function () use ($plugin, $gateway): string { return (string) $plugin->woocommerce->api_request_url($gateway::WEBHOOK_API_NAME); },
            get_site_url(), $gateway::WEBHOOK_API_NAME);
        $billingAddress = $this->address(
            (string) $order->get_billing_postcode(),
            (string) $order->get_billing_address_1(),
            (string) $order->get_billing_city(),
            $this->addressState((string) $order->get_billing_state(), (string) $order->get_billing_country(), (string) $context['site_id'])
        );
        if ($billingAddress !== []) {
            $context['payer']['address'] = $billingAddress;
            $context['billing'] = ['address' => $billingAddress];
        }
        if (!empty($checkout['doc_type']) && !empty($checkout['doc_number'])) {
            $context['payer']['identification'] = ['type' => $checkout['doc_type'], 'number' => $checkout['doc_number']];
        }
        $shipping = $this->address(
            (string) $order->get_shipping_postcode(),
            (string) $order->get_shipping_address_1(),
            (string) $order->get_shipping_city(),
            $this->addressState((string) $order->get_shipping_state(), (string) $order->get_shipping_country(), (string) $context['site_id'])
        );
        if ($shipping !== []) {
            $context['shipment'] = ['address' => $shipping];
        }
        $storedSession = $plugin->helpers->session->getSession('mp_checkout_session_' . $order->get_id());
        $fields = Form::sanitizedPostFields();
        $postedSession = is_array($fields['mercadopago_checkout_session'] ?? null) ? $fields['mercadopago_checkout_session']
            : $gateway->processBlocksCheckoutData('mercadopago_checkout_session', $fields);
        $session = array_merge(is_array($storedSession) ? $storedSession : [], $postedSession);
        if (is_string($session['_mp_flow_id'] ?? null) && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $session['_mp_flow_id']) === 1) {
            $context['flow_id'] = $session['_mp_flow_id'];
        }
        $ip = $order->get_customer_ip_address();
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $context['ip_address'] = $ip;
        }
        return $context;
    }

    /** Orders refuses the whole payment when a field exceeds its limit. The WooCommerce order keeps the full text. */
    private function address(string $zipCode, string $street, string $city, string $state): array
    {
        return array_filter([
            'zip_code' => mb_substr($zipCode, 0, 20, 'UTF-8'),
            'street_name' => mb_substr($street, 0, 200, 'UTF-8'),
            'city' => mb_substr($city, 0, 40, 'UTF-8'),
            'state' => $state,
        ], static function (string $value): bool {
            return $value !== '';
        });
    }

    /**
     * Orders limits the state to 2-50 characters, or exactly two for Brazilian sellers. WooCommerce identifies
     * some regions, such as every Argentine province, by one letter: qualify it with the country, as other
     * WooCommerce codes already are. The state is informative, so omit it rather than have the payment refused.
     */
    private function addressState(string $state, string $country, string $siteId): string
    {
        if (preg_match('/\A[A-Z]\z/D', $state) === 1 && preg_match('/\A[A-Z]{2}\z/D', $country) === 1) {
            $state = $country . '-' . $state;
        }
        return preg_match($siteId === 'MLB' ? '/\A.{2}\z/us' : '/\A.{2,50}\z/us', $state) === 1 ? $state : '';
    }

    private function observeApiResult(AbstractGateway $gateway, array $details, ?HttpResponse $response, ?Throwable $failure): void
    {
        try {
            $status = $response !== null ? $response->getStatus() : 500;
            $success = $status >= 200 && $status < 300;
            $details['alert_type'] = $success ? 'success' : 'error';
            $details['payment_status'] = $success ? $this->paymentStatusMetric($response->getData()) : null;
            if ($failure instanceof TransportException) {
                $details['transport_code'] = $failure->getTransportCode();
            }
            $gateway->datadog->sendEvent('mp_payment_create_result', $success ? '2xx' : ($status >= 500 ? '5xx' : '4xx'),
                $success ? 'success' : ($failure instanceof TransportException ? $failure->getMessage() : 'Orders API request failed.'),
                'super_token', $details);
        } catch (Throwable $telemetryFailure) {
            // Reporting cannot change the API result or prevent its local handling.
        }
    }

    private function paymentStatusMetric($data): ?string
    {
        if (!is_array($data) || !is_array($data['payments'] ?? null) || array_keys($data['payments']) !== [0] || !is_array($data['payments'][0])) {
            return null;
        }
        $payment = $data['payments'][0];
        $status = $payment['status'] ?? null;
        if ($status === 'processed') {
            return in_array($payment['status_detail'] ?? null, ['accredited', 'partially_refunded'], true) ? 'approved' : null;
        }
        $statuses = ['failed' => 'rejected', 'created' => 'pending', 'processing' => 'in_process', 'in_review' => 'in_process'];
        return is_string($status) ? ($statuses[$status] ?? null) : null;
    }

    private function observe(AbstractGateway $gateway, int $orderId, string $outcome, ?string $requestId, ?float $duration, array $metricDetails, ?TransactionException $error = null, ?string $failureType = null, ?int $responseStatus = null, ?TransactionResult $result = null): void
    {
        $details = $metricDetails + ['order_id' => $orderId, 'reason' => $outcome];
        if ($requestId !== null) {
            $details['request_id'] = $requestId;
        }
        if ($failureType !== null) {
            $details['failure_type'] = $failureType;
        }
        if ($error !== null) {
            $details['http_status'] = $responseStatus ?? $error->getCode();
            $details['api_code'] = $error->apiCode();
            if ($result !== null) {
                $details['order_reference'] = $result->orderReference();
                $details['transaction_reference'] = $result->transactionReference();
                $details['state'] = $result->state();
            }
        }
        try {
            $message = 'Fast Payments Orders transaction result.';
            if ($error !== null && in_array($responseStatus, [200, 201], true) && in_array($error->category(), ['invalid_response', 'invalid_amount'], true)) {
                $gateway->mercadopago->logs->file->warning($message, $gateway::LOG_SOURCE, $details);
            } else {
                $gateway->mercadopago->logs->file->info($message, $gateway::LOG_SOURCE, $details);
            }
            $metric = 'fast_payments_orders_create';
            $gateway->datadog->sendEvent($metric . '_result', $outcome, null, 'super_token', $details);
            if ($duration !== null) {
                $gateway->datadog->sendEvent($metric . '_time', $duration, null, 'super_token', $details);
            }
        } catch (Throwable $telemetryFailure) {
            // Reporting cannot undo an authenticated result.
        }
    }
}
