<?php

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Background Confirmation (Server-to-Server) Webhook Controller
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

class Cardlink_CheckoutBackgroundconfirmationModuleFrontController extends ModuleFrontController
{
    public $ssl = false;
    public $auth = false;
    public $guestAllowed = true;

    /**
     * Report that the payment could not be confirmed and stop. Not a success
     * code, so that a gateway which retries gives us another chance to check.
     *
     * @param int $id_order
     *
     * @return void
     */
    private function replyUnconfirmed($id_order)
    {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'status' => 'unconfirmed',
            'message' => 'The payment could not be confirmed with the gateway',
            'order_id' => (int) $id_order
        ]);
        exit;
    }

    public function postProcess()
    {
        header('Content-Type: application/json; charset=utf-8');

        // Log client IP
        $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

        try {
            // Validate User-Agent
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            if (strpos($userAgent, 'Modirum HTTPClient') === false) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Invalid User-Agent',
                    'ip' => $clientIp
                ]);
                exit;
            }

            // Get and validate request data
            $responseData = Tools::getAllValues();

            if (empty($responseData)) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Empty request'
                ]);
                exit;
            }

            // Extract order ID from the payment gateway response
            $parts = explode('x', $responseData[Cardlink_Checkout\ApiFields::OrderId] ?? '');
            if (count($parts) < 2) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Invalid order ID format'
                ]);
                exit;
            }

            $id_cart = intval($parts[0]);
            $id_order = null;

            // Get order from cart
            $cart = new Cart($id_cart);
            if (!Validate::isLoadedObject($cart)) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Cart not found'
                ]);
                exit;
            }

            // Get the actual order (Order::getByCartId returns Order|false, not an array)
            $orderFromCart = Order::getByCartId($id_cart);
            if ($orderFromCart !== false && Validate::isLoadedObject($orderFromCart)) {
                $id_order = $orderFromCart->id;
            }

            // Validate payment gateway response signature
            $payMethod = $responseData['payMethod'] ?? 'card';
            if ($payMethod === 'IRIS') {
                // Only trust an IRIS response when IRIS is enabled. Otherwise its
                // secret and merchant id are unset, and a forged "IRIS" message
                // would be checked against empty values.
                $irisEnabled = Cardlink_Checkout\Constants::ENABLE_IRIS_PAYMENTS
                    && (bool) Configuration::get(Cardlink_Checkout\Constants::CONFIG_IRIS_ENABLE, null, null, null, '0');
                if (!$irisEnabled) {
                    http_response_code(403);
                    echo json_encode([
                        'success' => false,
                        'status' => 'error',
                        'message' => 'IRIS payments are not enabled'
                    ]);
                    exit;
                }
                $sharedSecret = Configuration::get(
                    Cardlink_Checkout\Constants::CONFIG_IRIS_SHARED_SECRET,
                    null,
                    null,
                    null,
                    ''
                );
                $merchantId = Configuration::get(
                    Cardlink_Checkout\Constants::CONFIG_IRIS_MERCHANT_ID,
                    null,
                    null,
                    null,
                    ''
                );
            } else {
                $sharedSecret = Configuration::get(
                    Cardlink_Checkout\Constants::CONFIG_SHARED_SECRET,
                    null,
                    null,
                    null,
                    ''
                );
                $merchantId = Configuration::get(
                    Cardlink_Checkout\Constants::CONFIG_MERCHANT_ID,
                    null,
                    null,
                    null,
                    ''
                );
            }

            // Validate merchant ID. Reject an unset merchant id outright, so a
            // forged response cannot satisfy this by matching an empty value.
            if (!is_string($merchantId) || $merchantId === ''
                || ($responseData[Cardlink_Checkout\ApiFields::MerchantId] ?? '') !== $merchantId) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Merchant ID mismatch'
                ]);
                exit;
            }

            // Enforce HTTPS in production mode
            $isProduction = Configuration::get(
                Cardlink_Checkout\Constants::CONFIG_TRANSACTION_ENVIRONMENT
            ) === Cardlink_Checkout\Constants::TRANSACTION_ENVIRONMENT_PRODUCTION;

            if ($isProduction && !isset($_SERVER['HTTPS'])) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'HTTPS required in production'
                ]);
                exit;
            }

            // Validate response signature
            $isValidSignature = Cardlink_Checkout\PaymentHelper::validateResponseData(
                $responseData,
                $sharedSecret
            );

            if (!$isValidSignature) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Invalid signature'
                ]);
                exit;
            }

            // Ask the gateway itself before treating anything as paid. Done
            // before taking the cart lock, so that a slow gateway does not hold
            // up the customer's return.
            $isConfirmed = in_array(
                $responseData[Cardlink_Checkout\ApiFields::Status],
                [
                    Cardlink_Checkout\Constants::TRANSACTION_STATUS_AUTHORIZED,
                    Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED,
                ],
                true
            ) && Cardlink_Checkout\PaymentVerifier::isConfirmedByGateway(
                $responseData,
                $merchantId,
                $sharedSecret
            );

            // Serialise with the browser return and any concurrent confirmation
            // for this cart, so they cannot both pass the existence check below
            // and each create an order. Re-read the order inside the lock; the
            // one taken before it may be stale. On timeout, carry on with a
            // logged warning rather than block the gateway's retry.
            if (!Cardlink_Checkout\PaymentResponseProcessor::acquireCartLock($id_cart)) {
                PrestaShopLogger::addLog(
                    'Cardlink: timed out waiting for the order lock on cart #' . (int) $id_cart
                    . '; proceeding without it',
                    2
                );
            }

            $orderFromCart = Order::getByCartId($id_cart);
            $id_order = ($orderFromCart !== false && Validate::isLoadedObject($orderFromCart))
                ? (int) $orderFromCart->id
                : null;

            // Get the payment status
            $paymentStatus = $responseData[Cardlink_Checkout\ApiFields::Status] ?? '';
            $cardlinkOrderId = $responseData[Cardlink_Checkout\ApiFields::OrderId] ?? '';
            $isCaptured = ($paymentStatus === Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED);
            $isAuthorized = ($paymentStatus === Cardlink_Checkout\Constants::TRANSACTION_STATUS_AUTHORIZED);
            $isSuccessful = ($isCaptured || $isAuthorized);

            // Check idempotency - if order is already in final state, skip processing
            if ($id_order) {
                $order = new Order($id_order);
                if (Validate::isLoadedObject($order)) {
                    $capturedState = (int) Configuration::get(
                        Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_CAPTURED,
                        null,
                        null,
                        null,
                        Configuration::get('PS_OS_PAYMENT')
                    );

                    $finalStates = [
                        Configuration::get('PS_OS_DELIVERED'),
                        Configuration::get('PS_OS_CANCELED'),
                        Configuration::get('PS_OS_REFUND'),
                        Configuration::get('PS_OS_ERROR'),
                        $capturedState,
                    ];

                    if (in_array($order->current_state, $finalStates)) {
                        http_response_code(200);
                        echo json_encode([
                            'success' => true,
                            'status' => 'already_processed',
                            'message' => 'Order already in final state',
                            'order_id' => $id_order,
                            'order_state' => $order->current_state,
                            'order_status' => $paymentStatus
                        ]);
                        exit;
                    }
                }
            }

            // If order doesn't exist yet and payment was successful, create the order
            if (!$id_order && $isSuccessful) {
                try {
                    $customer = new Customer($cart->id_customer);
                    if (!Validate::isLoadedObject($customer)) {
                        http_response_code(400);
                        echo json_encode([
                            'success' => false,
                            'status' => 'error',
                            'message' => 'Customer not found for cart'
                        ]);
                        exit;
                    }

                    // Determine order state based on payment status
                    if ($isCaptured) {
                        $orderState = (int) Configuration::get(
                            Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_CAPTURED,
                            null,
                            null,
                            null,
                            Configuration::get('PS_OS_PAYMENT')
                        );
                    } else {
                        $orderState = (int) Configuration::get(
                            Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_AUTHORIZED,
                            null,
                            null,
                            null,
                            Configuration::get('PS_CHECKOUT_STATE_AUTHORIZED')
                        );
                    }

                    // Get the module instance
                    $module = Module::getInstanceByName('cardlink_checkout');
                    if (!$module) {
                        http_response_code(500);
                        echo json_encode([
                            'success' => false,
                            'status' => 'error',
                            'message' => 'Module not found'
                        ]);
                        exit;
                    }

                    // Book what the gateway charged, not whatever the cart holds
                    // now: it can change while the gateway page is open. A
                    // mismatch lands in the payment-error state.
                    $paid = Cardlink_Checkout\PaymentResponseProcessor::reconcilePaidAmount(
                        $cart,
                        $responseData[Cardlink_Checkout\ApiFields::OrderAmount] ?? null,
                        $responseData[Cardlink_Checkout\ApiFields::Currency] ?? '',
                        $orderState,
                        'background confirmation'
                    );
                    $total_amount = $paid['amount'];
                    $orderState = $paid['orderState'];
                    if (!$isConfirmed && $paid['matches']) {
                        $orderState = Cardlink_Checkout\PaymentVerifier::getUnverifiedOrderStateId();
                    }

                    $paymentMethodName = Cardlink_Checkout\PaymentResponseProcessor::getPaymentMethodName(
                        $responseData,
                        $module->displayName
                    );

                    // Create the order
                    $module->validateOrder(
                        (int) $cart->id,
                        $orderState,
                        $total_amount,
                        $paymentMethodName,
                        null,
                        [],
                        (int) $cart->id_currency,
                        false,
                        $customer->secure_key
                    );

                    $id_order = $module->currentOrder;
                    $order = new Order($id_order);

                    if (!Validate::isLoadedObject($order)) {
                        http_response_code(500);
                        echo json_encode([
                            'success' => false,
                            'status' => 'error',
                            'message' => 'Failed to create order'
                        ]);
                        exit;
                    }

                    // Store Cardlink order ID
                    Cardlink_Checkout\PaymentResponseProcessor::storeCardlinkOrderId($id_order, $cardlinkOrderId);

                    // Create transaction record. Our own bookkeeping must not be
                    // able to abort the payment record below: cardlink_order_id
                    // is unique, so a browser response that got here first makes
                    // this throw, and the order would then be left paid with no
                    // payment of its own. A retry cannot repair it either, since
                    // the idempotency check above sees a finished order and stops.
                    try {
                        CardlinkPaymentTransaction::createTransaction([
                            'id_order' => $id_order,
                            'cardlink_order_id' => $cardlinkOrderId,
                            'cardlink_tx_id' => $responseData[Cardlink_Checkout\ApiFields::TransactionId] ?? null,
                            'cardlink_pay_status' => $isConfirmed
                                ? $paymentStatus
                                : Cardlink_Checkout\Constants::TRANSACTION_STATUS_UNVERIFIED,
                            'cardlink_pay_method' => $payMethod,
                            'cardlink_pay_ref' => $responseData[Cardlink_Checkout\ApiFields::PaymentReferenceId] ?? null,
                            'order_amount' => $total_amount,
                            'currency' => Currency::getIsoCodeById((int) $cart->id_currency),
                            'transaction_type' => $isCaptured ? 'sale' : 'authorize'
                        ]);
                    } catch (\Exception $txEx) {
                        PrestaShopLogger::addLog(
                            'Cardlink: Failed to create transaction record for order #' . (int) $id_order
                            . ': ' . $txEx->getMessage(),
                            3
                        );
                    }

                    // Handle payment record and invoice based on transaction type
                    // Nothing is recorded as paid until the gateway confirms it.
                    if ($isCaptured && $isConfirmed) {
                        Cardlink_Checkout\PaymentResponseProcessor::handleCapturedPaymentRecord(
                            $order,
                            $responseData,
                            $total_amount,
                            $paymentMethodName
                        );
                    } elseif (!$isCaptured) {
                        Cardlink_Checkout\PaymentResponseProcessor::handlePreAuthCleanup($order);
                    }

                    if (!$isConfirmed) {
                        $this->replyUnconfirmed($id_order);
                    }

                    http_response_code(200);
                    echo json_encode([
                        'success' => true,
                        'status' => 'order_created',
                        'message' => 'Order created successfully',
                        'order_id' => $id_order,
                        'order_state' => $orderState,
                        'order_status' => $paymentStatus
                    ]);
                    exit;

                } catch (Exception $e) {
                    // Log the detail; do not reflect the exception text back to the
                    // caller, which can be unauthenticated here.
                    PrestaShopLogger::addLog(
                        'Cardlink: background confirmation failed to create order for cart #' . (int) $id_cart
                        . ': ' . $e->getMessage(),
                        3
                    );
                    http_response_code(500);
                    echo json_encode([
                        'success' => false,
                        'status' => 'error',
                        'message' => 'Failed to create order'
                    ]);
                    exit;
                }
            }

            // If order doesn't exist and payment was not successful, just acknowledge
            if (!$id_order && !$isSuccessful) {
                http_response_code(200);
                echo json_encode([
                    'success' => true,
                    'status' => 'no_action',
                    'message' => 'Payment not successful, no order to create',
                    'order_status' => $paymentStatus
                ]);
                exit;
            }

            // An order already exists for this cart. Before touching it, make
            // sure it is ours and belongs to this exact payment. The cart id
            // comes from the attacker-controllable orderid, so an order placed
            // on the same cart by another payment method (e.g. cash on delivery,
            // bank wire) must not be flipped to paid by a Cardlink confirmation,
            // and a confirmation for one gateway order must not land on a
            // different one.
            if ($id_order) {
                $existingOrder = new Order($id_order);
                $storedOrderId = Db::getInstance()->getValue(
                    'SELECT cardlink_order_id FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . (int) $id_order
                );

                $belongsToModule = Validate::isLoadedObject($existingOrder)
                    && $existingOrder->module === 'cardlink_checkout';
                $matchesPayment = ($storedOrderId !== false && (string) $storedOrderId !== ''
                    && (string) $storedOrderId === (string) $cardlinkOrderId);

                if (!$belongsToModule || !$matchesPayment) {
                    PrestaShopLogger::addLog(
                        'Cardlink: confirmation for gateway order ' . $cardlinkOrderId
                        . ' does not match order #' . (int) $id_order . ' (module '
                        . (Validate::isLoadedObject($existingOrder) ? $existingOrder->module : '?')
                        . ', stored ' . var_export($storedOrderId, true) . '); ignored',
                        2,
                        null,
                        'Order',
                        (int) $id_order,
                        true
                    );

                    http_response_code(200);
                    echo json_encode([
                        'success' => false,
                        'status' => 'ignored',
                        'message' => 'Confirmation does not match the order for this cart'
                    ]);
                    exit;
                }
            }

            if ($id_order && $isSuccessful && !$isConfirmed) {
                $this->replyUnconfirmed($id_order);
            }

            // The amount of an order still waiting for confirmation is checked
            // before it is marked as paid.
            if ($id_order && Cardlink_Checkout\PaymentVerifier::isAwaitingConfirmation($existingOrder)
                && $isSuccessful) {
                $settled = Cardlink_Checkout\PaymentVerifier::settleConfirmedOrder(
                    $existingOrder,
                    $responseData,
                    (int) ($isCaptured
                        ? Configuration::get(Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_CAPTURED, null, null, null, Configuration::get('PS_OS_PAYMENT'))
                        : Configuration::get(Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_AUTHORIZED, null, null, null, Configuration::get('PS_CHECKOUT_STATE_AUTHORIZED'))),
                    Cardlink_Checkout\PaymentResponseProcessor::getPaymentMethodName($responseData)
                );

                http_response_code(200);
                echo json_encode([
                    'success' => $settled,
                    'status' => $settled ? 'processed' : 'ignored',
                    'message' => $settled ? 'Order updated successfully' : 'Order was not changed',
                    'order_id' => $id_order,
                    'order_status' => $paymentStatus
                ]);
                exit;
            }

            // Store transaction data for existing order
            $transaction = CardlinkPaymentTransaction::getByCardlinkOrderId($cardlinkOrderId);

            if (!$transaction && $id_order) {
                CardlinkPaymentTransaction::createTransaction([
                    'id_order' => $id_order,
                    'cardlink_order_id' => $cardlinkOrderId,
                    'cardlink_tx_id' => $responseData[Cardlink_Checkout\ApiFields::TransactionId] ?? null,
                    'cardlink_pay_status' => $paymentStatus,
                    'cardlink_pay_method' => $payMethod,
                    'cardlink_pay_ref' => $responseData[Cardlink_Checkout\ApiFields::PaymentReferenceId] ?? null,
                    'order_amount' => $responseData[Cardlink_Checkout\ApiFields::OrderAmount] ?? 0,
                    'currency' => $responseData[Cardlink_Checkout\ApiFields::Currency] ?? 'EUR',
                    'transaction_type' => $isCaptured ? 'sale' : 'authorize'
                ]);
            } elseif ($transaction) {
                $transaction->cardlink_tx_id = $responseData[Cardlink_Checkout\ApiFields::TransactionId] ?? $transaction->cardlink_tx_id;
                $transaction->cardlink_pay_status = $paymentStatus;
                $transaction->cardlink_pay_method = $payMethod;
                $transaction->cardlink_pay_ref = $responseData[Cardlink_Checkout\ApiFields::PaymentReferenceId] ?? $transaction->cardlink_pay_ref;
                $transaction->save();
            }

            // Update existing order status based on payment status
            if ($id_order) {
                $order = new Order($id_order);
                if (Validate::isLoadedObject($order)) {
                    $newOrderState = null;

                    switch ($paymentStatus) {
                        case Cardlink_Checkout\Constants::TRANSACTION_STATUS_AUTHORIZED:
                            $newOrderState = (int) Configuration::get(
                                Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_AUTHORIZED,
                                null,
                                null,
                                null,
                                Configuration::get('PS_CHECKOUT_STATE_AUTHORIZED')
                            );
                            break;

                        case Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED:
                            $newOrderState = (int) Configuration::get(
                                Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_CAPTURED,
                                null,
                                null,
                                null,
                                Configuration::get('PS_OS_PAYMENT')
                            );
                            break;

                        case Cardlink_Checkout\Constants::TRANSACTION_STATUS_CANCELED:
                            $newOrderState = (int) Configuration::get('PS_OS_CANCELED');
                            break;

                        case Cardlink_Checkout\Constants::TRANSACTION_STATUS_REFUSED:
                        case Cardlink_Checkout\Constants::TRANSACTION_STATUS_ERROR:
                            $newOrderState = (int) Configuration::get('PS_OS_ERROR');
                            break;
                    }

                    if ($newOrderState !== null && $newOrderState !== $order->current_state) {
                        $history = new OrderHistory();
                        $history->id_order = $id_order;
                        $history->changeIdOrderState($newOrderState, $id_order);
                        $history->save();
                    }

                    // Store Cardlink order ID in the order
                    Cardlink_Checkout\PaymentResponseProcessor::storeCardlinkOrderId($id_order, $cardlinkOrderId);

                    // Handle payment record and invoice based on transaction type
                    // For captured (sale) transactions, create/update payment record with card details
                    // For pre-authorized transactions, clean up any auto-created payment/invoice
                    $orderAmount = (float)($responseData[Cardlink_Checkout\ApiFields::OrderAmount] ?? $order->total_paid);
                    
                    if ($isCaptured) {
                        Cardlink_Checkout\PaymentResponseProcessor::handleCapturedPaymentRecord(
                            $order,
                            $responseData,
                            $orderAmount,
                            Cardlink_Checkout\PaymentResponseProcessor::getPaymentMethodName($responseData)
                        );
                    } else {
                        Cardlink_Checkout\PaymentResponseProcessor::handlePreAuthCleanup($order);
                    }

                    http_response_code(200);
                    echo json_encode([
                        'success' => true,
                        'status' => 'processed',
                        'message' => 'Order updated successfully',
                        'order_id' => $id_order,
                        'order_state' => $newOrderState,
                        'order_status' => $paymentStatus
                    ]);
                    exit;
                }
            }

            http_response_code(200);
            echo json_encode([
                'success' => true,
                'status' => 'ok',
                'message' => 'Request processed',
                'order_id' => $id_order,
                'order_status' => $paymentStatus
            ]);

        } catch (\Throwable $e) {
            // This catch wraps code that runs before the signature is validated, so
            // the caller may be unauthenticated. Log the internal detail and return
            // a generic message rather than reflecting the exception text.
            PrestaShopLogger::addLog(
                'Cardlink: background confirmation error: ' . get_class($e) . ': ' . $e->getMessage(),
                3
            );
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'status' => 'error',
                'message' => 'Internal error'
            ]);
        }

        exit;
    }
}
