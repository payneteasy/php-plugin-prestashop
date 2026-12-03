<?php

if (!defined('_PS_VERSION_'))
{
    exit;
}

/**
 * Version 1.1.8: the payment option of the checkout of PrestaShop 1.7+.
 *
 * @param       PaynetEasy      $module     The module
 *
 * @return      boolean
 */
function upgrade_module_1_1_8($module)
{
    if (version_compare(_PS_VERSION_, '1.7', '<'))
    {
        return true;
    }

    return (bool) $module->registerHook('paymentOptions');
}
