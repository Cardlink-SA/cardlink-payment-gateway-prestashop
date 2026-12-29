<?php

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Payment Response Processor Helper
 * Shared logic for both user-facing and webhook payment processing
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

namespace Cardlink_Checkout;

use Configuration;
use OrderHistory;
use Order;
use Cart;
use Exception;

/**
 * Helper class to process payment responses uniformly
 * Can be used by both response.php controller and background confirmation webhook
 */
class PaymentResponseProcessor
{
    /**
     * Process payment response and update order accordingly
     *
     * @param array $responseData Payment gateway response data
     * @param int $id_order PrestaShop order ID
     * @param Cart $cart Cart object
     * @param string $paymentMethod Payment method (card, IRIS)
     *
     * @return array Result array with status and message
     *
     * @throws Exception
     */
    public static function processPaymentResponse($responseData, $id_order, $cart, $paymentMethod = 'card')
    {
        $paymentStatus = $responseData[ApiFields::Status] ?? '';
        $cardlinkOrderId = $responseData[ApiFields::OrderId] ?? '';
        $txId = $responseData[ApiFields::TransactionId] ?? null;
        $paymentRef = $responseData[ApiFields::PaymentReferenceId] ?? null;
        $orderAmount = (float) ($responseData[ApiFields::OrderAmount] ?? 0);
        $currency = $responseData[ApiFields::Currency] ?? 'EUR';

        // Store or update transaction record
        $transaction = \CardlinkPaymentTransaction::getByCardlinkOrderId($cardlinkOrderId);

        if (!$transaction) {
            $transaction = \CardlinkPaymentTransaction::createTransaction([
                'id_order' => $id_order,
                'cardlink_order_id' => $cardlinkOrderId,
                'cardlink_tx_id' => $txId,
                'cardlink_pay_status' => $paymentStatus,
                'cardlink_pay_method' => $paymentMethod,
                'cardlink_pay_ref' => $paymentRef,
                'order_amount' => $orderAmount,
                'currency' => $currency,
                'transaction_type' => self::getTransactionTypeFromStatus($paymentStatus)
            ]);
        } else {
            $transaction->cardlink_tx_id = $txId ?? $transaction->cardlink_tx_id;
            $transaction->cardlink_pay_status = $paymentStatus;
            $transaction->cardlink_pay_method = $paymentMethod;
            $transaction->cardlink_pay_ref = $paymentRef ?? $transaction->cardlink_pay_ref;
            $transaction->save();
        }

        // Determine new order state based on payment status
        $newOrderState = self::getOrderStateForPaymentStatus($paymentStatus);

        // Update order status if different from current
        if ($id_order && $newOrderState !== null) {
            $order = new Order($id_order);
            if (\Validate::isLoadedObject($order)) {
                if ($order->current_state !== $newOrderState) {
                    $history = new OrderHistory();
                    $history->id_order = $id_order;
                    $history->changeIdOrderState($newOrderState, $id_order);
                    $history->save();
                }
            }
        }

        return [
            'success' => true,
            'status' => $paymentStatus,
            'order_id' => $id_order,
            'transaction_id' => $txId,
            'new_state' => $newOrderState
        ];
    }

    /**
     * Get transaction type from payment status
     *
     * @param string $paymentStatus Payment status from gateway
     *
     * @return string Transaction type
     */
    private static function getTransactionTypeFromStatus($paymentStatus)
    {
        switch ($paymentStatus) {
            case Constants::TRANSACTION_STATUS_AUTHORIZED:
                return 'authorize';
            case Constants::TRANSACTION_STATUS_CAPTURED:
                return 'sale';
            case Constants::TRANSACTION_STATUS_CANCELED:
                return 'cancel';
            case Constants::TRANSACTION_STATUS_REFUSED:
            case Constants::TRANSACTION_STATUS_ERROR:
                return 'error';
            default:
                return 'unknown';
        }
    }

