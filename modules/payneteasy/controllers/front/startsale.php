<?php

require_once __DIR__ . '/../../payment_aggregate.php';

use PaynetEasy\PaymentAggregate;
use PaynetEasy\PaynetEasyApi\Transport\Response;

/**
 * Executes a request to the PaynetEasy server
 * to start the payment process.
 */
class PayneteasyStartsaleModuleFrontController extends ModuleFrontController
{
    /**
     * How long the form of a started payment is opened again instead of a new sale
     */
    const OPEN_FORM_SECONDS = 900;

    public function __construct()
    {
        parent::__construct();

        $this->ssl = true;
        $this->display_column_left = false;
        $this->display_column_right = false;
    }

    /**
     * Executes a request to the PaynetEasy server
     * to start the payment process.
     *
     * If the request is successful, redirects the
     * customer to the PaynetEasy payment form.
     *
     * If the request is made with an error,
     * displays an error message.
     */
    public function display()
    {
        // Any failure of the shop or of another module: the customer gets a fixed text,
        // the log gets the exception class
        try
        {
            return $this->startPayment();
        }
        catch (\Throwable $ex)
        {
            return $this->displayTechnicalError($ex);
        }
    }

    /**
     * Starts the payment of the checkout cart (see display()).
     */
    protected function startPayment()
    {
        // The payment is started only from the checkout of the shop: the request carries the
        // random start token of the visitor cookie. A link or a form of another site does not
        // know it and starts nothing.
        if (!$this->isStartRequest())
        {
            return $this->displayCustomerText($this->module->l('The payment could not be started. Please try again later or choose another payment method.'));
        }

        $payment_aggregate = new PaymentAggregate($this->module);
        $prestashop_cart = $this->context->cart;

        // The payment is started only for the checkout cart of the current customer
        if (!$this->isCartReadyForPayment($prestashop_cart))
        {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        // A repeated start (page reload, link prefetch, double click) opens the form of the
        // attempt started a moment ago instead of a new sale the customer could pay as well.
        // A final result of an attempt creates the order, and then the cart is not paid here again.
        $open_form = $this->getOpenPaymentForm($prestashop_cart);
        if ($open_form !== '')
        {
            Tools::redirectLink($open_form);
            return;
        }

        // A new form may replace an earlier form that is still processing (an abandoned form
        // would block the cart until the gateway expires it). An earlier attempt that is
        // approved, or whose status can not be read, may be paid: no new sale is started.
        $unsettled = $this->getUnsettledAttemptId($payment_aggregate, $prestashop_cart);
        if ($unsettled !== '')
        {
            PrestaShopLogger::addLog(
                'PaynetEasy: payment for cart ' . (int) $prestashop_cart->id . ' was not started: earlier payment '
                . $unsettled . ' may be paid, check it in the PaynetEasy merchant interface',
                3
            );
            return $this->displayCustomerText($this->module->l('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.'));
        }

        // Each payment has its own random token: the gateway links carry it instead of the cart secure key
        $return_token  = bin2hex(random_bytes(32));
        $return_params = array('id_cart' => $prestashop_cart->id, 'token' => $return_token);
        $return_url = $this->context->link
            ->getModuleLink('payneteasy', 'finishsale', $return_params, true);
        // The gateway server calls its own address: it is answered at once, without a redirect
        $callback_url = $this->context->link
            ->getModuleLink('payneteasy', 'finishsale', $return_params + array('callback' => 1), true);

        try
        {
            $paynet_response = $payment_aggregate->startSale($prestashop_cart, $return_url, $callback_url);
            $this->savePaynetPayment($paynet_response, $prestashop_cart, $return_token);
        }
        catch (\Throwable $ex)
        {
            // Nothing was paid: the cart is kept, so the customer can try again. Data of the
            // customer that did not pass the checks (e.g. no phone or postcode) is named.
            return $this->displayTechnicalError(
                $ex,
                $ex instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
                    ? $this->module->l('The payment could not be started. Please check the phone number, postcode and address in your billing address and try again, or try again later.')
                    : ''
            );
        }

        Tools::redirectLink($paynet_response->getRedirectUrl());
    }

    /**
     * True if the request carries the start token of the visitor cookie, as a posted field or
     * in the address (the payment option of the checkout and the confirmation page of the
     * module send both). A GET with the token is accepted too: some themes and one-page
     * checkouts open the address of the option instead of posting its form.
     *
     * @return      boolean
     */
    protected function isStartRequest()
    {
        $expected = PaynetEasy::readStartToken($this->context);
        if ($expected === '')
        {
            return false;
        }

        foreach (array($_POST, $_GET) as $fields)
        {
            if (isset($fields['token']) && is_string($fields['token']) && hash_equals($expected, $fields['token']))
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks that the cart belongs to the current customer, can be ordered
     * and that this payment module is available.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      boolean
     */
    protected function isCartReadyForPayment($prestashop_cart)
    {
        if (    !Validate::isLoadedObject($prestashop_cart)
            ||  !$prestashop_cart->id_customer
            ||  !$prestashop_cart->id_address_delivery
            ||  !$prestashop_cart->id_address_invoice
            ||  !Validate::isLoadedObject($this->context->customer)
            ||  (int) $prestashop_cart->id_customer !== (int) $this->context->customer->id
            ||  !$prestashop_cart->nbProducts()
            ||  $prestashop_cart->orderExists())
        {
            return false;
        }

        if (!$this->module->active || !Module::isEnabled($this->module->name))
        {
            return false;
        }

        // PrestaShop 1.7+ lists the payment modules by the hook paymentOptions: the module is
        // available when the shop lists it for this cart (country, currency, customer group).
        // A shop that has not registered the hook yet (module not upgraded) keeps the old behaviour.
        if (version_compare(_PS_VERSION_, '1.7', '>='))
        {
            if (!method_exists('Hook', 'isModuleRegisteredOnHook') || !Hook::isModuleRegisteredOnHook($this->module, 'paymentOptions', (int) $this->context->shop->id))
            {
                return true;
            }

            foreach ((array) Hook::getHookModuleExecList('paymentOptions') as $listed)
            {
                if (isset($listed['module']) && $listed['module'] == $this->module->name)
                {
                    return true;
                }
            }

            return false;
        }

        // Country, currency and customer group restrictions of the module
        foreach (Module::getPaymentModules() as $payment_module)
        {
            if ($payment_module['name'] == $this->module->name)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The payment form of the latest attempt of the cart, if it was started less than
     * OPEN_FORM_SECONDS ago for the current amount and currency of the cart.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      string      Form URL or an empty string.
     */
    protected function getOpenPaymentForm(Cart $prestashop_cart)
    {
        Payneteasy::ensurePaymentColumns();

        $row = Db::getInstance()->getRow('
            SELECT `redirect_url`, `created`, `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_prestashop_cart` = ' . (int) $prestashop_cart->id . '
            ORDER BY `id_paynet_payment` DESC
        ', false);

        $url = is_array($row) ? (string) $row['redirect_url'] : '';
        if ($url === '' || strpos($url, 'https://') !== 0 || time() - (int) $row['created'] > self::OPEN_FORM_SECONDS)
        {
            return '';
        }

        // Only a form for the current cart: after the cart has changed, the old form
        // would charge the old amount and the order could not be paid by it
        $total    = number_format((float) $prestashop_cart->getOrderTotal(), 2, '.', '');
        $currency = (string) Currency::getCurrencyInstance($prestashop_cart->id_currency)->iso_code;
        if ((string) $row['amount'] !== $total || strtoupper((string) $row['currency']) !== strtoupper($currency))
        {
            return '';
        }

        return $url;
    }

    /**
     * The first earlier attempt of the cart that may be paid: the gateway reports it as approved,
     * or its status can not be read. Attempts that are processing or declined do not count.
     *
     * @param       PaymentAggregate    $payment_aggregate      Payment aggregate.
     * @param       Cart                $prestashop_cart        Prestashop cart object.
     *
     * @return      string      Gateway payment id or an empty string.
     */
    protected function getUnsettledAttemptId(PaymentAggregate $payment_aggregate, Cart $prestashop_cart)
    {
        PaynetEasy::ensurePaymentColumns();

        $rows = Db::getInstance()->executeS('
            SELECT `id_paynet_payment`, `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_prestashop_cart` = ' . (int) $prestashop_cart->id . '
            ORDER BY `id_paynet_payment` DESC
        ', true, false);

        // The attempts of the cart can not be read: one of them may be paid
        if (!is_array($rows))
        {
            return 'of the cart';
        }

        foreach ($rows as $row)
        {
            $paynet_payment_id = (string) $row['id_paynet_payment'];

            $status = $payment_aggregate->getAttemptStatus(
                $prestashop_cart,
                $paynet_payment_id,
                $row['amount'],
                (string) $row['currency']
            );

            if ($status !== PaymentAggregate::ATTEMPT_PROCESSING && $status !== PaymentAggregate::ATTEMPT_DECLINED)
            {
                return $paynet_payment_id;
            }
        }

        return '';
    }

    /**
     * Saves information about PaynetEasy payment to database.
     *
     * @param       Response        $paynet_response        Response from PaynetEasy server.
     * @param       Cart            $prestashop_cart        Prestashop cart object.
     * @param       string          $return_token           Random token of this payment, checked on return.
     */
    protected function savePaynetPayment(Response $paynet_response, Cart $prestashop_cart, $return_token)
    {
        Payneteasy::ensurePaymentColumns();

        // The amount and currency sent to the gateway: the order is created with them
        $saved = Db::getInstance()->insert('paynet_payments', array(
            'id_paynet_payment'  => (int) $paynet_response->getPaymentPaynetId(),
            'id_prestashop_cart' => (int) $prestashop_cart->id,
            'amount'             => number_format((float) $prestashop_cart->getOrderTotal(), 2, '.', ''),
            'currency'           => pSQL(Currency::getCurrencyInstance($prestashop_cart->id_currency)->iso_code),
            'return_token'       => pSQL($return_token),
            'redirect_url'       => pSQL(substr((string) $paynet_response->getRedirectUrl(), 0, 1024)),
            'created'            => time(),
        ));

        // A payment the shop can not find again could not be finished: the customer is not sent to pay it
        if (!$saved)
        {
            throw new Exception('The payment of the cart was not saved');
        }
    }

    /**
     * Displays message about occured technical error.
     *
     * @param       \Throwable      $ex             Error cause.
     * @param       string          $customer_text  Text for the customer, empty for the general one.
     */
    protected function displayTechnicalError(\Throwable $ex, $customer_text = '')
    {
        $customer_text = $customer_text !== '' ? $customer_text : $this->module->l('The payment could not be started. Please try again later or choose another payment method.');

        PrestaShopLogger::addLog(
            // Only the exception class and code are logged: exception messages can contain customer data
            'PaynetEasy: payment for cart ' . (int) $this->context->cart->id . ' was not started: ' . get_class($ex)
            . ' (code ' . preg_replace('/[^0-9A-Za-z]+/', '', (string) $ex->getCode()) . ')',
            3
        );

        return $this->displayCustomerText($customer_text);
    }

    /**
     * Shows a fixed text to the customer. The cart and the customer session are kept.
     *
     * @param       string      $customer_text      Text for the customer.
     */
    protected function displayCustomerText($customer_text)
    {
        $this->context->smarty->assign('error_message', $customer_text);

		// No order was created: the customer session and the cart are kept
		if ($this->context->customer->is_guest)
		{
			$this->context->smarty->assign(array(
				'reference_order'   => '',
				'email'             => $this->context->customer->email
			));
		}

        // PrestaShop 1.7+ has no templates of the 1.6 theme: the message is shown
        // by the shop itself on the order page
        if (version_compare(_PS_VERSION_, '1.7', '>=') && method_exists($this, 'redirectWithNotifications'))
        {
            $message = $this->context->smarty->getTemplateVars('error_message');
            $this->errors[] = is_string($message) && $message !== '' ? $message : $customer_text;
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
            return;
        }

        $this->setTemplate('payment_error.tpl');

        parent::display();
    }

}

