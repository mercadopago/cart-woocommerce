<?php

/**
 * @var string $title_installment_cost
 * @var string $title_installment_total
 * @var string $text_installments
 * @var string $total_paid_amount
 * @var string $transaction_amount
 * @var string $total_diff_cost
 * @var string|null $installment_amount
 * @var float $installments
 *
 * @see \MercadoPago\Woocommerce\Gateways\CustomGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<div>
    <table style="margin-top:-24px; margin-bottom:60px;">
        <tfoot>
            <tr>
                <th style="width: 55.5%;">
                    <?php echo esc_html($title_installment_cost); ?>
                </th>

                <td class="order_details">
                    <?php echo esc_html($total_diff_cost); ?>
                </td>
            </tr>

            <tr>
                <th style="width: 55.5%;">
                    <?php echo esc_html($title_installment_total); ?>
                </th>

                <td class="order_details">
                    <?php echo esc_html($total_paid_amount); ?>
                    <?php if ($installments > 0) : ?>
                    (
                        <?php echo esc_html($installments); ?>
                        <?php echo esc_html($text_installments); ?>
                        <?php if ($installment_amount !== null) : ?>
                            <?php echo esc_html($installment_amount); ?>
                        <?php endif; ?>
                    )
                    <?php endif; ?>
                </td>
            </tr>
        </tfoot>
    </table>
</div>