    /**
     * Get PrestaShop order state ID for a given payment status
     *
     * @param string $paymentStatus Payment status from gateway
     *
     * @return int|null Order state ID or null
     */
    private static function getOrderStateForPaymentStatus($paymentStatus)
    {
        switch ($paymentStatus) {
            case Constants::TRANSACTION_STATUS_AUTHORIZED:
                return (int) Configuration::get(
                    Constants::CONFIG_ORDER_STATUS_AUTHORIZED,
                    null,
                    null,
                    null,
                    Configuration::get('PS_CHECKOUT_STATE_AUTHORIZED')
                );

            case Constants::TRANSACTION_STATUS_CAPTURED:
                return (int) Configuration::get(
                    Constants::CONFIG_ORDER_STATUS_CAPTURED,
                    null,
                    null,
                    null,
                    Configuration::get('PS_OS_PAYMENT')
                );

            case Constants::TRANSACTION_STATUS_CANCELED:
                return (int) Configuration::get('PS_OS_CANCELED');

            case Constants::TRANSACTION_STATUS_REFUSED:
            case Constants::TRANSACTION_STATUS_ERROR:
                return (int) Configuration::get('PS_OS_ERROR');

            default:
                return null;
        }
    }

    /**
     * Handle payment error/cancellation
     *
     * @param array $responseData Response data
     * @param int $id_order Order ID
     * @param string $errorType 'canceled' or 'error'
     *
     * @return array Result array
     */
    public static function handlePaymentError($responseData, $id_order, $errorType = 'error')
    {
        $cardlinkOrderId = $responseData[ApiFields::OrderId] ?? '';
        $errorMessage = $responseData[ApiFields::Message] ?? 'Unknown error';

        // Store transaction record with error status
        $transaction = \CardlinkPaymentTransaction::getByCardlinkOrderId($cardlinkOrderId);

        if (!$transaction) {
            $status = ($errorType === 'canceled') ?
                Constants::TRANSACTION_STATUS_CANCELED :
                Constants::TRANSACTION_STATUS_ERROR;

            \CardlinkPaymentTransaction::createTransaction([
                'id_order' => $id_order,
                'cardlink_order_id' => $cardlinkOrderId,
                'cardlink_pay_status' => $status,
                'transaction_type' => $errorType
            ]);
        }

        // Update order status to error or canceled
        if ($id_order) {
            $order = new Order($id_order);
            if (\Validate::isLoadedObject($order)) {
                $newOrderState = ($errorType === 'canceled') ?
                    (int) Configuration::get('PS_OS_CANCELED') :
                    (int) Configuration::get('PS_OS_ERROR');

                if ($order->current_state !== $newOrderState) {
                    $history = new OrderHistory();
                    $history->id_order = $id_order;
                    $history->changeIdOrderState($newOrderState, $id_order);
                    $history->save();
                }
            }
        }

        return [
            'success' => false,
            'status' => $errorType,
            'message' => $errorMessage,
            'order_id' => $id_order
        ];
    }

    /**
     * Check if response indicates a successful payment
     *
     * @param array $responseData Response data
     *
     * @return bool
     */
    public static function isSuccessfulPayment($responseData)
    {
        $status = $responseData[ApiFields::Status] ?? '';

        return in_array($status, [
            Constants::TRANSACTION_STATUS_AUTHORIZED,
            Constants::TRANSACTION_STATUS_CAPTURED
        ]);
    }

    /**
     * Check if response indicates payment was canceled by customer
     *
     * @param array $responseData Response data
     *
     * @return bool
     */
    public static function isPaymentCanceled($responseData)
    {
        return ($responseData[ApiFields::Status] ?? '') === Constants::TRANSACTION_STATUS_CANCELED;
    }

    /**
     * Check if response indicates payment was refused/errored
     *
     * @param array $responseData Response data
     *
     * @return bool
     */
    public static function isPaymentRefused($responseData)
    {
        $status = $responseData[ApiFields::Status] ?? '';

        return in_array($status, [
            Constants::TRANSACTION_STATUS_REFUSED,
            Constants::TRANSACTION_STATUS_ERROR
        ]);
    }

    /**
     * Payment method label stored on the order and its payment record, which
     * is what the merchant sees in the Payment column of the orders list.
     * IRIS gets a suffix of its own, the same way the wallets are marked
     * "(Apple Pay)" and "(Google Pay)", so bank transfers stand apart from cards.
     *
     * @param array $responseData Payment gateway response data
     * @param string $baseName Module display name
     *
     * @return string
     */
    public static function getPaymentMethodName($responseData, $baseName = 'Cardlink Checkout')
    {
        if (($responseData[ApiFields::PaymentMethod] ?? '') === 'IRIS') {
            return $baseName . ' (IRIS)';
        }

        return $baseName;
    }

