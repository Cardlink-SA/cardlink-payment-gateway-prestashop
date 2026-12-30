<?php

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Payment Response Handle Controller
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

class Cardlink_CheckoutResponseModuleFrontController extends ModuleFrontController
{
    // public $ssl = true;
    // public $auth = true;
    // public $guestAllowed = false;

    public const ERROR_REDIRECT_URI = 'index.php?controller=order&step=1';

    public function postProcess()
    {
        // When the return came through the same-origin relay (returnrelay), the
        // Lax session cookie is already present on this request, so keep it. Only
        // the direct cross-site return (iframe / MPI context) needs the cookie
        // relaxed to SameSite=None.
        if (!Tools::getValue('relay')) {
            \Cardlink_Checkout\PaymentHelper::forceSessionCookieSameSiteNone();
        }

        $success = false;

        /**
         * Get current cart object from session
         */
        $contextCart = $this->context->cart;

        $responseData = Tools::getAllValues();

        $parts = explode('x', $responseData[Cardlink_Checkout\ApiFields::OrderId]);

        if (count($parts) < 2) {
            Tools::redirect(self::ERROR_REDIRECT_URI);
        }

        $cart = new Cart(intval($parts[0]));

        if (!Validate::isLoadedObject($cart)) {
            Tools::redirect(self::ERROR_REDIRECT_URI);
        }

        /**
         * Verify if this module is enabled and if the cart has
         * a valid customer, delivery address and invoice address
         */
        if (
            !$this->module->active || $cart->id_customer == 0
        ) {
            Tools::redirect(self::ERROR_REDIRECT_URI);
        }

        $payMethod = @$responseData['payMethod'];

        if ($payMethod == 'IRIS') {
            // Only trust an IRIS response when IRIS is actually enabled. Otherwise
            // its secret is unset and validateResponseData would be asked to check
            // against an empty secret, which is how a card-only shop could be
            // tricked into accepting a forged "IRIS" response.
            $irisEnabled = Cardlink_Checkout\Constants::ENABLE_IRIS_PAYMENTS
                && (bool) Configuration::get(Cardlink_Checkout\Constants::CONFIG_IRIS_ENABLE, null, null, null, '0');
            if (!$irisEnabled) {
                Tools::redirect(self::ERROR_REDIRECT_URI);
            }
            $sharedSecret = Configuration::get(Cardlink_Checkout\Constants::CONFIG_IRIS_SHARED_SECRET, null, null, null, '');
            $merchantId = Configuration::get(Cardlink_Checkout\Constants::CONFIG_IRIS_MERCHANT_ID, null, null, null, '');
        } else {
            $sharedSecret = Configuration::get(Cardlink_Checkout\Constants::CONFIG_SHARED_SECRET, null, null, null, '');
            $merchantId = Configuration::get(Cardlink_Checkout\Constants::CONFIG_MERCHANT_ID, null, null, null, '');
        }

        // The merchant id must match the configured one. Without this check the
        // response digest is signed over mid and orderid joined with no
        // separator, so digits can be shifted from mid into orderid to retarget
        // a signed response at another cart. The background confirmation already
        // checks this.
        if (!is_string($merchantId) || $merchantId === ''
            || ($responseData[Cardlink_Checkout\ApiFields::MerchantId] ?? '') !== $merchantId) {
            Tools::redirect(self::ERROR_REDIRECT_URI);
        }

        // Verify that the response is coming from the payment gateway.
        $isValidPaymentGatewayResponse = Cardlink_Checkout\PaymentHelper::validateResponseData(
            $responseData,
            $sharedSecret
        );

        if (!$isValidPaymentGatewayResponse) {
            Tools::redirect(self::ERROR_REDIRECT_URI);
        }

        $customer = new Customer($cart->id_customer);

        $paymentMethodName = Cardlink_Checkout\PaymentResponseProcessor::getPaymentMethodName(
            $responseData,
            $this->module->displayName
        );

        // If the response identifies the transaction as either AUTHORIZED or CAPTURED.
        if (
            $responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_AUTHORIZED
            || $responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED
        ) {
            $isValidXlsBonusPaymentGatewayResponse = true;

            if (array_key_exists(Cardlink_Checkout\ApiFields::XlsBonusDigest, $responseData)) {
                $isValidXlsBonusPaymentGatewayResponse = Cardlink_Checkout\PaymentHelper::validateXlsBonusResponseData(
                    $responseData,
                    $sharedSecret
                );
            }

            if ($isValidXlsBonusPaymentGatewayResponse == true) {

                if ($responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_AUTHORIZED) {
                    $orderState = (int) Configuration::get(Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_AUTHORIZED, null, null, null, Configuration::get('PS_CHECKOUT_STATE_AUTHORIZED'));
                } else if ($responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED) {
                    $orderState = (int) Configuration::get(Cardlink_Checkout\Constants::CONFIG_ORDER_STATUS_CAPTURED, null, null, null, Configuration::get('PS_OS_PAYMENT'));
                } else {
                    Tools::redirect(self::ERROR_REDIRECT_URI);
                }

                // Book what the gateway charged, not whatever the cart holds
                // now: it can change while the gateway page is open. This has
                // to come after the state above, which it may override with
                // the payment-error state.
                $paid = Cardlink_Checkout\PaymentResponseProcessor::reconcilePaidAmount(
                    $cart,
                    $responseData[Cardlink_Checkout\ApiFields::OrderAmount] ?? null,
                    $responseData[Cardlink_Checkout\ApiFields::Currency] ?? '',
                    $orderState,
                    'browser return'
                );
                $total_amount = $paid['amount'];
                $confirmedOrderState = $orderState;
                $orderState = $paid['orderState'];

                // Ask the gateway itself before treating the order as paid.
                // Done before taking the cart lock, so that a slow gateway does
                // not hold up the background confirmation.
                $isConfirmed = Cardlink_Checkout\PaymentVerifier::isConfirmedByGateway(
                    $responseData,
                    $merchantId,
                    $sharedSecret
                );
                if (!$isConfirmed && $paid['matches']) {
                    $orderState = Cardlink_Checkout\PaymentVerifier::getUnverifiedOrderStateId();
                }

                try {
                    // Determine if this is a captured (sale) or pre-authorized transaction
                    $isCaptured = ($responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_CAPTURED);

                    // Serialise with the background confirmation (and any other
                    // concurrent return) for this cart, so they cannot both pass
                    // the existence check and each create an order. The lock is
                    // released when this request's DB connection closes.
                    Cardlink_Checkout\PaymentResponseProcessor::acquireCartLock((int) $cart->id);

                    // Check if order was already created by backgroundconfirmation webhook
                    $existingOrderId = Order::getIdByCartId((int) $cart->id);
                    if ($existingOrderId) {
                        // Order already exists - skip to success redirect
                        $order_id = (int) $existingOrderId;
                        $order_details = new Order($order_id);

                        // The cart may have been ordered with another payment
                        // method. That order is not ours to touch.
                        if ($order_details->module !== $this->module->name) {
                            PrestaShopLogger::addLog(
                                'Cardlink: payment ' . $responseData[Cardlink_Checkout\ApiFields::OrderId]
                                . ' is for a cart already ordered with ' . $order_details->module
                                . ' (order #' . $order_id . '); the order was not changed',
                                3
                            );
                            Tools::redirect(self::ERROR_REDIRECT_URI);
                        }

                        $isSamePayment = Cardlink_Checkout\PaymentVerifier::orderBelongsToPayment(
                            $order_details,
                            $responseData[Cardlink_Checkout\ApiFields::OrderId]
                        );
                        if (!$isSamePayment) {
                            PrestaShopLogger::addLog(
                                'Cardlink: order #' . $order_id . ' already belongs to another payment than '
                                . $responseData[Cardlink_Checkout\ApiFields::OrderId]
                                . '. Check for a double payment; the order was not changed',
                                3
                            );
                        } elseif ($isConfirmed) {
                            // Only acts on an order still waiting for this.
                            Cardlink_Checkout\PaymentVerifier::settleConfirmedOrder(
                                $order_details,
                                $responseData,
                                $confirmedOrderState,
                                $paymentMethodName
                            );
                            $order_details = new Order($order_id);
                        }

                        // The background confirmation got here first and created
                        // the order. If its own payment record did not survive,
                        // this is the last chance to put one back: the webhook
                        // will not try again once the order is in a final state,
                        // and the merchant would be left with "Payment (0)" on a
                        // paid order. Harmless when the record is already there.
                        if ($isCaptured && $isConfirmed && $isSamePayment
                            && !Cardlink_Checkout\PaymentVerifier::isAwaitingConfirmation($order_details)
                            && $order_details->getOrderPaymentCollection()->count() === 0) {
                            PrestaShopLogger::addLog(
                                'Cardlink: order #' . $order_id . ' was created without a payment record, recreating it',
                                2
                            );

                            Cardlink_Checkout\PaymentResponseProcessor::handleCapturedPaymentRecord(
                                $order_details,
                                $responseData,
                                $total_amount,
                                $paymentMethodName
                            );
                        }
                    } else {
                        // Don't pass transaction_id to validateOrder - it creates a payment record without card details
                        // We'll create/update the payment record ourselves with full card details
                        $extraVars = [];

                        $this->module->validateOrder(
                            (int) $cart->id,
                            $orderState,
                            $total_amount,
                            $paymentMethodName,
                            null,
                            $extraVars,
                            (int) $cart->id_currency,
                            false,
                            $customer->secure_key
                        );

                        $order_id = $this->module->currentOrder;
                        $order_details = new Order($order_id);

                        // Store Cardlink order ID in the order for later capture/void operations
                        $cardlink_order_id = $responseData[Cardlink_Checkout\ApiFields::OrderId];
                        
                        Cardlink_Checkout\PaymentResponseProcessor::storeCardlinkOrderId($order_id, $cardlink_order_id);

                        // Update the order_details object to reflect the change
                        $order_details->cardlink_order_id = $cardlink_order_id;

                        // Create initial transaction record for the payment
                        try {
                            \CardlinkPaymentTransaction::createTransaction([
                                'id_order' => $order_id,
                                'cardlink_order_id' => $cardlink_order_id,
                                'cardlink_tx_id' => $responseData[Cardlink_Checkout\ApiFields::TransactionId] ?? null,
                                'cardlink_pay_status' => $isConfirmed
                                    ? $responseData[Cardlink_Checkout\ApiFields::Status]
                                    : Cardlink_Checkout\Constants::TRANSACTION_STATUS_UNVERIFIED,
                                'cardlink_pay_method' => $responseData[Cardlink_Checkout\ApiFields::PaymentMethod] ?? $payMethod,
                                'cardlink_pay_ref' => $responseData[Cardlink_Checkout\ApiFields::PaymentReferenceId] ?? null,
                                'order_amount' => $total_amount,
                                'currency' => Currency::getIsoCodeById((int) $cart->id_currency),
                                'transaction_type' => $isCaptured ? 'sale' : 'authorize'
                            ]);
                        } catch (\Exception $txEx) {
                            // Log error but don't fail the order
                            PrestaShopLogger::addLog('Cardlink: Failed to create transaction record: ' . $txEx->getMessage(), 3);
                        }

                        // For captured (sale) transactions, create/update payment record with card details
                        // For pre-authorized transactions, delete any auto-created payment record and invoice
                        // Payment record will be created upon capture for pre-auth
                        // Nothing is recorded as paid until the gateway confirms it.
                        if ($isCaptured && $isConfirmed) {
                            Cardlink_Checkout\PaymentResponseProcessor::handleCapturedPaymentRecord(
                                $order_details,
                                $responseData,
                                $total_amount,
                                $paymentMethodName
                            );
                        } elseif (!$isCaptured) {
                            Cardlink_Checkout\PaymentResponseProcessor::handlePreAuthCleanup($order_details);
                        }
                    }
                    // End of else block - order_details is now set either from existing order or new order


                } catch (\Exception $ex) {
                    // Log the internal error; do not reflect the exception text back
                    // in the redirect URL where it would be shown to the customer.
                    PrestaShopLogger::addLog(
                        'Cardlink: order creation failed on browser return for cart #' . (int) $cart->id
                        . ': ' . $ex->getMessage(),
                        3
                    );
                    Tools::redirect(self::ERROR_REDIRECT_URI);
                }


                try {
                    if ($isConfirmed && array_key_exists(Cardlink_Checkout\ApiFields::ExtToken, $responseData)) {
                        $stored_token = new Cardlink_Checkout\StoredToken();
                        $stored_token->active = true;
                        $stored_token->id_customer = $order_details->id_customer;
                        $stored_token->token = $responseData[Cardlink_Checkout\ApiFields::ExtToken];
                        $stored_token->type = $responseData[Cardlink_Checkout\ApiFields::PaymentMethod];
                        $stored_token->last_4digits = $responseData[Cardlink_Checkout\ApiFields::ExtTokenPanEnd];
                        $stored_token->expiration = $responseData[Cardlink_Checkout\ApiFields::ExtTokenExpiration];
                        $stored_token->save();
                    }
                } catch (\Exception $e) {
                }

                $id_order = $order_details->id;
                $id_shop = $order_details->id_shop;
                $id_lang = $order_details->id_lang;
                $success = true;
            }
        } else if (
            $responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_CANCELED
            || $responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_REFUSED
            || $responseData[Cardlink_Checkout\ApiFields::Status] === Cardlink_Checkout\Constants::TRANSACTION_STATUS_ERROR
        ) {
            //$this->errors = Cardlink_Checkout\PaymentHelper::markCanceledPayment($this->module, $order_details, true);
        }

        $useIframe = false;

        if ($payMethod != 'IRIS') {
            $useIframe = boolval(Configuration::get(Cardlink_Checkout\Constants::CONFIG_USE_IFRAME, null, null, null, '0'));
        }

        // If the payment flow executed inside the IFRAME, send out a redirection form page to force open the final response page in the parent frame (store window/tab).
        if ($useIframe) {
            if ($success) {
                $redirectParameters = [
                    'id_shop' => $id_shop,
                    'id_cart' => (int) $cart->id,
                    'id_module' => (int) $this->module->id,
                    'id_order' => $id_order,
                    'key' => $customer->secure_key
                ];

                $redirectParameters['message'] = array_key_exists(Cardlink_Checkout\ApiFields::Message, $responseData)
                    ? $responseData[Cardlink_Checkout\ApiFields::Message]
                    : '';

                $redirectUrl = Context::getContext()->link->getPageLink('order-confirmation', true, $id_lang, $redirectParameters, false, $id_shop);
            } else {
                $redirectParameters = [
                    'status' => $responseData[Cardlink_Checkout\ApiFields::Status],
                    'message' => array_key_exists(Cardlink_Checkout\ApiFields::Message, $responseData)
                        ? $responseData[Cardlink_Checkout\ApiFields::Message]
                        : '',
                    'key' => $customer->secure_key
                ];

                $redirectUrl = $this->context->link->getModuleLink($this->module->name, 'payment', $redirectParameters, true);
            }

            $this->context->smarty->assign([
                'action' => explode('?', $redirectUrl)[0],
                'form_data' => $redirectParameters,
                'css_url' => $this->module->getPathUri() . 'views/css/front-custom.css',
                'use_iframe' => $useIframe
            ]);

            /**
             *  Load form template to be displayed in the checkout step
             */
            $this->setTemplate('module:cardlink_checkout/views/templates/front/response_form.tpl');
        } else {
            if ($success) {
                $redirectParameters = [
                    'controller' => 'order-confirmation',
                    'id_shop' => $id_shop,
                    'id_cart' => (int) $cart->id,
                    'id_module' => (int) $this->module->id,
                    'id_order' => $id_order,
                    'key' => $customer->secure_key
                ];

                Tools::redirect('index.php?' . http_build_query($redirectParameters));
            } else {
                $redirectParameters = [
                    'status' => $responseData[Cardlink_Checkout\ApiFields::Status],
                    'message' => array_key_exists(Cardlink_Checkout\ApiFields::Message, $responseData)
                        ? $responseData[Cardlink_Checkout\ApiFields::Message]
                        : '',
                    'key' => $customer->secure_key
                ];

                $redirectUrl = $this->context->link->getModuleLink($this->module->name, 'payment', $redirectParameters, true);
                Tools::redirect($redirectUrl);
            }
            return;
        }
    }

}