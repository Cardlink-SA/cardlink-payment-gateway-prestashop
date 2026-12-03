<?php

use PrestaShop\PrestaShop\Adapter\ServiceLocator;

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Payment Redirection Controller
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

class Cardlink_CheckoutCronModuleFrontController extends ModuleFrontController
{
    /** @var bool If set to true, will be redirected to authentication page */
    public $auth = false;

    public function initContent()
    {
        $this->ajax = 1;

        // This endpoint is unauthenticated and changes order state, so require an
        // unguessable token before doing anything. Tools::encrypt() salts with the
        // shop's secret key (_COOKIE_KEY_), so the token is stable per shop and
        // cannot be guessed; compare it in constant time. Invoke the cron as:
        //   .../cron.php?token=<Tools::encrypt('cardlink_checkout/cron')>
        $expectedToken = Tools::encrypt('cardlink_checkout/cron');
        $providedToken = (string) Tools::getValue('token', '');

        if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            PrestaShopLogger::addLog('Cardlink: cron invoked with an invalid or missing token', 2);
            header('HTTP/1.1 403 Forbidden');
            header('Content-Type: text/plain; charset=utf-8');
            die('Forbidden');
        }

        $orders_canceled = 0;

        $waitingState = (int) Configuration::get('PS_CHECKOUT_STATE_WAITING_CREDIT_CARD_PAYMENT');
        $canceledState = (int) Configuration::get('PS_OS_CANCELED');

        // Bail out safely when either state is not configured. The previous code
        // fed an empty state id straight into a findBy(), which built invalid SQL
        // ("WHERE current_state =  AND ...") and fatally errored on every run.
        if ($waitingState <= 0 || $canceledState <= 0) {
            $this->ajaxRender($orders_canceled);
            return;
        }

        // Select this module's orders still awaiting payment after one hour. The
        // query is fully parameterised (int state, pSQL'd module name and cutoff).
        $cutoff = date('Y-m-d H:i:s', time() - 3600);
        $rows = Db::getInstance()->executeS(
            'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders`
             WHERE `current_state` = ' . $waitingState . '
             AND `module` = \'' . pSQL(Cardlink_Checkout\Constants::MODULE_NAME) . '\'
             AND `date_add` < \'' . pSQL($cutoff) . '\''
        );

        foreach ((array) $rows as $row) {
            // Move each one to the canceled state through OrderHistory (the previous
            // call to a non-existent PaymentHelper::markCanceledPayment() fatally
            // errored, so this sweep never actually cancelled anything).
            $orderObject = new Order((int) $row['id_order']);

            if (Validate::isLoadedObject($orderObject)
                && (int) $orderObject->current_state !== $canceledState) {
                $history = new OrderHistory();
                $history->id_order = (int) $orderObject->id;
                $history->changeIdOrderState($canceledState, (int) $orderObject->id);
                $history->save();
                $orders_canceled++;
            }
        }

        $this->ajaxRender($orders_canceled);
    }
}
