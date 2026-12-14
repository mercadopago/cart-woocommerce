<?php

namespace MercadoPago\Woocommerce\Exceptions;

if (!defined('ABSPATH')) {
    exit;
}

/** A provider lookup needed for payment verification could not be completed. */
final class PaymentEvidenceUnavailableException extends \RuntimeException
{
}