    /**
     * Acquire a short-lived advisory lock for a cart, so the browser return and
     * the background confirmation (or two of either arriving at once) cannot
     * both pass the "does an order exist" check and each create an order.
     *
     * MySQL releases the lock when this request's connection closes, so callers
     * do not have to release it on every exit path. A caller that times out
     * waiting should fall through to its own existence check rather than block.
     *
     * @param int $idCart Cart id
     * @param int $timeout Seconds to wait for the lock
     *
     * @return bool True when the lock is held by this request
     */
    public static function acquireCartLock($idCart, $timeout = 10)
    {
        $got = \Db::getInstance()->getValue(
            'SELECT GET_LOCK(\'' . pSQL(self::cartLockName($idCart)) . '\', ' . (int) $timeout . ')'
        );

        return (string) $got === '1';
    }

    /**
     * Release a cart lock taken with acquireCartLock(). Optional: the lock is
     * released anyway when the request's DB connection closes.
     *
     * @param int $idCart Cart id
     *
     * @return void
     */
    public static function releaseCartLock($idCart)
    {
        \Db::getInstance()->getValue(
            'SELECT RELEASE_LOCK(\'' . pSQL(self::cartLockName($idCart)) . '\')'
        );
    }

    /**
     * Name of the advisory lock for a cart. Scoped by table prefix so two shops
     * sharing a database server do not share locks.
     *
     * @param int $idCart Cart id
     *
     * @return string
     */
    private static function cartLockName($idCart)
    {
        return 'cardlink_order_' . _DB_PREFIX_ . (int) $idCart;
    }

    /**
     * Check the amount and currency the gateway reports as paid against the
     * cart the order is about to be created from, and decide what to book.
     *
     * The cart is read again when the confirmation arrives, which can be well
     * after the payment started, and the customer can still change it while
     * the gateway page is open. Booking the cart's current total as paid would
     * then put a larger order in a paid state than the gateway charged. The
     * signed response carries the amount that was actually paid.
     *
     * On a match the cart total and the given state come back unchanged. On a
     * mismatch the order goes to the payment-error state at the amount that
     * was actually paid, so the merchant sees what was charged and PrestaShop's
     * own amount check in validateOrder() agrees with the state.
     *
     * @param Cart $cart Cart the order is created from
     * @param mixed $paidAmount Amount the gateway reports as paid
     * @param string $paidCurrency ISO 4217 code the gateway reports
     * @param int $orderState State to use when the amounts match
     * @param string $source Entry point, for the log
     *
     * @return array{amount: float, orderState: int, matches: bool}
     */
    public static function reconcilePaidAmount($cart, $paidAmount, $paidCurrency, $orderState, $source = '')
    {
        $cartTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $cartCurrency = strtoupper((string) \Currency::getIsoCodeById((int) $cart->id_currency));

        $paid = is_numeric($paidAmount) ? (float) $paidAmount : null;
        $currency = strtoupper(trim((string) $paidCurrency));

        if ($paid !== null && abs($paid - $cartTotal) < 0.005 && $currency === $cartCurrency) {
            return ['amount' => $cartTotal, 'orderState' => (int) $orderState, 'matches' => true];
        }

        \PrestaShopLogger::addLog(
            'Cardlink' . ($source !== '' ? ' (' . $source . ')' : '') . ': the gateway reports '
            . (is_scalar($paidAmount) ? (string) $paidAmount : 'no amount') . ' ' . $currency
            . ' paid, but cart #' . (int) $cart->id . ' totals ' . $cartTotal . ' ' . $cartCurrency
            . '. The order is created in the payment-error state for the amount paid.',
            3,
            null,
            'Cart',
            (int) $cart->id,
            true
        );

        return [
            'amount' => $paid !== null ? $paid : 0.0,
            'orderState' => (int) Configuration::get('PS_OS_ERROR'),
            'matches' => false,
        ];
    }

