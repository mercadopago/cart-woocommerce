<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

final class TransactionFixtures
{
    public static function checkout(): array
    {
        return ['authorized_pseudotoken' => 'synthetic-authorized-token', 'amount' => '27.00', 'payment_method_id' => 'master',
            'payment_type_id' => 'credit_card', 'installments' => '3'];
    }

    public static function context(): array
    {
        return ['order_id' => 75, 'gateway_id' => 'woo-mercado-pago-custom', 'site_id' => 'MLB', 'seller_reference' => '1234',
            'environment' => 'production', 'amount' => '27.00', 'currency' => 'BRL', 'native_amount' => '27.00', 'native_currency' => 'BRL',
            'ratio' => 1.0, 'external_reference' => 'STORE75', 'payment_method_id' => 'master', 'payment_type_id' => 'credit_card',
            'installments' => 3, 'binary_mode' => false, 'payer' => ['email' => 'buyer@example.test', 'first_name' => 'Synthetic', 'last_name' => 'Buyer'],
            'sponsor_id' => '12345', 'platform' => ['environment' => ['platform_version' => '10.9.4', 'module_version' => '8.10.0', 'runtime_version' => '8.2.29']],
            'store' => ['id' => 'STORE', 'url' => 'https://store.example.test'], 'attempt_id' => 'fixture-attempt'];
    }

    public static function response(string $status = 'processed', string $detail = 'accredited'): array
    {
        return ['id' => 'PPORDTESTA', 'type' => 'online', 'external_reference' => 'STORE75', 'site_id' => 'MLB',
            'total_amount' => '27.0', 'total_paid_amount' => $status === 'processed' ? '30' : '0', 'status' => $status, 'status_detail' => $detail,
            'payments' => [['id' => 'PPPAYTESTA', 'amount' => '27', 'paid_amount' => $status === 'processed' ? '30' : '0',
                'status' => $status, 'status_detail' => $detail,
                'payment_method' => ['id' => 'master', 'type' => 'credit_card', 'installments' => 3, 'last_four_digits' => '5678'],
                'references' => ['source' => 'mp_order', 'order_id' => 'ORDEXAMPLE', 'payment_id' => '123']]]];
    }
}
