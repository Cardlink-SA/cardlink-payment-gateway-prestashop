<?php

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Payment Verifier Helper - Confirms a payment with the gateway itself
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

namespace Cardlink_Checkout;

use Configuration;
use Order;
use OrderHistory;

require_once(dirname(__FILE__) . '/../apifields.php');
require_once(dirname(__FILE__) . '/../constants.php');
require_once(dirname(__FILE__) . '/TransactionOperationHelper.php');
require_once(dirname(__FILE__) . '/PaymentResponseProcessor.php');

/**
 * A payment result reaches the shop through the customer's browser, so its
 * signature is not the only thing an order in a paid state should rest on.
 * This class asks the gateway directly, over the XML API, whether the payment
 * exists. An order that cannot be confirmed is still created, but in a separate
 * unpaid state until a later confirmation or the merchant settles it.
 */
class PaymentVerifier
{
    /**
     * Seconds to wait for the gateway. The customer may be waiting on this.
     */
    const STATUS_TIMEOUT = 20;

    /**
     * Ask the gateway whether the payment a result describes really exists.
     *
     * Never throws: any failure to get a clear answer counts as unconfirmed.
     *
     * @param array $responseData Signed payment result
     * @param string $merchantId Merchant id the payment was made under
     * @param string $sharedSecret Shared secret of that merchant id
     *
     * @return bool
     */
    public static function isConfirmedByGateway($responseData, $merchantId, $sharedSecret)
    {
        $cardlinkOrderId = (string) ($responseData[ApiFields::OrderId] ?? '');

        if (($responseData[ApiFields::PaymentMethod] ?? '') === 'IRIS') {
            $businessPartner = Configuration::get(Constants::CONFIG_IRIS_BUSINESS_PARTNER, null, null, null, Constants::BUSINESS_PARTNER_NEXI);
            $environment = Configuration::get(Constants::CONFIG_IRIS_TRANSACTION_ENVIRONMENT, null, null, null, Constants::TRANSACTION_ENVIRONMENT_PRODUCTION);
        } else {
            $businessPartner = Configuration::get(Constants::CONFIG_BUSINESS_PARTNER, null, null, null, Constants::BUSINESS_PARTNER_CARDLINK);
            $environment = Configuration::get(Constants::CONFIG_TRANSACTION_ENVIRONMENT, null, null, null, Constants::TRANSACTION_ENVIRONMENT_PRODUCTION);
        }

        try {
            $status = TransactionOperationHelper::checkTransactionStatus(
                $cardlinkOrderId,
                $merchantId,
                $sharedSecret,
                $businessPartner,
                $environment,
                self::STATUS_TIMEOUT
            );
        } catch (\Throwable $e) {
            $status = ['error' => get_class($e) . ': ' . $e->getMessage()];
        }

        // An order id that took several attempts comes back with one entry per
        // attempt, and the successful one is not necessarily the first.
        $transactions = !empty($status['transactions']) ? $status['transactions'] : [$status];

        foreach ($transactions as $transaction) {
            if (is_array($transaction) && self::transactionMatches($transaction, $responseData)) {
                return true;
            }
        }

        $reported = $status['Status'] ?? $status['error'] ?? $status['Description'] ?? 'no status';

        \PrestaShopLogger::addLog(
            'Cardlink: the gateway did not confirm payment ' . $cardlinkOrderId . ' ('
            . ($responseData[ApiFields::Status] ?? '') . ' '
            . ($responseData[ApiFields::OrderAmount] ?? '') . ' '
            . ($responseData[ApiFields::Currency] ?? '') . '). It reported: '
            . (is_scalar($reported) ? (string) $reported : 'an unreadable status')
            . '. Check the transaction in the Cardlink back office before shipping.',
            3,
            null,
            'Cart',
            (int) $cardlinkOrderId,
            true
        );

        return false;
    }

    /**
     * Compare one transaction the gateway reports with a payment result.
     *
     * @param array $transaction
     * @param array $responseData
     *
     * @return bool
     */
    private static function transactionMatches($transaction, $responseData)
    {
        $claimedStatus = (string) ($responseData[ApiFields::Status] ?? '');
        $actualStatus = strtoupper(self::text($transaction, 'Status'));

        // A pre-authorization may have been captured by the time we ask.
        $acceptable = $claimedStatus === Constants::TRANSACTION_STATUS_AUTHORIZED
            ? [Constants::TRANSACTION_STATUS_AUTHORIZED, Constants::TRANSACTION_STATUS_CAPTURED]
            : [Constants::TRANSACTION_STATUS_CAPTURED];

        if (!in_array($actualStatus, $acceptable, true)) {
            return false;
        }

        $actualOrderId = self::text($transaction, 'OrderId');
        if ($actualOrderId !== '' && $actualOrderId !== (string) ($responseData[ApiFields::OrderId] ?? '')) {
            return false;
        }

        $claimedAmount = $responseData[ApiFields::OrderAmount] ?? null;
        $actualAmount = self::text($transaction, 'OrderAmount');
        if (!is_numeric($claimedAmount) || !is_numeric($actualAmount)
            || abs((float) $claimedAmount - (float) $actualAmount) >= 0.005) {
            return false;
        }

        return strtoupper(self::text($transaction, 'Currency'))
            === strtoupper(trim((string) ($responseData[ApiFields::Currency] ?? '')));
    }

