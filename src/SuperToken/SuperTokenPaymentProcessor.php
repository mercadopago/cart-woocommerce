<?php

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class SuperTokenPaymentProcessor
{
    private const PAYMENT_METHOD_NAME = 'woo-mercado-pago-super-token';

    private SuperTokenValidator $validator;

    private OrdersTransactionProcessor $orders;

    public function __construct(SuperTokenValidator $validator, OrdersTransactionProcessor $orders)
    {
        $this->validator = $validator;
        $this->orders = $orders;
    }

    public function process(AbstractGateway $gateway, WC_Order $order, array $checkout): array
    {
        $gateway->setPaymentMethodName(self::PAYMENT_METHOD_NAME);
        $gateway->mercadopago->logs->file->info(
            'Preparing to get response of custom super token checkout',
            $gateway::LOG_SOURCE
        );

        $superTokenCheckout = new SuperTokenCheckout($checkout);

        $missingFields = $this->validator->getMissingFields($superTokenCheckout);
        if (!empty($missingFields)) {
            throw new InvalidCheckoutDataException(
                'exception : Unable to process payment on ' . __METHOD__,
                0,
                null,
                [
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Checkout telemetry records the missing field names.
                    'missing_fields'  => implode(',', $missingFields),
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Checkout telemetry records the payment type in a separate detail field.
                    'payment_type_id' => $superTokenCheckout->getPaymentTypeId() ?? 'unknown',
                ]
            );
        }

        return $this->orders->process($gateway, $order, $superTokenCheckout->toArray());
    }
}
