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

/**
 * 1.2.0: refunds. Creates the table of refunds and registers the hook that
 * listens to the credit slips of PrestaShop in shops that already had the
 * module installed.
 *
 * @param Zru $module
 * @return bool
 */
function upgrade_module_1_2_0($module)
{
    if (Configuration::get('ZRU_REFUND') === false) {
        Configuration::updateValue('ZRU_REFUND', 'active');
    }

    return $module->installRefundTable()
        && (bool) $module->registerHook('actionOrderSlipAdd');
}
