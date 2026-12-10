<?php

if (!defined('_PS_VERSION_'))
{
    exit;
}

/**
 * Version 1.1.9: the columns of the payment table that the module adds on demand
 * are added at once.
 *
 * @param       PaynetEasy      $module     The module
 *
 * @return      boolean
 */
function upgrade_module_1_1_9($module)
{
    PaynetEasy::ensurePaymentColumns();

    return true;
}
