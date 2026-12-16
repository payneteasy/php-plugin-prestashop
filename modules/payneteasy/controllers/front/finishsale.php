<?php

require_once __DIR__ . '/../../payment_aggregate.php';

use PaynetEasy\PaymentAggregate;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;
use PaynetEasy\PaynetEasyApi\Exception\PaynetException;
use PaynetEasy\PaynetEasyApi\Exception\ValidationException;

/**
 * Processes a response from the PaynetEasy server
 * to finish the payment process.
 */
class PayneteasyFinishsaleModuleFrontController extends ModuleFrontController
{
    public function __construct()
    {
        parent::__construct();

        $this->ssl = true;
        $this->display_column_left = false;
        $this->display_column_right = false;
    }

    /**
     * The gateway returns the customer with a cross-site POST, which carries no
     * SameSite=Lax shop cookie: the customer would lose the cart session and land
     * on the login page. Re-issue the request as a same-site GET (with the
     * gateway fields in the query) before the shop starts a new session.
     *
     * The gateway server callback has its own address and is processed at once.
     */
    public function init()
    {
        if (    !$this->isServerCallback()
            &&  isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST))
        {
            // Only the fields that are checked are kept: the other gateway fields (card and
            // customer data) are not needed. A value is short.
            $request = array_merge($_GET, $_POST);
            $query   = array();

            foreach (array('id_cart', 'token', 'status', 'orderid', 'paynet-order-id', 'client_orderid', 'merchant_order',
                           'merchant-order-id', 'control', 'merchant_control', 'amount', 'type',
                           'error_message', 'error-message', 'error_code', 'error-code') as $field)
            {
                if (isset($request[$field]) && is_scalar($request[$field]))
                {
                    // Printable ASCII only: the checked fields are such, and the text of an error
                    // is not cut in the middle of a character
                    $query[$field] = substr(preg_replace('/[^\x20-\x7E]+/', '', (string) $request[$field]), 0, 512);
                }
            }

            // Do not write the empty session cookie of this request over the customer's one
            if (isset($this->context->cookie) && method_exists($this->context->cookie, 'disallowWriting'))
            {
                $this->context->cookie->disallowWriting();
            }

            // The fields (with the signature and the payment token) are kept in the payment
            // row for a few minutes: the address of the GET carries only a random key, so they
            // do not go to the access logs of the web server. Only a request with the token
            // of a payment started by the shop is kept: an anonymous request writes nothing.
            $key    = $this->keepReturnFields($query);
            $target = $key !== '' ? array('r' => $key) : array();

            header('Location: ' . $this->context->link->getModuleLink('payneteasy', 'finishsale', $target, true), true, 303);
            exit;
        }

        // The customer return redirected above: take its fields back. They stay until they
        // expire, so a reload of the page works as well.
        $key = isset($_GET['r']) && is_string($_GET['r']) ? $_GET['r'] : '';
        if (preg_match('/^[0-9a-f]{32}$/', $key))
        {
            $data = $this->takeReturnFields($key);
            if (is_array($data))
            {
                $_GET = array_merge($_GET, $data);
            }
        }

