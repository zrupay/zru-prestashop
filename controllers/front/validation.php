<?php
/**
 * zru Module
 *
 * Copyright (c) 2026 Zru
 *
 * @category  Payment
 * @author    Zru, <www.zrupay.com>
 * @copyright 2026, Zru
 * @link      https://www.zrupay.com/
 * @license   http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 *
 * Description:
 *
 * Payment module zru
 *
 * --
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to hola@zrupay.com so we can send you a copy immediately.
 */

if (!defined('_PS_VERSION_')) {
    exit();
}

require_once dirname(__FILE__) . '/../../lib/ZRU/ZRUClient.php';

class ZruValidationModuleFrontController extends ModuleFrontController
{
    /** Seconds to wait for another notification of the same cart to finish */
    const LOCK_TIMEOUT = 15;

    public $ssl = true;

    /** @var string|null Name of the database lock held by this request */
    private $lockName = null;

    /**
     * Server-to-server notification (IPN) sent by Zru.
     *
     * The notification is authenticated by its signature (checkSignature),
     * computed with the secret key of the merchant. Status, amount, cart id
     * and sale id are signed fields, so they are taken from the notification
     * itself and no request is made to the Zru API.
     *
     * @see FrontController::postProcess()
     */
    public function postProcess()
    {
        if (!$this->module->isPayment()) {
            $this->exitWithResponse(503, 'Module inactive or incomplete configuration.');
        }

        $json = (array) json_decode(Tools::file_get_contents('php://input'));
        if (empty($json['id']) || !is_string($json['id'])) {
            $this->exitWithResponse(400, 'Invalid notification payload.');
        }

        $zru = new ZRU\ZRUClient(Configuration::get('ZRU_KEY'), Configuration::get('ZRU_SECRET_KEY'));
        $notificationData = $zru->NotificationData($json);

        try {
            $validSignature = $notificationData->checkSignature();
        } catch (\Throwable $e) {
            $validSignature = false;
        }
        if (!$validSignature) {
            $this->log('notification with an invalid signature rejected.', 3);
            $this->exitWithResponse(400, 'Invalid notification signature.');
        }

        if (!$notificationData->isTransaction()) {
            $this->exitWithResponse(200, 'Notification ignored: not a transaction.');
        }

        /* A refund, made from PrestaShop or from the Zru panel */
        if ($notificationData->notification_type === 'sale_refund') {
            $this->processRefund($notificationData);
        }

        /* Only a completed payment creates the order */
        if ($notificationData->notification_type !== 'sale_created'
            || !$notificationData->isStatusDone()
            || !empty($notificationData->fail)) {
            $this->exitWithResponse(200, 'Notification ignored: not a completed payment.');
        }

        $transactionId = (string) $notificationData->id;
        $cartId = (int) $notificationData->order_id;

        if (!is_numeric($notificationData->amount)) {
            $this->log(sprintf('notification of the transaction %s without a valid amount.', $transactionId), 3, $cartId);
            $this->exitWithResponse(400, 'Invalid notification amount.');
        }
        $amount = (float) $notificationData->amount;

        $cart = new Cart($cartId);
        if (!Validate::isLoadedObject($cart)) {
            $this->log(sprintf('unable to load the cart of the transaction %s.', $transactionId), 3);
            $this->exitWithResponse(400, 'Unable to load the cart of this transaction.');
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            $this->log(sprintf('unable to load the customer of the transaction %s.', $transactionId), 3, $cartId);
            $this->exitWithResponse(400, 'Unable to load the customer of this transaction.');
        }

        /* Sale id of the payment: it is the id needed to refund it later */
        $saleId = (string) $notificationData->sale_id;

        /* Two notifications of the same cart must not create two orders */
        if (!$this->acquireLock($cartId)) {
            $this->log('another notification of this cart is still being processed.', 2, $cartId);
            $this->exitWithResponse(503, 'Another notification of this cart is being processed.');
        }

        if ($cart->orderExists()) {
            $this->warnIfDuplicatedPayment($cartId, $transactionId, $saleId);
            $this->exitWithResponse(200, 'Order already created for this cart.');
        }

        $orderState = (int) Configuration::get('PS_OS_PAYMENT');
        $cartCurrency = new Currency((int) $cart->id_currency);

        /* Same context PaymentModule::validateOrder() works with */
        $this->context->cart = $cart;
        $this->context->customer = $customer;
        $this->context->currency = $cartCurrency;
        $this->context->language = new Language((int) $cart->id_lang);

        /* PrestaShop itself creates the order as "Payment error" when the
           amount paid differs from the cart total; leave a trace of it. */
        $cartTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
        if (number_format($cartTotal, 2, '.', '') !== number_format($amount, 2, '.', '')) {
            $this->log(sprintf(
                'transaction %s paid %s but the cart total is %s.',
                $transactionId,
                number_format($amount, 2, '.', ''),
                number_format($cartTotal, 2, '.', '')
            ), 3, $cartId);
        }

        try {
            $this->module->validateOrder(
                (int) $cart->id,
                $orderState,
                $amount,
                $this->module->displayName,
                sprintf('Zru transaction ID: %s. Zru sale ID: %s.', $transactionId, $saleId !== '' ? $saleId : '-'),
                /* The order payment keeps the sale id: it is what a refund needs */
                array('transaction_id' => $saleId !== '' ? $saleId : $transactionId),
                (int) $cart->id_currency,
                false,
                $customer->secure_key
            );
        } catch (\Exception $e) {
            /* Another process may have created the order in the meantime */
            if ($cart->orderExists()) {
                $this->exitWithResponse(200, 'Order already created for this cart.');
            }
            $this->log(sprintf(
                'unable to create the order of the transaction %s (%s).',
                $transactionId,
                $e->getMessage()
            ), 4, $cartId);
            $this->exitWithResponse(500, 'Unable to create the order.');
        }

        $this->exitWithResponse(200, 'OK');
    }

