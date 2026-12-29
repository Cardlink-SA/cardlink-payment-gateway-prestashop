<?php
/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Upgrade to 1.3.5.
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Repair payment records that earlier versions stored with a conversion rate
 * of 0 (a back-office capture never set it). The Stats module divides by this
 * rate, so these rows turned into NULL and could empty the statistics.
 *
 * Only rows of this module's orders are touched, and only where the rate is 0:
 * a 0 rate is never valid, so the order's own rate is the right value.
 *
 * @param Module $module
 *
 * @return bool
 */
function upgrade_module_1_3_5($module)
{
    try {
        $sql = 'UPDATE `' . _DB_PREFIX_ . 'order_payment` op
                INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`reference` = op.`order_reference`
                SET op.`conversion_rate` = IF(o.`conversion_rate` > 0, o.`conversion_rate`, 1)
                WHERE op.`conversion_rate` = 0
                AND o.`module` = \'' . pSQL($module->name) . '\'';

        if (!Db::getInstance()->execute($sql)) {
            PrestaShopLogger::addLog(
                'Cardlink: could not repair payment records with a zero conversion rate: '
                . Db::getInstance()->getMsgError(),
                3
            );
        }
    } catch (Exception $e) {
        PrestaShopLogger::addLog(
            'Cardlink: could not repair payment records with a zero conversion rate: ' . $e->getMessage(),
            3
        );
    }

    // A failed repair must not block the upgrade: the code fix still applies
    // to new payments, and the rows can be repaired by hand.
    return true;
}
