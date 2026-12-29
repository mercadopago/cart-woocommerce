<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Api\Core\OrdersClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionUpdateAdapter;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** The same authenticated, bound Orders read is used by notifications, sync and refunds. */
final class OrdersTransactionReader
{
    private HttpClientInterface $http;
    private TransactionPostPaymentContext $context;

    public function __construct(HttpClientInterface $http, TransactionPostPaymentContext $context)
    {
        $this->http = $http;
        $this->context = $context;
    }

    public function read(WC_Order $order, string $reference, ?array $notification = null): array
    {
        if (!TransactionReferences::isOrderId($reference)) {
            throw new TransactionException('invalid_linkage');
        }
        $response = (new OrdersClient($this->http))->find($reference, $this->context->request($order)->toHeaders());
        if (!is_array($response->getData())) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The reader preserves the numeric HTTP status for the failed Orders lookup.
            throw new TransactionException('invalid_response', $response->getStatus());
        }
        $context = $this->context->build($order, $reference, $response->getData(), $notification);
        return ['context' => $context, 'update' => (new OrdersTransactionUpdateAdapter())->adapt($response, $context, $notification),
            'request_id' => OrdersClient::requestId($response)];
    }
}