    /**
     * Handle payment record creation/update for captured (sale) transactions
     * Creates payment record with card details and links to invoice
     *
     * The order of operations matters here. PrestaShop's validateOrder() has
     * already inserted a placeholder row in order_payment carrying no
     * transaction id, and this method used to delete that row before inserting
     * its own. Anything going wrong in between - and every failure in here is
     * swallowed - left the order sitting in "Payment accepted" with no payment
     * row at all. Our row is written first now, and the placeholders are only
     * removed once there is something to replace them with.
     *
     * @param Order $order PrestaShop Order object
     * @param array $responseData Payment gateway response data
     * @param float $amount Payment amount
     * @param string $paymentMethodName Display name for payment method
     *
     * @return bool Success status
     */
    public static function handleCapturedPaymentRecord($order, $responseData, $amount, $paymentMethodName = 'Cardlink Checkout')
    {
        if (!\Validate::isLoadedObject($order)) {
            \PrestaShopLogger::addLog('Cardlink: cannot record a captured payment, the order could not be loaded', 3);

            return false;
        }

        try {
            $cardNumber = 'n/a';
            $cardExpiration = 'n/a';

            if (array_key_exists(ApiFields::ExtTokenPanEnd, $responseData)) {
                $cardNumber = str_pad($responseData[ApiFields::ExtTokenPanEnd], 16, 'x', STR_PAD_LEFT);

                if (array_key_exists(ApiFields::ExtTokenExpiration, $responseData)) {
                    $date = \DateTime::createFromFormat('Ymd', $responseData[ApiFields::ExtTokenExpiration]);
                    if ($date !== false) {
                        $cardExpiration = $date->format('m/Y');
                    }
                }
            }

            // PrestaShop adds a row of its own, without a transaction id, when
            // the order is created in a paid state. Note which rows those are,
            // but leave them alone until our own record exists.
            $placeholderIds = self::getPlaceholderPaymentIds($order);

            // IRIS settles by bank transfer and returns no txId, only a
            // paymentRef. The gateway order id is the last resort: an empty
            // transaction id would make our row indistinguishable from the
            // placeholders above, and a later call would delete it as one.
            $transactionId = (string) ($responseData[ApiFields::TransactionId] ?? '');
            if ($transactionId === '') {
                $transactionId = (string) ($responseData[ApiFields::PaymentReferenceId] ?? '');
            }
            if ($transactionId === '') {
                $transactionId = (string) ($responseData[ApiFields::OrderId] ?? '');
            }

            $payMethod = $responseData[ApiFields::PaymentMethod] ?? $responseData['payMethod'] ?? 'card';

            $amount = (float) $amount;
            if ($amount <= 0) {
                // OrderPayment treats a zero amount as a missing required field
                // and refuses to save, which would leave the order with nothing.
                \PrestaShopLogger::addLog(
                    'Cardlink: captured payment for order #' . (int) $order->id . ' reported an amount of '
                    . $amount . ', falling back to the order total',
                    2
                );
                $amount = (float) $order->total_paid;
            }

            // No LIMIT here: Db::getValue() appends its own LIMIT 1, and with a
            // second one the statement is invalid and never runs.
            $sql = 'SELECT id_order_payment FROM `' . _DB_PREFIX_ . 'order_payment`
                    WHERE `order_reference` = \'' . pSQL($order->reference) . '\'
                    AND `transaction_id` = \'' . pSQL($transactionId) . '\'';
            $existingPayment = (int) \Db::getInstance()->getValue($sql);

            if ($existingPayment) {
                // Update existing payment record with card details
                \Db::getInstance()->update(
                    'order_payment',
                    [
                        'card_number' => pSQL($cardNumber),
                        'card_expiration' => pSQL($cardExpiration),
                        'card_brand' => pSQL($payMethod)
                    ],
                    'id_order_payment = ' . $existingPayment
                );

                $paymentId = $existingPayment;
            } else {
                // Create new payment record with full details
                $orderPayment = new \OrderPayment();
                $orderPayment->order_reference = $order->reference;
                $orderPayment->id_currency = (int) $order->id_currency;
                // Leaving the rate unset writes a 0, which skews the paid totals
                // the order page derives from these rows and makes the Stats
                // module's SUM(amount / conversion_rate) NULL. Use the order's
                // own rate so orders in a non-default currency convert correctly.
                $orderPayment->conversion_rate = (float) $order->conversion_rate > 0
                    ? (float) $order->conversion_rate
                    : 1;
                $orderPayment->amount = $amount;
                $orderPayment->payment_method = $paymentMethodName;
                $orderPayment->transaction_id = $transactionId;
                $orderPayment->card_number = $cardNumber;
                $orderPayment->card_expiration = $cardExpiration;
                $orderPayment->card_brand = $payMethod;
                $orderPayment->date_add = date('Y-m-d H:i:s');

                if (!$orderPayment->save() || !$orderPayment->id) {
                    // The customer has paid. Say so loudly, and keep PrestaShop's
                    // placeholder row - it is worth more than no row at all.
                    \PrestaShopLogger::addLog(
                        'Cardlink: could not create the payment record for order #' . (int) $order->id
                        . ' (' . $payMethod . ', transaction ' . $transactionId . ', amount ' . $amount . ')',
                        3
                    );

                    return false;
                }

                if ($transactionId !== '') {
                    // Deduplicate: if a concurrent request also inserted a record for this
                    // transaction, keep only the one with the lowest id and discard the rest.
                    $minId = (int) \Db::getInstance()->getValue(
                        'SELECT MIN(id_order_payment) FROM `' . _DB_PREFIX_ . 'order_payment`
                         WHERE `order_reference` = \'' . pSQL($order->reference) . '\'
                         AND `transaction_id` = \'' . pSQL($transactionId) . '\''
                    );

                    if ($minId && $minId !== (int) $orderPayment->id) {
                        // A concurrent insert beat us; remove our duplicate.
                        $orderPayment->delete();
                        $orderPayment->id = $minId;
                    } elseif ($minId) {
                        // We were first; remove any later duplicates.
                        \Db::getInstance()->execute(
                            'DELETE FROM `' . _DB_PREFIX_ . 'order_payment`
                             WHERE `order_reference` = \'' . pSQL($order->reference) . '\'
                             AND `transaction_id` = \'' . pSQL($transactionId) . '\'
                             AND `id_order_payment` > ' . $minId
                        );
                    }
                }

                $paymentId = (int) $orderPayment->id;
            }

            // Link from both branches. An updated record can be missing its
            // invoice link just as easily as a new one, and that link is the
            // other half of what the merchant sees as "Payment (0)".
            self::linkPaymentToInvoices($order, $paymentId);

            // Our record is in place, so the placeholders can go now.
            self::deletePlaceholderPayments($placeholderIds, $paymentId);

            return true;
        } catch (\Throwable $e) {
            // \Throwable rather than \Exception: a PHP Error raised in here used
            // to escape this handler completely, after the rows it removed first.
            \PrestaShopLogger::addLog(
                'Cardlink: Failed to handle captured payment record for order #' . (int) $order->id
                . ': ' . get_class($e) . ': ' . $e->getMessage(),
                3
            );

            return false;
        }
    }

