<?php

namespace MercadoPago\Woocommerce\Notification;

use Exception;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Interfaces\MercadoPagoGatewayInterface;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class IpnNotification extends AbstractNotification
{
    public Requester $requester;

    /** @var array<string, string> Last valid payment_type_id seen for each payment in this notification, by id. */
    private array $fetchedPaymentTypes = [];

    /**
     * IpnNotification constructor
     *
     * @param MercadoPagoGatewayInterface $gateway
     * @param Logs $logs
     * @param OrderStatus $orderStatus
     * @param Seller $seller
     * @param Store $store
     * @param Requester $requester
     */
    public function __construct(
        MercadoPagoGatewayInterface $gateway,
        Logs $logs,
        OrderStatus $orderStatus,
        Seller $seller,
        Store $store,
        Requester $requester
    ) {
        parent::__construct($gateway, $logs, $orderStatus, $seller, $store);

        $this->requester = $requester;
    }

    /**
     * Handle Notification Request
     *
     * @param $data
     *
     * @return void
     * @throws Exception
     */
    public function handleReceivedNotification($data)
    {
        parent::handleReceivedNotification($data);

        if (!isset($data['id']) || ! isset($data['topic'])) {
            $message = 'No ID or TOPIC param in Request IPN';
            $this->logs->file->error($message, __CLASS__, $data);
            $this->setResponse(422, $message);
            return;
        }

        if ($data['topic'] !== 'merchant_order') {
            $message = 'Discarded notification. This notification is already processed as webhook-payment';
            $this->setResponse(200, $message);
            return;
        }

        $merchantOrderId = preg_replace('/\D/', '', $data['id']);

        $headers  = ['Authorization: Bearer ' . $this->seller->getCredentialsAccessToken()];
        $response = $this->requester->get('/merchant_orders/' . $merchantOrderId, $headers);

        if ($response->getStatus() !== 200) {
            $message = 'IPN merchant order not found';
            $this->logs->file->error($message, __CLASS__, (array) $response->getData());
            $this->setResponse(422, $message);
            return;
        }

        $payments = $response->getData()['payments'];

        if (count($payments) == 0) {
            $message = 'Not found payments into merchant order';
            $this->logs->file->error($message, __CLASS__, $data);
            $this->setResponse(422, $message);
            return;
        }

        $response->getData()['ipn_type'] = 'merchant_order';

        $this->handleSuccessfulRequest($response->getData());
    }

    public function handleSuccessfulRequestInternal($data, $order): void
    {
        $oldOrderStatus = $order->get_status();
        $processedStatus = $this->getProcessedStatus($order, $data);
        // After the status: the types come from the responses getProcessedStatus already fetched, so
        // the metric adds no request and never changes how the status or the coupon are computed.
        $data = $this->withPaymentTypes($data);

        $this->logs->file->info(
            sprintf(
                'Changing order status from %s to %s',
                $oldOrderStatus,
                $this->orderStatus->mapMpStatusToWoocommerceStatus(str_replace('_', '', $processedStatus))
            ),
            __CLASS__
        );

        $this->processStatus($processedStatus, $order, $data);
        $this->setResponse(200, 'Notification IPN Successfully');
    }

    protected function retrySource(): string
    {
        return 'ipn';
    }

    /**
     * Process status
     *
     * @param WC_Order $order
     * @param $data
     *
     * @return string
     * @throws Exception
     */
    public function getProcessedStatus(WC_Order $order, $data): string
    {
        $status   = 'pending';
        $payments = $data['payments'];

        if (is_array($payments)) {
            $total       = (float) $data['shipping_cost'] + (float) $data['total_amount'];
            $totalPaid   = 0.00;
            $totalRefund = 0.00;

            foreach ($data['payments'] as $payment) {
                $paymentInfo = $this->fetchNotificationPayment($payment['id'], $order);

                if ($payment['status'] === 'approved') {
                    $totalPaid += $this->getCouponAmount($paymentInfo);
                    $totalPaid += (float) $payment['total_paid_amount'];
                } elseif ($payment['status'] === 'refunded') {
                    $totalRefund += (float) $payment['amount_refunded'];
                }
            }

            if ($totalPaid >= $total) {
                $status = 'approved';
            }

            if ($totalRefund >= $total) {
                $status = 'refunded';
            }
        }

        $this->updateMeta($order, '_used_gateway', 'WC_WooMercadoPago_Basic_Gateway');

        if (!empty($data['payer']['email'])) {
            $this->updateMeta($order, 'Buyer email', $data['payer']['email']);
        }

        if (!empty($data['payment_type_id'])) {
            $this->updateMeta($order, 'Payment type', $data['payment_type_id']);
        }

        if (!empty($data['payment_method_id'])) {
            $this->updateMeta($order, 'Payment method', $data['payment_method_id']);
        }

        if (!empty($data['payments'])) {
            $paymentIds = [];

            foreach ($data['payments'] as $payment) {
                $coupon = $this->getCouponAmount($this->fetchNotificationPayment($payment['id'], $order));
                $paymentIds[] = $payment['id'];

                $this->updateMeta(
                    $order,
                    'Mercado Pago - Payment ' . $payment['id'],
                    '[Date ' . gmdate('Y-m-d H:i:s', strtotime($payment['date_created'])) .
                        ']/[Amount ' . $payment['transaction_amount'] .
                        ']/[Paid '   . $payment['total_paid_amount'] .
                        ']/[Coupon ' . $coupon .
                        ']/[Refund ' . $payment['amount_refunded'] . ']'
                );
            }

            if (count($paymentIds) != 0) {
                $this->updateMeta($order, '_Mercado_Pago_Payment_IDs', implode(', ', $paymentIds));
            }
        }

        $order->save();

        return $status;
    }

    /**
     * Adds each payment's payment_type_id to the merchant order payments.
     *
     * Merchant order payments carry no payment type, so the approved payments metric would read them as
     * unknown. The type comes from the last valid type getProcessedStatus received for that payment; this
     * never fetches, and a key is only added, never changed.
     *
     * @param mixed $data
     *
     * @return mixed
     */
    private function withPaymentTypes($data)
    {
        if (!is_array($data) || !isset($data['payments']) || !is_array($data['payments'])) {
            return $data;
        }

        foreach ($data['payments'] as $index => $payment) {
            if (!is_array($payment) || !isset($payment['id']) || !empty($payment['payment_type_id'])) {
                continue;
            }

            $type = $this->fetchedPaymentTypes[(string) $payment['id']] ?? null;
            if ($type !== null) {
                $data['payments'][$index]['payment_type_id'] = $type;
            }
        }

        return $data;
    }

    /**
     * Observe payment evidence during the notification and keep the last valid type
     * returned by the existing status and coupon reads.
     *
     * @return mixed
     * @throws Exception
     */
    private function fetchNotificationPayment(string $id, WC_Order $order)
    {
        $response = $this->requestPaymentInfo($id);
        $paymentInfo = $response->getData();

        if (
            $response->getStatus() === 200 && is_array($paymentInfo)
            && ($paymentInfo['status'] ?? null) === 'approved' && (string) ($paymentInfo['id'] ?? '') === $id
        ) {
            $this->orderStatus->observeCancellationPayment($order, $paymentInfo);
        }

        $type = is_array($paymentInfo) ? ($paymentInfo['payment_type_id'] ?? null) : null;
        if (is_string($type) && $type !== '') {
            $this->fetchedPaymentTypes[(string) $id] = $type;
        }

        return $paymentInfo;
    }

    private function getCouponAmount($paymentInfo): float
    {
        $coupon = is_array($paymentInfo) ? ($paymentInfo['coupon_amount'] ?? 0) : 0;

        if (!is_numeric($coupon)) {
            return 0.0;
        }

        $amount = (float) $coupon;

        return is_finite($amount) && $amount > 0 ? $amount : 0.0;
    }

    /**
     * Get merchant order payment info
     *
     * @param string $id
     *
     * @return mixed
     * @throws Exception
     */
    public function getPaymentInfo(string $id)
    {
        return $this->requestPaymentInfo($id)->getData();
    }

    private function requestPaymentInfo(string $id): HttpResponse
    {
        $headers = ['Authorization: Bearer ' . $this->seller->getCredentialsAccessToken()];
        return $this->requester->get("/v1/payments/$id", $headers);
    }
}