    /**
     * Read a text field, whichever case the gateway used for its first letter.
     *
     * @param array $transaction
     * @param string $name
     *
     * @return string
     */
    private static function text($transaction, $name)
    {
        $value = $transaction[$name] ?? $transaction[lcfirst($name)] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Order state for payments the gateway has not confirmed. Created on first
     * use, so it does not depend on the module's upgrade having been run.
     *
     * @return int The payment-error state if the state cannot be created
     */
    public static function getUnverifiedOrderStateId()
    {
        try {
            $id = (int) Configuration::get(Constants::CONFIG_ORDER_STATUS_UNVERIFIED);
            if ($id && self::isUsableState($id)) {
                return $id;
            }

            // Uninstalling removes the configuration but not the state.
            $id = (int) \Db::getInstance()->getValue(
                'SELECT `id_order_state` FROM `' . _DB_PREFIX_ . 'order_state`
                 WHERE `module_name` = \'' . pSQL(Constants::MODULE_NAME) . '\' AND `deleted` = 0'
            );

            if (!$id) {
                $state = new \OrderState();
                $state->name = [];
                foreach (\Language::getLanguages(false) as $language) {
                    $state->name[(int) $language['id_lang']] = $language['iso_code'] === 'el'
                        ? 'Αναμονή επιβεβαίωσης πληρωμής Cardlink'
                        : 'Awaiting Cardlink payment confirmation';
                }
                $state->module_name = Constants::MODULE_NAME;
                $state->color = '#FF8C00';
                $state->send_email = false;
                $state->invoice = false;
                $state->logable = false;
                $state->paid = false;
                $state->shipped = false;
                $state->delivery = false;
                $state->hidden = false;
                $state->unremovable = true;

                if ($state->add()) {
                    $id = (int) $state->id;
                }
            }

            if ($id) {
                Configuration::updateGlobalValue(Constants::CONFIG_ORDER_STATUS_UNVERIFIED, $id);

                return $id;
            }
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog(
                'Cardlink: could not prepare the order state for unconfirmed payments: ' . $e->getMessage(),
                3
            );
        }

        return (int) Configuration::get('PS_OS_ERROR');
    }

    /**
     * @param int $id
     *
     * @return bool
     */
    private static function isUsableState($id)
    {
        $state = new \OrderState($id);

        return \Validate::isLoadedObject($state) && !$state->deleted;
    }

    /**
     * Whether an order is waiting for the gateway to confirm its payment.
     *
     * @param Order $order
     *
     * @return bool
     */
    public static function isAwaitingConfirmation($order)
    {
        $id = (int) Configuration::get(Constants::CONFIG_ORDER_STATUS_UNVERIFIED);

        return $id > 0 && (int) $order->current_state === $id;
    }

    /**
     * Whether an order was placed through this module for this exact payment.
     *
     * @param Order $order
     * @param string $cardlinkOrderId
     *
     * @return bool
     */
    public static function orderBelongsToPayment($order, $cardlinkOrderId)
    {
        if (!\Validate::isLoadedObject($order) || $order->module !== Constants::MODULE_NAME) {
            return false;
        }

        $stored = \Db::getInstance()->getValue(
            'SELECT `cardlink_order_id` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $order->id,
            false
        );

        return (string) $stored !== '' && (string) $stored === (string) $cardlinkOrderId;
    }

    /**
     * Move an order out of the unconfirmed state, once the gateway has
     * confirmed its payment.
     *
     * @param Order $order
     * @param array $responseData Payment result the gateway confirmed
     * @param int $orderState State to move the order to
     * @param string $paymentMethodName
     *
     * @return bool False when the order was left as it is
     */
    public static function settleConfirmedOrder($order, $responseData, $orderState, $paymentMethodName)
    {
        $amount = (float) ($responseData[ApiFields::OrderAmount] ?? 0);

        if (!self::isAwaitingConfirmation($order) || !$orderState) {
            return false;
        }

        if (abs($amount - (float) $order->total_paid) >= 0.005) {
            \PrestaShopLogger::addLog(
                'Cardlink: the gateway confirmed ' . $amount . ' for order #' . (int) $order->id
                . ', which totals ' . (float) $order->total_paid . '. The order was left unconfirmed.',
                3,
                null,
                'Order',
                (int) $order->id,
                true
            );

            return false;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) $orderState, (int) $order->id);
        $history->save();

        return PaymentResponseProcessor::processSuccessfulPayment(
            (int) $order->id,
            new Order((int) $order->id),
            $responseData,
            $amount,
            $paymentMethodName
        );
    }
}