    /**
     * Register a refund in the order: a negative payment with the sale id
     * and, once the whole payment has been refunded, the "Refunded" status.
     *
     * @param ZRU\NotificationData $notificationData signature already verified
     */
    private function processRefund($notificationData)
    {
        if (!empty($notificationData->fail) || !$notificationData->isSaleRefund()) {
            $this->exitWithResponse(200, 'Notification ignored: not a completed refund.');
        }

        $saleId = (string) $notificationData->sale_id;
        $cartId = (int) $notificationData->order_id;

        if ($saleId === '' || !is_numeric($notificationData->amount) || (float) $notificationData->amount <= 0) {
            $this->log(sprintf('refund notification of the sale %s without a valid amount.', $saleId), 3, $cartId);
            $this->exitWithResponse(400, 'Invalid refund notification.');
        }
        $amount = (float) Tools::ps_round((float) $notificationData->amount, 2);

        if (!$this->acquireLock($cartId)) {
            $this->log('another notification of this cart is still being processed.', 2, $cartId);
            $this->exitWithResponse(503, 'Another notification of this cart is being processed.');
        }

        $order = new Order((int) Order::getIdByCartId($cartId));
        if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name) {
            $this->log(sprintf('refund of the sale %s received for a cart without a Zru order.', $saleId), 3, $cartId);
            $this->exitWithResponse(400, 'Unable to load the order of this refund.');
        }

        $payments = $this->module->getOrderPaymentTotals($order);
        if ($payments['sale_id'] !== $saleId) {
            $this->logOrder(sprintf('refund received for the sale %s, which is not the payment of this order.', $saleId), 3, $order);
            $this->exitWithResponse(400, 'The refund does not belong to the payment of this order.');
        }

        /* A refund notification has no id of its own: one sent again cannot
           be told apart from a new refund, but it can never exceed the payment. */
        $refunded = Tools::ps_round($payments['refunded'] + $amount, 2);
        if ($refunded > $payments['paid']) {
            $this->logOrder(sprintf(
                'refund of %s ignored: with it the refunds (%s) would exceed the amount paid (%s).'
                . ' It is probably a notification sent again.',
                number_format($amount, 2, '.', ''),
                number_format($refunded, 2, '.', ''),
                number_format($payments['paid'], 2, '.', '')
            ), 2, $order);
            $this->exitWithResponse(200, 'Refund ignored: it exceeds the amount paid.');
        }

        try {
            $currency = new Currency((int) $order->id_currency);

            $orderPayment = new OrderPayment();
            $orderPayment->order_reference = $order->reference;
            $orderPayment->id_currency = (int) $order->id_currency;
            $orderPayment->conversion_rate = Validate::isLoadedObject($currency) ? (float) $currency->conversion_rate : 1;
            $orderPayment->payment_method = $this->module->displayName;
            $orderPayment->transaction_id = $saleId;
            $orderPayment->amount = -$amount;
            $orderPayment->date_add = date('Y-m-d H:i:s');
            if (!$orderPayment->add()) {
                throw new \Exception('the refund payment could not be saved');
            }

            if ($refunded >= $payments['paid']) {
                $refundState = (int) Configuration::get('PS_OS_REFUND');
                if ($refundState && (int) $order->getCurrentState() !== $refundState) {
                    $order->setCurrentState($refundState);
                }
            }
        } catch (\Exception $e) {
            $this->logOrder(sprintf(
                'unable to register the refund of %s (%s).',
                number_format($amount, 2, '.', ''),
                $e->getMessage()
            ), 4, $order);
            $this->exitWithResponse(500, 'Unable to register the refund.');
        }