        parent::init();
    }

    /**
     * Seconds the fields of a customer return are kept on the server.
     */
    const RETURN_TTL = 600;

    /**
     * Times the page of a payment that is not finished opens itself again, every
     * WAIT_SECONDS seconds; then the customer sees that the result is not known yet
     */
    const MAX_WAIT_PAGES = 12;

    const WAIT_SECONDS = 10;

    /**
     * Keeps the fields of a customer return in the row of its payment.
     *
     * @param       array       $query      Fields of the return.
     *
     * @return      string      Random key of the kept fields, empty if the fields were not kept.
     */
    protected function keepReturnFields(array $query)
    {
        $cart_id    = isset($query['id_cart']) ? $query['id_cart'] : '';
        // The same order of the fields as the library takes the payment id
        $paynet_id  = isset($query['orderid']) ? $query['orderid'] : (isset($query['paynet-order-id']) ? $query['paynet-order-id'] : '');
        $token      = isset($query['token']) ? $query['token'] : '';

        if (    !ctype_digit((string) $cart_id) || !ctype_digit((string) $paynet_id) || strlen($paynet_id) > 18
            ||  !preg_match('/^[0-9a-f]{64}$/', (string) $token))
        {
            return '';
        }

        Payneteasy::ensurePaymentColumns();

        $paynet_id = (int) $paynet_id;
        $cart_id   = (int) $cart_id;
        $where = '`id_paynet_payment` = ' . $paynet_id . ' AND `id_prestashop_cart` = ' . $cart_id;
        $row   = Db::getInstance()->getRow('
            SELECT `return_token`, `return_key`, `return_at` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE ' . $where, false);
        $saved = is_array($row) ? (string) $row['return_token'] : '';

        if ($saved === '' || !hash_equals($saved, $token))
        {
            return '';
        }

        // Fields that are kept longer than their time are cleared
        Db::getInstance()->execute('
            UPDATE `' . _DB_PREFIX_ . 'paynet_payments`
            SET `return_key` = NULL, `return_data` = NULL, `return_at` = NULL
            WHERE `return_at` < ' . (int) (time() - self::RETURN_TTL));

        // A sensible return failed from here on: say so in the log
        $json = json_encode($query);
        if (!is_string($json))
        {
            $this->logError('The fields of the customer return were not kept', null, null, null);
            return '';
        }

        // A second return of the same payment (double click, a repeated POST) keeps the key of
        // the first one: its address still works
        $key = (string) $row['return_key'];
        if (!preg_match('/^[0-9a-f]{32}$/', $key) || (int) $row['return_at'] <= time() - self::RETURN_TTL)
        {
            $key = bin2hex(random_bytes(16));
        }

        $ok = Db::getInstance()->update(
            'paynet_payments',
            array('return_key' => pSQL($key), 'return_data' => pSQL($json, true), 'return_at' => time()),
            $where
        );

        if (!$ok)
        {
            $this->logError('The fields of the customer return were not kept', null, null, null);
        }

        return $ok ? $key : '';
    }

    /**
     * Fields of a customer return kept by keepReturnFields().
     *
     * @param       string      $key        Random key of the kept fields.
     *
     * @return      array|null
     */
    protected function takeReturnFields($key)
    {
        Payneteasy::ensurePaymentColumns();

        $json = Db::getInstance()->getValue('
            SELECT `return_data` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `return_key` = \'' . pSQL($key) . '\' AND `return_at` > ' . (int) (time() - self::RETURN_TTL), false);
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * True if the request came to the address of the gateway server callback.
     *
     * @return      boolean
     */
    protected function isServerCallback()
    {
        return isset($_GET['callback']) && $_GET['callback'] === '1';
    }

    /**
     * Validates response from PaynetEasy server.
     *
     * Creates the order if the payment was successful
     * and redirect customer to result page with success message.
     *
     * If the payment is made with an error,
     * displays an error message.
     *
     * The order is created for a final payment result only. If the result
     * can not be validated or is not final, nothing is created or changed.
     */
    public function display()
    {
        $payment_aggregate = new PaymentAggregate($this->module);
        $is_callback = $this->isServerCallback();
        $id_cart = Tools::getValue('id_cart');
        $prestashop_cart = new Cart((is_string($id_cart) && ctype_digit($id_cart)) ? (int) $id_cart : 0);
        // Only the request fields: $_REQUEST may hold cookies too
        $paynet_response = new CallbackResponse(array_merge($_GET, $_POST));
        // A request with the signature of the gateway: a failure to process it now is
        // temporary and the result may still come
        $is_signed = $payment_aggregate->isSignedRequest($prestashop_cart, $paynet_response);

        // The return link carries the token of this payment: only the payment started by the shop can be finished
        try
        {
            $paynet_payment = $this->validatePaymentData($prestashop_cart, $paynet_response);
        }
        catch (Exception $ex)
        {
            $this->logError('Payment data not valid: ' . get_class($ex), null, null, $paynet_response);
            if ($is_callback)
            {
                // The payment table could not be read now: a signed notification comes again
                $db_failure = $ex instanceof PrestaShopDatabaseException || $ex instanceof PDOException;
                return $this->displayResult(true, false, null, $is_signed && $db_failure);
            }
            // Not a payment started by the shop for this cart: only the customer of the cart gets
            // the page (an old link of a payment that may be paid), and the merchant is told
            if (    !Validate::isLoadedObject($prestashop_cart)
                ||  (int) $prestashop_cart->id_customer !== (int) $this->context->customer->id)
            {
                Tools::redirect('index.php');
            }
            return $this->displayMessage(false, true, $prestashop_cart);
        }

        $error_message = null;

        try
        {
            // The server callback is sent for other operations too (reversal, chargeback): only
            // the sale is processed here, the others are answered OK so they are not repeated
            if ($is_callback && $paynet_response->getType() !== 'sale')
            {
                return $this->displayResult(true, true);
            }

            $payment_aggregate->finishSale(
                $prestashop_cart,
                $paynet_response,
                $paynet_payment['id_paynet_payment'],
                $paynet_payment['amount'],
                $is_callback,
                $paynet_payment['currency']
            );
        }
        catch (Exception $ex)
        {
            // The library throws the gateway error of a validated callback with the status "error".
            // Anything else (not validated data, not final status) leaves the cart as it is.
            if (    !($ex instanceof PaynetException)
                ||  $ex instanceof ValidationException
                ||  $paynet_response->getStatus() !== 'error')
            {
                $temporary = $is_signed && $payment_aggregate->isTemporaryFailure($ex);
                $this->logError('Payment is not confirmed: ' . get_class($ex) . ($temporary ? ', the result may still come' : ''),
                                $prestashop_cart, $paynet_payment, $paynet_response);
                if ($is_callback)
                {
                    // The gateway repeats the notification that the shop could not process now
                    return $this->displayResult(true, false, null, $temporary);
                }
                // The result may have come with the gateway notification already
                if ($temporary && ($prestashop_order_id = $this->getResultOrderId($prestashop_cart, $paynet_payment['id_paynet_payment'])))
                {
                    return $this->displayOrderResult($prestashop_cart, $prestashop_order_id);
                }
                // The payment may exist: the customer waits for the result, a new payment is not offered
                return $temporary ? $this->displayMessage(true, true, $prestashop_cart)
                                  : $this->displayMessage(false, $is_signed, $prestashop_cart);
            }

            $error_message = $ex->getMessage();
        }

        // The customer came back before the payment was finished: nothing is created yet.
        // The order of the cart is created by the gateway notification with the result.
        if (!$is_callback && $paynet_response->isProcessing())
        {
            $prestashop_order_id = $this->getResultOrderId($prestashop_cart, $paynet_payment['id_paynet_payment']);
            return $prestashop_order_id ? $this->displayOrderResult($prestashop_cart, $prestashop_order_id)
                                        : $this->displayMessage(true, true, $prestashop_cart);
        }

        // Here the payment result is validated and final: approved, declined, filtered or error
        if (!$this->lockCart($prestashop_cart))
        {
            $this->logError('Can not lock the cart', $prestashop_cart, $paynet_payment, $paynet_response);
            return $is_callback ? $this->displayResult(true, false, null, true) : $this->displayMessage(true, true, $prestashop_cart);
        }

        $prestashop_order_id = $this->getOrderIdByCart($prestashop_cart);

        if ($prestashop_order_id)
        {
            if ($paynet_response->isApproved())
            {
                $this->recordPaymentForExistingOrder($prestashop_order_id, $prestashop_cart, $paynet_response);
            }
        }
        elseif ($paynet_response->isApproved())
        {
            $this->createOrderWithSuccessPayment($prestashop_cart, $paynet_response);
            $prestashop_order_id = (int) $this->module->currentOrder;
        }
        else
        {
            $this->createOrderWithErrorPayment($prestashop_cart, $paynet_response, $error_message);
            $prestashop_order_id = (int) $this->module->currentOrder;
        }

        $this->unlockCart($prestashop_cart);

        if ($is_callback)
        {
            return $this->displayResult(true, true);
        }

        // The gateway has given the final result of this payment in this request
        return $this->displayOrderResult($prestashop_cart, $prestashop_order_id, !$paynet_response->isApproved());
    }

    /**
     * True if the order was created for a declined, filtered or failed payment: such an order
     * keeps the gateway status in its private message (createOrderWithErrorPayment()).
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     *
     * @return      boolean
     */
    protected function isDeclineOrder(Order $prestashop_order)
    {
        return (bool) Db::getInstance()->getValue('
            SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'message`
            WHERE `id_order` = ' . (int) $prestashop_order->id . " AND `private` = 1
              AND (`message` IN ('declined', 'filtered', 'error') OR `message` LIKE 'error: %')
        ", false);
    }

    /**
     * The order that shows the result of this payment: the order created by this payment, or
     * a paid order of the cart. An order created by another payment of the cart that failed
     * says nothing about this one.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     *
     * @return      int         Order id, 0 if the result of this payment is not known yet.
     */
    protected function getResultOrderId(Cart $prestashop_cart, $paynet_payment_id)
    {
        $own = (int) Db::getInstance()->getValue('
            SELECT `id_prestashop_order` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_paynet_payment` = ' . (int) $paynet_payment_id . '
              AND `id_prestashop_cart` = ' . (int) $prestashop_cart->id, false);
        if ($own > 0)
        {
            return $own;
        }

        $order_id = $this->getOrderIdByCart($prestashop_cart);
        if ($order_id)
        {
            $prestashop_order = new Order($order_id);
            if (    Validate::isLoadedObject($prestashop_order) && $prestashop_order->hasBeenPaid()
                &&  $prestashop_order->module === $this->module->name)
            {
                return $order_id;
            }
        }

        return 0;
    }

    /**
     * The page shows the state of the order: a repeated request changes nothing.
     *
     * @param       Cart        $prestashop_cart            Prestashop cart object.
     * @param       int         $prestashop_order_id        Prestashop order id.
     * @param       boolean     $gateway_declined           The gateway declined this payment in this request.
     */
    protected function displayOrderResult(Cart $prestashop_cart, $prestashop_order_id, $gateway_declined = false)
    {
        $prestashop_order = new Order((int) $prestashop_order_id);

        // An order that can not be read says nothing about the payment
        if (!Validate::isLoadedObject($prestashop_order))
        {
            return $this->displayMessage(false, true, $prestashop_cart);
        }

        if ((int) $prestashop_order->getCurrentState() === (int) Configuration::get('PS_OS_ERROR'))
        {
            // An approved payment for another amount or currency also makes an order in the error
            // state: only a decline of the gateway lets the customer pay again, and only when no
            // money was taken for the order
            $declined = $gateway_declined || $this->isDeclineOrder($prestashop_order);
            if (!$declined || (float) $prestashop_order->total_paid_real > 0)
            {
                return $this->displayMessage(false, true, $prestashop_cart);
            }

            return $this->displayError('The payment was declined. Please try again or choose another payment method.');
        }

        $this->successRedirect($prestashop_cart, $prestashop_order_id);
    }

    /**
     * Verifies the existence of the cart and payment.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     *
     * @return      array           Payment started by the shop for this cart (id_paynet_payment, amount, currency).
     *
     * @throws      Exception       Cart or payment does not exists.
     */
    protected function validatePaymentData(Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        if (!Validate::isLoadedObject($prestashop_cart))
        {
            throw new Exception('Can not found cart with given id.');
        }

        $paynet_payment_id = $paynet_response->getPaymentPaynetId();
        if (!is_string($paynet_payment_id) || !ctype_digit($paynet_payment_id) || strlen($paynet_payment_id) > 18)
        {
            throw new Exception('Can not found cart with given id.');
        }

        $paynet_payment_id = (int) $paynet_payment_id;
        $prestashop_cart_id = (int) $prestashop_cart->id;

        Payneteasy::ensurePaymentColumns();

        $saved_paynet_payment = Db::getInstance()->getRow("
            SELECT `id_paynet_payment`, `amount`, `currency`, `return_token` FROM `" . _DB_PREFIX_ . "paynet_payments`
            WHERE `id_paynet_payment` = {$paynet_payment_id} AND `id_prestashop_cart` = {$prestashop_cart_id}
        ", false);

        if (empty($saved_paynet_payment))
        {
            throw new Exception('Can not found cart with given id.');
        }

        // The token of this payment is compared in constant time
        $token       = Tools::getValue('token');
        $saved_token = (string) $saved_paynet_payment['return_token'];

        if (    !is_string($token)
            ||  !preg_match('/^[0-9a-f]{64}$/', $token)
            ||  $saved_token === ''
            ||  !hash_equals($saved_token, $token))
        {
            throw new Exception('Can not found cart with given id.');
        }

        return array(
            'id_paynet_payment' => $saved_paynet_payment['id_paynet_payment'],
            'amount'            => $saved_paynet_payment['amount'],
            'currency'          => $saved_paynet_payment['currency'],
        );
    }

    /**
     * Takes the lock of the cart: the customer return and the server callback
     * of one payment can come at the same time.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      boolean
     */
    protected function lockCart(Cart $prestashop_cart)
    {
        return (bool) Db::getInstance()->getValue(
            "SELECT GET_LOCK('" . $this->getCartLockName($prestashop_cart) . "', 20)",
            false
        );
    }

    /**
     * Releases the lock of the cart.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     */
    protected function unlockCart(Cart $prestashop_cart)
    {
        Db::getInstance()->getValue(
            "SELECT RELEASE_LOCK('" . $this->getCartLockName($prestashop_cart) . "')",
            false
        );
    }

    /**
     * Name of the database lock of the cart (locks are shared by all databases of the server).
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      string
     */
    protected function getCartLockName(Cart $prestashop_cart)
    {
        return 'pne_' . md5(_DB_NAME_ . '.' . _DB_PREFIX_ . 'cart.' . (int) $prestashop_cart->id);
    }

    /**
     * Id of the order created for the cart, read from the database without cache.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      int         Order id, 0 if the cart has no order.
     */
    protected function getOrderIdByCart(Cart $prestashop_cart)
    {
        return (int) Db::getInstance()->getValue('
            SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders`
            WHERE `id_cart` = ' . (int) $prestashop_cart->id . '
            ORDER BY `id_order`
        ', false);
    }

    /**
     * Records an approved payment that came after the order of the cart was created
     * with a payment error. An order in any other state is not changed.
     *
     * @param       int                     $prestashop_order_id    Prestashop order id.
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     */
    protected function recordPaymentForExistingOrder($prestashop_order_id, Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        $prestashop_order = new Order((int) $prestashop_order_id);
        $paynet_payment_id = (int) $paynet_response->getPaymentPaynetId();

        if (!Validate::isLoadedObject($prestashop_order))
        {
            return;
        }

        // The cart was ordered with another payment method: this approved payment is not
        // part of that order, the merchant is told to check and refund it
        if ($prestashop_order->module !== $this->module->name)
        {
            $this->reportExtraPayment($prestashop_order, $prestashop_cart, $paynet_payment_id);
            return;
        }

        // This payment is already recorded for the order; another recorded payment means
        // that this one is an extra payment
        $has_other_payment = false;
        foreach ($prestashop_order->getOrderPaymentCollection() as $order_payment)
        {
            if ((float) $order_payment->amount <= 0)
            {
                continue;
            }

            if ((string) $order_payment->transaction_id === (string) $paynet_payment_id)
            {
                return;
            }

            $has_other_payment = true;
        }

        if ($has_other_payment)
        {
            $this->reportExtraPayment($prestashop_order, $prestashop_cart, $paynet_payment_id);
            return;
        }

        // Another approved payment of the cart came after the order was created with its
        // payment: it is not added to the order, the merchant is told to check and refund it
        if ((int) $prestashop_order->getCurrentState() !== (int) Configuration::get('PS_OS_ERROR'))
        {
            $this->reportExtraPayment($prestashop_order, $prestashop_cart, $paynet_payment_id);
            return;
        }

        $paid_amount = $this->getPaidAmount($prestashop_cart, $paynet_response);

        if ($paid_amount <= 0 || !$prestashop_order->addOrderPayment($paid_amount, null, (string) $paynet_payment_id))
        {
            $this->logError("Approved payment was not recorded for order {$prestashop_order->id}", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return;
        }

        Db::getInstance()->update(
            'paynet_payments',
            array('id_prestashop_order' => (int) $prestashop_order->id),
            "`id_paynet_payment` = {$paynet_payment_id} AND `id_prestashop_cart` = " . (int) $prestashop_cart->id
        );

        // The order becomes paid only if the whole order amount was paid
        if (abs($paid_amount - (float) $prestashop_order->total_paid) < 0.005)
        {
            $prestashop_order->setCurrentState((int) Configuration::get('PS_OS_PAYMENT'));
        }
        else
        {
            $this->logError("Approved payment amount differs from the total of order {$prestashop_order->id}", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
        }
    }

    /**
     * Tells the merchant about an approved payment that is not part of the order:
     * an error in the log and a private message on the order (once per payment).
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     */
    protected function reportExtraPayment(Order $prestashop_order, Cart $prestashop_cart, $paynet_payment_id)
    {
        $text = 'PaynetEasy: one more approved payment ' . (int) $paynet_payment_id
              . ' for this order. It is not added to the order: check it in the PaynetEasy back office and refund it.';

        $known = (int) Db::getInstance()->getValue('
            SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'message`
            WHERE `id_order` = ' . (int) $prestashop_order->id . " AND `message` = '" . pSQL($text) . "'
        ", false);
        if ($known)
        {
            return;
        }

        $this->logError("Extra approved payment for order {$prestashop_order->id}", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));

        $message = new Message();
        $message->id_order = (int) $prestashop_order->id;
        $message->id_cart  = (int) $prestashop_cart->id;
        $message->message  = $text;
        $message->private  = 1;
        $message->add();
    }

    /**
     * Creates order for cart if payment processed with error.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     */
    protected function createOrderWithErrorPayment(Cart $prestashop_cart, CallbackResponse $paynet_response, $error_message = null)
    {
        $order_comment = $paynet_response->getStatus();

        if (!is_null($error_message))
        {
            $order_comment .= ": {$error_message}";
        }

        // A declined or failed payment never creates a paid order: the order is created
        // in the failure state with no paid amount
        $this->createOrder(
            $prestashop_cart,
            $paynet_response,
            Configuration::get('PS_OS_ERROR'),
            0,
            $order_comment
        );
    }

    /**
     * Creates order for cart and payment response if payment succesfully processed.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     */
    protected function createOrderWithSuccessPayment(Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        // The order is created with the amount sent to the gateway: if the cart was
        // changed after the payment was started, PrestaShop marks the order as a payment error.
        $this->createOrder(
            $prestashop_cart,
            $paynet_response,
            Configuration::get('PS_OS_PAYMENT'),
            $this->getPaidAmount($prestashop_cart, $paynet_response)
        );
    }

    /**
     * Amount sent to the gateway for this payment, 0 if the currency has changed.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     *
     * @return      float
     */
    protected function getPaidAmount(Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        Payneteasy::ensurePaymentColumns();

        $row = Db::getInstance()->getRow('
            SELECT `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_paynet_payment` = ' . (int) $paynet_response->getPaymentPaynetId() . '
              AND `id_prestashop_cart` = ' . (int) $prestashop_cart->id
        );

        $currency = Currency::getCurrencyInstance($prestashop_cart->id_currency)->iso_code;

        if (empty($row))
        {
            return 0;
        }

        // Payment started before the update: the amount was not saved
        if ($row['amount'] === null)
        {
            return (float) $prestashop_cart->getOrderTotal();
        }

        if (strcasecmp((string) $row['currency'], (string) $currency) !== 0)
        {
            return 0;
        }

        return (float) $row['amount'];
    }

    /**
     * Creates order for cart and payment response.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     * @param       int                     $order_status_id        Order status id.
     * @param       float                   $payment_amount         Payment amount.
     * @param       string                  $order_comment          Comment for order.
     */
    protected function createOrder(
        Cart $prestashop_cart,
        CallbackResponse $paynet_response,
        $order_status_id,
        $payment_amount,
        $order_comment = null)
    {
        $db = Db::getInstance();
        $paynet_payment_id = (int) $paynet_response->getPaymentPaynetId();
        $prestashop_cart_id = (int) $prestashop_cart->id;

        $this->module->validateOrder(
            $prestashop_cart_id,
            $order_status_id,
            $payment_amount,
            $this->module->name,
            $order_comment,
            array('transaction_id' => $paynet_payment_id),
            null,
            false,
            $prestashop_cart->secure_key
        );

        $db->update(
            'paynet_payments',
            array('id_prestashop_order' => $this->module->currentOrder),
            "`id_paynet_payment` = {$paynet_payment_id} AND `id_prestashop_cart` = {$prestashop_cart_id}"
        );
    }

    /**
     * Redirects customer to result page with success message.
     *
     * @param       Cart        $prestashop_cart            Prestashop cart object.
     * @param       int         $prestashop_order_id        Prestashop order id.
     */
    protected function successRedirect(Cart $prestashop_cart, $prestashop_order_id)
    {
        $redirect_url = $this->context->link->getPageLink('order-confirmation', true, null, array(
            'id_cart'   => $prestashop_cart->id,
            'id_module' => $this->module->id,
            'id_order'  => $prestashop_order_id,
            'key'       => $prestashop_cart->secure_key
        ));

        Tools::redirectLink($redirect_url);
    }

    /**
     * Writes a short reason to the shop log. Customer and card data are never logged:
     * only the reason, the cart and payment ids and the gateway status.
     *
     * @param       string                  $reason                 Short reason (no exception messages).
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       array                   $paynet_payment         Payment started by the shop.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     */
    protected function logError($reason, $prestashop_cart = null, $paynet_payment = null, $paynet_response = null)
    {
        $prefix = 'PaynetEasy';

        if ($this->isServerCallback())
        {
            $prefix .= ' callback';
        }

        if ($prestashop_cart && $prestashop_cart->id)
        {
            $prefix .= ', cart ' . (int) $prestashop_cart->id;
        }

        if (!empty($paynet_payment['id_paynet_payment']))
        {
            $prefix .= ', payment ' . (int) $paynet_payment['id_paynet_payment'];
        }

        if ($paynet_response)
        {
            $prefix .= ', status ' . preg_replace('/[^a-z_-]+/i', '', (string) $paynet_response->getStatus());
        }

        $message = preg_replace('/[^\x20-\x7E]+|[<>{}]/', ' ', (string) $reason);

        PrestaShopLogger::addLog($prefix . ': ' . Tools::substr($message, 0, 500), 3);
    }

    /**
     * Answers the gateway server or shows the error page to the customer.
     *
     * @param       boolean     $is_callback        True for the gateway server callback.
     * @param       boolean     $processed          True if the payment result was processed.
     * @param       string|null $message            Error message for the customer.
     * @param       boolean     $retry              The notification could not be processed now: the gateway sends it again.
     */
    protected function displayResult($is_callback, $processed, $message = null, $retry = false)
    {
        if (!$is_callback)
        {
            return $this->displayError($message !== null ? $message : 'The payment could not be started. Please try again later or choose another payment method.');
        }

        if (!$processed)
        {
            header($retry ? 'HTTP/1.1 503 Service Unavailable' : 'HTTP/1.1 400 Bad Request');
            if ($retry)
            {
                header('Retry-After: 60');
            }
        }

        header('Content-Type: text/plain; charset=utf-8');
        die($processed ? 'OK' : ($retry ? 'RETRY' : 'ERROR'));
    }

    /**
     * A simple page of a payment without a known result. While the payment may still finish,
     * the page opens itself again a few times; then it says that the result is not known yet.
     * A new payment is not offered.
     *
     * @param       boolean     $wait       The payment may still finish: the page opens itself again.
     * @param       boolean     $signed     The request has the signature of the gateway: the merchant is told.
     * @param       Cart|null   $prestashop_cart    The cart of the payment.
     */
    protected function displayMessage($wait, $signed = true, $prestashop_cart = null)
    {
        $shown = max(0, (int) Tools::getValue('pne_wait', 0));
        $key   = isset($_GET['r']) && is_string($_GET['r']) && preg_match('/^[0-9a-f]{32}$/', $_GET['r']) ? $_GET['r'] : '';

        // The page of a return opens itself again while its kept fields last
        if ($wait && ($key === '' || $shown >= self::MAX_WAIT_PAGES))
        {
            $wait = false;
        }

        if (!$wait && $signed)
        {
            $this->logError('The result of the payment is not known yet: check the payment in the PaynetEasy merchant interface',
                            $prestashop_cart, null, null);
        }

        $title = $this->module->l('Payment is being processed');
        $text  = $wait
            ? $this->module->l('The payment is being processed. This page will refresh automatically; please do not pay for the order again.')
            : $this->module->l('The result of the payment is not known yet. Please do not pay for the order again: the store will check the payment and contact you.');
        $refresh = $wait
            ? $this->context->link->getModuleLink('payneteasy', 'finishsale', array('r' => $key, 'pne_wait' => $shown + 1), true)
            : null;

        $html = function ($value)
        {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        die('<!DOCTYPE html><html><head><meta charset="utf-8">'
            . ($refresh !== null ? '<meta http-equiv="refresh" content="' . self::WAIT_SECONDS . ';url=' . $html($refresh) . '">' : '')
            . '<title>' . $html($title) . '</title></head><body>'
            . '<h1>' . $html($title) . '</h1><p>' . $html($text) . '</p>'
            . '<p><a href="' . $html($this->context->link->getPageLink('index', true)) . '">' . $html(Configuration::get('PS_SHOP_NAME')) . '</a></p>'
            . '</body></html>');
    }

    /**
     * Displays message about occured error.
     *
     * @param       string      $message        Error message.
     */
    protected function displayError($message = 'The payment could not be started. Please try again later or choose another payment method.')
    {
        $this->context->smarty->assign('error_message', $this->module->l($message));

		if ($this->context->customer->is_guest)
		{
			$this->context->smarty->assign(array(
				'id_order'           => $this->module->currentOrder,
				'reference_order'    => $this->module->currentOrderReference,
				'id_order_formatted' => sprintf('#%06d', $this->module->currentOrder),
				'email' => $this->context->customer->email
			));

			/* If guest we clear the cookie for security reason (only when the order was created) */
			if ($this->module->currentOrder)
			{
				$this->context->customer->mylogout();
			}
		}

        // PrestaShop 1.7+ has no templates of the 1.6 theme: the message is shown
        // by the shop itself on the order page
        if (version_compare(_PS_VERSION_, '1.7', '>=') && method_exists($this, 'redirectWithNotifications'))
        {
            $message = $this->context->smarty->getTemplateVars('error_message');
            $this->errors[] = is_string($message) && $message !== '' ? $message : $this->module->l('The payment could not be started. Please try again later or choose another payment method.');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
            return;
        }

        $this->setTemplate('payment_error.tpl');

        parent::display();
    }
}
