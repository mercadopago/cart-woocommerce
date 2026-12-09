<?php

namespace MercadoPago\Woocommerce\Transactions;

use Exception;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use WC_Order;

class CreditsTransaction extends AbstractPreferenceTransaction
{
    public const ID = 'credits';

    /**
     * Credits Transaction constructor
     *
     * @param AbstractGateway $gateway
     * @param WC_Order $order
     * @param array{gift_card: float, payable: float}|null $giftCardAmounts
     *
     * @throws Exception
     */
    public function __construct(AbstractGateway $gateway, WC_Order $order, ?array $giftCardAmounts = null)
    {
        parent::__construct($gateway, $order, $giftCardAmounts);

        $this->transaction['purpose'] = 'onboarding_credits';
    }

    public function extendInternalMetadata(PaymentMetadata $internalMetadata): void
    {
        $internalMetadata->checkout      = 'pro';
        $internalMetadata->checkout_type = self::ID;
    }
}