        $this->logOrder(sprintf(
            'refund of %s registered (sale %s).',
            number_format($amount, 2, '.', ''),
            $saleId
        ), 1, $order);
        $this->exitWithResponse(200, 'OK');
    }

    /**
     * Same as log(), attached to an order.
     *
     * @param string $message
     * @param int $severity
     * @param Order $order
     */
    private function logOrder($message, $severity, $order)
    {
        try {
            PrestaShopLogger::addLog(
                'Zru: ' . Tools::substr(strip_tags((string) $message), 0, 500),
                (int) $severity,
                null,
                'Order',
                (int) $order->id,
                true
            );
        } catch (\Exception $e) {
            /* Ignored on purpose: a logging failure must not change the response */
        }
    }

    /**
     * A completed payment arrives for a cart that already has an order. When
     * it is not the payment registered in that order, the customer has paid
     * the same cart twice (two payment pages opened): leave a trace so the
     * merchant can refund it.
     *
     * @param int $cartId
     * @param string $transactionId
     * @param string $saleId
     */
    private function warnIfDuplicatedPayment($cartId, $transactionId, $saleId)
    {
        if ($saleId === '') {
            return;
        }

        $orderId = (int) Order::getIdByCartId((int) $cartId);
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        foreach ($order->getOrderPaymentCollection() as $orderPayment) {
            if (in_array($orderPayment->transaction_id, array($saleId, $transactionId), true)) {
                return;
            }
        }

        PrestaShopLogger::addLog(
            sprintf(
                'Zru: possible duplicated payment. The order already exists and a second payment has been received'
                . ' (transaction %s, sale %s). Check it in your Zru panel and refund it if needed.',
                $transactionId,
                $saleId
            ),
            3,
            null,
            'Order',
            $orderId,
            true
        );
    }

    /**
     * Named database lock, so two simultaneous notifications of the same cart
     * are processed one after the other.
     *
     * @param int $cartId
     * @return bool
     */
    private function acquireLock($cartId)
    {
        $name = 'zru_cart_' . (int) $this->context->shop->id . '_' . (int) $cartId;
        try {
            $acquired = Db::getInstance()->getValue(
                'SELECT GET_LOCK(\'' . pSQL(_DB_PREFIX_ . $name) . '\', ' . (int) self::LOCK_TIMEOUT . ')',
                false
            );
        } catch (\Exception $e) {
            /* Locks unavailable: carry on, orderExists() is still checked */
            return true;
        }

        /* false/null: the database could not run GET_LOCK, carry on as above */
        if ($acquired === false || $acquired === null) {
            return true;
        }
        if ((int) $acquired !== 1) {
            return false;
        }
        $this->lockName = _DB_PREFIX_ . $name;

        return true;
    }

    private function releaseLock()
    {
        if ($this->lockName === null) {
            return;
        }
        try {
            Db::getInstance()->getValue('SELECT RELEASE_LOCK(\'' . pSQL($this->lockName) . '\')', false);
        } catch (\Exception $e) {
            /* The lock is released anyway when the connection is closed */
        }
        $this->lockName = null;
    }

    /**
     * Write to the PrestaShop logs (Advanced parameters > Logs). It never
     * interrupts the notification.
     *
     * @param string $message
     * @param int $severity 1 info, 2 warning, 3 error, 4 critical
     * @param int|null $cartId
     */
    private function log($message, $severity, $cartId = null)
    {
        try {
            PrestaShopLogger::addLog(
                'Zru: ' . Tools::substr(strip_tags((string) $message), 0, 500),
                (int) $severity,
                null,
                $cartId ? 'Cart' : null,
                $cartId ? (int) $cartId : null,
                true
            );
        } catch (\Exception $e) {
            /* Ignored on purpose: a logging failure must not change the response */
        }
    }

    /**
     * @param int $httpCode
     * @param string $message
     */
    private function exitWithResponse($httpCode, $message)
    {
        $this->releaseLock();
        http_response_code($httpCode);
        header('Content-Type: text/plain; charset=utf-8');
        exit($message);
    }
}