    /**
     * Ids of the payment rows PrestaShop created by itself for this order.
     * They carry no transaction id, which is what tells them apart from ours.
     *
     * @param Order $order PrestaShop Order object
     *
     * @return int[]
     */
    private static function getPlaceholderPaymentIds($order)
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT `id_order_payment` FROM `' . _DB_PREFIX_ . 'order_payment`
             WHERE `order_reference` = \'' . pSQL($order->reference) . '\'
             AND (`transaction_id` IS NULL OR `transaction_id` = \'\')'
        );

        $ids = [];

        foreach ((array) $rows as $row) {
            $ids[] = (int) $row['id_order_payment'];
        }

        return $ids;
    }

    /**
     * Remove PrestaShop's placeholder payment rows together with their invoice
     * links, which would otherwise point at rows that no longer exist.
     *
     * @param int[] $placeholderIds Rows noted before the payment was recorded
     * @param int $keepId Id of the record that replaces them
     *
     * @return void
     */
    private static function deletePlaceholderPayments($placeholderIds, $keepId)
    {
        $ids = array_diff(array_filter(array_map('intval', $placeholderIds)), [(int) $keepId]);

        if (empty($ids)) {
            return;
        }

        $idList = implode(',', $ids);

        \Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_payment` WHERE `id_order_payment` IN (' . $idList . ')'
        );
        \Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'order_payment` WHERE `id_order_payment` IN (' . $idList . ')'
        );
    }

    /**
     * Attach a payment record to every invoice of the order, skipping links
     * that are already there.
     *
     * @param Order $order PrestaShop Order object
     * @param int $paymentId Id of the payment record to attach
     *
     * @return void
     */
    private static function linkPaymentToInvoices($order, $paymentId)
    {
        if (!$paymentId) {
            return;
        }

        $invoices = $order->getInvoicesCollection();

        if (!$invoices || $invoices->count() === 0) {
            return;
        }

        foreach ($invoices as $invoice) {
            $exists = \Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_invoice_payment`
                 WHERE id_order_invoice = ' . (int) $invoice->id . '
                 AND id_order_payment = ' . (int) $paymentId
            );

            if (!$exists) {
                \Db::getInstance()->insert('order_invoice_payment', [
                    'id_order_invoice' => (int) $invoice->id,
                    'id_order_payment' => (int) $paymentId,
                    'id_order' => (int) $order->id
                ]);
            }
        }
    }

    /**
     * Handle pre-authorized transaction cleanup
     * Deletes auto-created payment records and invoices for pre-auth orders
     *
     * @param Order $order PrestaShop Order object
     *
     * @return bool Success status
     */
    public static function handlePreAuthCleanup($order)
    {
        try {
            // Delete all auto-created payment records
            // The payment record will be created when a capture is performed
            \Db::getInstance()->delete(
                'order_payment',
                'order_reference = \'' . pSQL($order->reference) . '\''
            );

            // Delete any auto-created invoices for pre-authorized orders
            // Invoice will be created when capture is performed with the captured amount
            $invoices = $order->getInvoicesCollection();
            if ($invoices && $invoices->count() > 0) {
                foreach ($invoices as $invoice) {
                    // Delete invoice-payment links first
                    \Db::getInstance()->delete(
                        'order_invoice_payment',
                        'id_order_invoice = ' . (int)$invoice->id
                    );
                    // Delete the invoice
                    $invoice->delete();
                }
            }
            
            return true;
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog('Cardlink: Failed to handle pre-auth cleanup: ' . $e->getMessage(), 3);
            return false;
        }
    }

    /**
     * Store Cardlink order ID in the orders table
     *
     * @param int $orderId PrestaShop order ID
     * @param string $cardlinkOrderId Cardlink gateway order ID
     *
     * @return bool Success status
     */
    public static function storeCardlinkOrderId($orderId, $cardlinkOrderId)
    {
        try {
            return \Db::getInstance()->update(
                'orders',
                ['cardlink_order_id' => pSQL($cardlinkOrderId)],
                'id_order = ' . (int)$orderId
            );
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog('Cardlink: Failed to store cardlink_order_id: ' . $e->getMessage(), 3);
            return false;
        }
    }

    /**
     * Full order processing after successful payment
     * Handles transaction record, payment record, and invoice management
     *
     * @param int $orderId PrestaShop order ID
     * @param Order $order PrestaShop Order object
     * @param array $responseData Payment gateway response data
     * @param float $amount Order amount
     * @param string $paymentMethodName Display name for payment method
     *
     * @return bool Success status
     */
    public static function processSuccessfulPayment($orderId, $order, $responseData, $amount, $paymentMethodName = 'Cardlink Checkout')
    {
        $cardlinkOrderId = $responseData[ApiFields::OrderId] ?? '';
        $paymentStatus = $responseData[ApiFields::Status] ?? '';
        $payMethod = $responseData[ApiFields::PaymentMethod] ?? $responseData['payMethod'] ?? 'card';
        $isCaptured = ($paymentStatus === Constants::TRANSACTION_STATUS_CAPTURED);

        // Store Cardlink order ID
        self::storeCardlinkOrderId($orderId, $cardlinkOrderId);

        // Create/update transaction record
        $transaction = \CardlinkPaymentTransaction::getByCardlinkOrderId($cardlinkOrderId);
        
        if (!$transaction) {
            try {
                \CardlinkPaymentTransaction::createTransaction([
                    'id_order' => $orderId,
                    'cardlink_order_id' => $cardlinkOrderId,
                    'cardlink_tx_id' => $responseData[ApiFields::TransactionId] ?? null,
                    'cardlink_pay_status' => $paymentStatus,
                    'cardlink_pay_method' => $payMethod,
                    'cardlink_pay_ref' => $responseData[ApiFields::PaymentReferenceId] ?? null,
                    'order_amount' => $amount,
                    'currency' => $responseData[ApiFields::Currency] ?? \Currency::getIsoCodeById((int)$order->id_currency),
                    'transaction_type' => $isCaptured ? 'sale' : 'authorize'
                ]);
            } catch (\Exception $txEx) {
                \PrestaShopLogger::addLog('Cardlink: Failed to create transaction record: ' . $txEx->getMessage(), 3);
            }
        } else {
            // Update existing transaction
            $transaction->cardlink_tx_id = $responseData[ApiFields::TransactionId] ?? $transaction->cardlink_tx_id;
            $transaction->cardlink_pay_status = $paymentStatus;
            $transaction->cardlink_pay_method = $payMethod;
            $transaction->cardlink_pay_ref = $responseData[ApiFields::PaymentReferenceId] ?? $transaction->cardlink_pay_ref;
            $transaction->save();
        }

        // Handle payment record based on transaction type
        if ($isCaptured) {
            self::handleCapturedPaymentRecord($order, $responseData, $amount, $paymentMethodName);
        } else {
            self::handlePreAuthCleanup($order);
        }

        return true;
    }
}
