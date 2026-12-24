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
        // A notification with neither the signature of the gateway nor the token of a payment
        // started by the shop gets the same answer for any cart, before the shop starts a visitor
        // session: nothing is locked, written or asked from the gateway
        if ($this->isServerCallback() && !$this->isGatewayOrPaymentRequest())
        {
            $this->debugLog('A notification without the gateway signature and the payment token was refused');
            $this->displayResult(true, false);
        }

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
            try
            {
                $key = $this->keepReturnFields($query);
            }
            catch (\Throwable $ex)
            {
                // The customer still gets the page: without the fields it says that the result is not known
                $this->logError('The fields of the customer return were not kept: ' . $this->describeException($ex), null, null, null);
                $key = '';
            }

            $target = $key !== '' ? array('r' => $key) : array();

            header('Location: ' . $this->context->link->getModuleLink('payneteasy', 'finishsale', $target, true), true, 303);
            exit;
        }

        // The customer return redirected above: take its fields back. They stay until they
        // expire, so a reload of the page works as well.
        $key = isset($_GET['r']) && is_string($_GET['r']) ? $_GET['r'] : '';
        if (preg_match('/^[0-9a-f]{32}$/', $key))
        {
            try
            {
                $data = $this->takeReturnFields($key);
            }
            catch (\Throwable $ex)
            {
                $this->logError('The fields of the customer return were not read: ' . $this->describeException($ex), null, null, null);
                $data = null;
            }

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
     * Seconds of the window in which one request of the customer of a payment, or one copy of
     * the same signed request, is processed (see claimWindow())
     */
    const WINDOW_SECONDS = 3;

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
     * True if the request has the signature of the gateway for its cart, or the token of a
     * payment started by the shop for the cart. Only such a request is processed further.
     *
     * @return      boolean
     */
    protected function isGatewayOrPaymentRequest()
    {
        try
        {
            $id_cart         = Tools::getValue('id_cart');
            $prestashop_cart = new Cart((is_string($id_cart) && ctype_digit($id_cart)) ? (int) $id_cart : 0);
            $paynet_response = new CallbackResponse(array_merge($_GET, $_POST));

            if ((new PaymentAggregate($this->module))->isSignedRequest($prestashop_cart, $paynet_response))
            {
                return true;
            }
        }
        catch (\Throwable $ex)
        {
            // A failure of the shop: the request is processed and answered as before (a signed
            // notification is asked again)
            return true;
        }

        try
        {
            $this->validatePaymentData($prestashop_cart, $paynet_response);

            return true;
        }
        catch (\Throwable $ex)
        {
            return false;
        }
    }

    /**
     * Key of the window of the request (see claimWindow()), empty for none.
     *
     * A signed notification and a signed customer return each have a window by their signature:
     * one copy of the same request in a few seconds. Another request of the customer of the
     * payment has the window of the cart. A notification without the signature makes no
     * gateway request and has no window.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     * @param       boolean                 $is_callback            True for the gateway server callback.
     * @param       boolean                 $is_signed              The request has the gateway signature.
     *
     * @return      string
     */
    protected function getWindowKey(Cart $prestashop_cart, CallbackResponse $paynet_response, $is_callback, $is_signed)
    {
        if ($is_signed)
        {
            $control = strtolower((string) $paynet_response->getControlCode());

            return ($is_callback ? 'cb.' : 'ret.') . (int) $prestashop_cart->id . '.' . substr(sha1($control), 0, 20);
        }

        return $is_callback ? '' : 'cart.' . (int) $prestashop_cart->id;
    }

    /**
     * Takes the window of the key: true if no request took it in the last WINDOW_SECONDS
     * seconds. The time is kept in a small file in the cache folder of the shop (nothing is
     * written to the database). If the file can not be used, the request is not limited.
     *
     * @param       string      $key        Window key, empty for no window.
     *
     * @return      boolean
     */
    protected function claimWindow($key)
    {
        if ($key === '')
        {
            return true;
        }

        try
        {
            $dir = rtrim(defined('_PS_CACHE_DIR_') ? _PS_CACHE_DIR_ : sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'payneteasy_windows';

            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir))
            {
                return true;
            }

            // The name has no data of the request: a hash of the shop and the key
            $file   = $dir . DIRECTORY_SEPARATOR . 'w_' . sha1(_DB_NAME_ . '.' . _DB_PREFIX_ . '.' . $key) . '.lock';
            $handle = fopen($file, 'c+');
            if ($handle === false)
            {
                return true;
            }
        }
        catch (\Throwable $ex)
        {
            return true;
        }

        try
        {
            // The window is read and written by one request at a time; a request that finds it
            // being taken does not wait. A file system without locks does not limit anything.
            $would_block = 0;
            if (!flock($handle, LOCK_EX | LOCK_NB, $would_block))
            {
                return !$would_block;
            }

            $now  = microtime(true);
            $last = trim((string) stream_get_contents($handle));

            // A time a little ahead (rounding, another server clock) is inside the window too
            if (is_numeric($last) && abs($now - (float) $last) < self::WINDOW_SECONDS)
            {
                return false;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, sprintf('%.6F', $now));
            fflush($handle);

            // Old windows are removed now and then
            if (mt_rand(1, 50) === 1)
            {
                foreach ((array) glob($dir . DIRECTORY_SEPARATOR . 'w_*.lock') as $old)
                {
                    if (is_string($old) && $old !== $file && is_file($old) && filemtime($old) < time() - 60)
                    {
                        unlink($old);
                    }
                }
            }

            return true;
        }
        catch (\Throwable $ex)
        {
            return true;
        }
        finally
        {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Writes a short reason to the PHP error log when the debug mode of the shop is on. Used
     * for requests of anybody else than the gateway and the customer: they write nothing to
     * the database.
     *
     * @param       string      $reason     Short reason (no request data).
     */
    protected function debugLog($reason)
    {
        if (defined('_PS_MODE_DEV_') && _PS_MODE_DEV_)
        {
            error_log('PaynetEasy: ' . preg_replace('/[^\x20-\x7E]+/', ' ', (string) $reason));
        }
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
        try
        {
            return $this->processResult();
        }
        catch (\Throwable $ex)
        {
            // A failure of the shop or of another module: the gateway sends the notification
            // again, the customer gets the fixed text and does not pay again
            $this->logError('The payment result was not processed: ' . $this->describeException($ex), null,
                            array('id_paynet_payment' => $this->current_payment_id), null);

            return $this->isServerCallback() ? $this->displayResult(true, false, null, true)
                                             : $this->displayMessage(false, true, null);
        }
    }

    /**
     * Gateway payment id of the request being processed (for the log).
     *
     * @var int
     */
    protected $current_payment_id = 0;

    /**
     * Processes the payment result (see display()).
     */
    protected function processResult()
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
        catch (\Throwable $ex)
        {
            // Anybody else than the gateway and the customer of the cart writes nothing: the
            // log of the shop gets only signed requests and requests of the customer
            $is_cart_customer = Validate::isLoadedObject($prestashop_cart)
                             && (int) $this->context->customer->id > 0
                             && (int) $prestashop_cart->id_customer === (int) $this->context->customer->id;

            // A signed request is logged once in its window: a replayed copy does not fill the log
            if (    ($is_signed && $this->claimWindow($this->getWindowKey($prestashop_cart, $paynet_response, $is_callback, true)))
                ||  (!$is_signed && !$is_callback && $is_cart_customer))
            {
                $this->logError('Payment data not valid: ' . get_class($ex), null, null, $paynet_response);
            }
            elseif ($is_signed)
            {
                $this->debugLog('A repeated signed request with an invalid payment token was not logged again');
            }
            else
            {
                $this->debugLog('A request without the gateway signature and the payment token was refused');
            }

            if ($is_callback)
            {
                // The payment table could not be read now (or the shop failed): a signed
                // notification comes again
                $db_failure = $ex instanceof PrestaShopDatabaseException || $ex instanceof PDOException
                           || $ex instanceof mysqli_sql_exception || !$ex instanceof Exception;
                return $this->displayResult(true, false, null, $is_signed && $db_failure);
            }
            // Not a payment started by the shop for this cart: only the customer of the cart gets
            // the page (an old link of a payment that may be paid), and the merchant is told.
            // Anybody else gets the home page for any cart.
            if (!$is_cart_customer)
            {
                Tools::redirect('index.php');
            }
            return $this->displayMessage(false, true, $prestashop_cart);
        }

        $error_message = null;
        $this->current_payment_id = (int) $paynet_payment['id_paynet_payment'];

        // Not more than one gateway request in a few seconds: for the customer of the payment
        // (the waiting page is shown meanwhile), and for the same signed request (a repeated
        // notification is answered "send it again"). A signed customer return has its own
        // window by its signature, so the real return of the customer is always processed.
        if (!$this->claimWindow($this->getWindowKey($prestashop_cart, $paynet_response, $is_callback, $is_signed)))
        {
            if ($is_callback)
            {
                // The same notification is being processed: the gateway may send it again soon
                return $this->displayResult(true, false, null, true, self::WINDOW_SECONDS);
            }

            // No lock and no gateway request: the order of the payment, if the result is known
            // already, or the waiting page that opens itself again after the window. The request
            // that took the window tells the merchant if the result stays unknown. A request
            // without the key of kept fields opens its own address again after the window.
            $prestashop_order_id = $this->getResultOrderId($prestashop_cart, $paynet_payment['id_paynet_payment']);
            return $prestashop_order_id ? $this->displayOrderResult($prestashop_cart, $prestashop_order_id)
                                        : $this->displayMessage(true, false, $prestashop_cart, true);
        }

        try
        {
            // The server callback is sent for other operations too (reversal, chargeback): only
            // the sale is processed here, the others never change the order and are answered OK
            // so they are not repeated; an approved one is noted for the merchant
            if ($is_callback && $paynet_response->getType() !== 'sale')
            {
                return $this->noteOtherOperation($prestashop_cart, $paynet_response, $is_signed);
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
        catch (\Throwable $ex)
        {
            // The library throws the gateway error of a validated callback with the status "error".
            // Anything else (not validated data, not final status) leaves the cart as it is.
            // The gateway confirmed an approval for another amount, currency or transaction type:
            // the result is final, the order is not changed and the merchant is told
            if ($is_signed && $payment_aggregate->isConfirmationMismatch($ex))
            {
                return $this->processConfirmationMismatch($prestashop_cart, $paynet_payment, $paynet_response, $is_callback,
                                                          $payment_aggregate->getConfirmationMismatchFields($ex));
            }

            if (    !($ex instanceof PaynetException)
                ||  $ex instanceof ValidationException
                ||  $paynet_response->getStatus() !== 'error')
            {
                $temporary = $is_signed && $payment_aggregate->isTemporaryFailure($ex);

                // A notification without the signature (a forged one with the payment token) has no
                // window of its own: it is logged once in the window of the cart, the answer stays 400
                if ($is_callback && !$is_signed && !$this->claimWindow('cart.' . (int) $prestashop_cart->id))
                {
                    $this->debugLog('A repeated notification without the gateway signature was not logged again');
                }
                else
                {
                    $this->logError('Payment is not confirmed: ' . get_class($ex) . ($temporary ? ', the result may still come' : ''),
                                    $prestashop_cart, $paynet_payment, $paynet_response);
                }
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

        $prestashop_order_id = 0;
        $left_open           = false;

        // The order is created or updated under the lock; the lock is released whatever happens
        try
        {
            $prestashop_order_id = $this->getOrderIdByCart($prestashop_cart);

            if ($prestashop_order_id)
            {
                // A decline of another attempt does not change the order of the cart
                $recorded = !$paynet_response->isApproved()
                         || $this->recordPaymentForExistingOrder($prestashop_order_id, $prestashop_cart, $paynet_response);
            }
            elseif ($paynet_response->isApproved())
            {
                $recorded = $this->createOrderWithSuccessPayment($prestashop_cart, $paynet_response);
                $prestashop_order_id = (int) $this->module->currentOrder;
            }
            else
            {
                // The order fails only when every attempt of the cart is a confirmed decline:
                // while another attempt is open (or can not be checked) no order is created
                $others_declined = $this->otherAttemptsDeclined($payment_aggregate, $prestashop_cart, (int) $paynet_payment['id_paynet_payment']);

                if ($others_declined === null)
                {
                    $recorded = false;
                }
                elseif (!$others_declined)
                {
                    $this->logError('Payment is declined, another payment of the cart is not finished: no order is created',
                                    $prestashop_cart, $paynet_payment, $paynet_response);
                    $recorded    = true;
                    $left_open   = true;
                }
                else
                {
                    $recorded = $this->createOrderWithErrorPayment($prestashop_cart, $paynet_response, $error_message);
                    $prestashop_order_id = (int) $this->module->currentOrder;
                }
            }
        }
        catch (\Throwable $ex)
        {
            $this->logError('The order was not created or updated: ' . $this->describeException($ex),
                            $prestashop_cart, $paynet_payment, $paynet_response);
            $recorded = false;
        }
        finally
        {
            $this->unlockCart($prestashop_cart);
        }

        // The final result was not recorded: the gateway sends the notification (validated by
        // its signature above) again, the customer does not pay again
        if (!$recorded)
        {
            return $is_callback ? $this->displayResult(true, false, null, true)
                                : $this->displayMessage(false, true, $prestashop_cart);
        }

        if ($is_callback)
        {
            return $this->displayResult(true, true);
        }

        // This attempt is declined and the cart has no order: the customer may pay again
        // (a new form is started only when no earlier attempt may be paid, see startsale)
        if ($left_open)
        {
            return $this->displayError('The payment was declined. Please try again or choose another payment method.');
        }

        // The gateway has given the final result of this payment in this request
        return $this->displayOrderResult($prestashop_cart, $prestashop_order_id, !$paynet_response->isApproved(),
                                         $paynet_response->isApproved());
    }

    /**
     * Exception class and code for the log: exception messages can contain customer data.
     *
     * @param       \Throwable      $ex
     *
     * @return      string
     */
    protected function describeException(\Throwable $ex)
    {
        return get_class($ex) . ' (code ' . preg_replace('/[^0-9A-Za-z]+/', '', (string) $ex->getCode()) . ')';
    }

    /**
     * Notes an approved operation other than the sale (reversal, chargeback, cancel, void) of an
     * attempt of a cart that has an order: the order is not changed, the merchant gets one
     * private message per payment, operation and status. Answers the gateway.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy notification.
     * @param       boolean                 $is_signed              The notification has the gateway signature.
     */
    protected function noteOtherOperation(Cart $prestashop_cart, CallbackResponse $paynet_response, $is_signed)
    {
        // An unsigned or not approved notification changes nothing and is not repeated
        if (!$is_signed || !$paynet_response->isApproved())
        {
            return $this->displayResult(true, true);
        }

        $prestashop_order_id = $this->getOrderIdByCart($prestashop_cart);
        if (!$prestashop_order_id)
        {
            return $this->displayResult(true, true);
        }

        $prestashop_order = new Order($prestashop_order_id);
        if (!Validate::isLoadedObject($prestashop_order))
        {
            $this->logError("Order {$prestashop_order_id} of the cart could not be read", $prestashop_cart,
                            array('id_paynet_payment' => $this->current_payment_id), $paynet_response);
            return $this->displayResult(true, false, null, true);
        }

        $type   = substr(preg_replace('/[^a-z_-]+/', '', strtolower((string) $paynet_response->getType())), 0, 32);
        $prefix = 'PaynetEasy: approved ' . ($type !== '' ? $type : 'operation') . ' of payment ' . (int) $this->current_payment_id . '.';
        $text   = $prefix . ' The order is not changed: check the payment in the PaynetEasy back office and update the order.';

        $noted = $this->addMerchantNote($prestashop_order, $prestashop_cart, $this->current_payment_id, $prefix, $text,
                                        "Approved {$type} for order {$prestashop_order->id}");

        return $noted ? $this->displayResult(true, true) : $this->displayResult(true, false, null, true);
    }

    /**
     * The gateway confirmed the approval of the attempt for another amount, currency or
     * transaction type: the order is not changed, the merchant is told on the order of the
     * cart (when there is one). The notification is processed; the customer does not pay again.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       array                   $paynet_payment         Payment started by the shop.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     * @param       boolean                 $is_callback            True for the gateway server callback.
     * @param       array                   $fields                 Fields that differ (amount, currency, transaction-type).
     */
    protected function processConfirmationMismatch(Cart $prestashop_cart, array $paynet_payment, CallbackResponse $paynet_response, $is_callback, array $fields)
    {
        $this->logError('Approved payment differs from the attempt (' . implode(', ', $fields) . '): the merchant checks it',
                        $prestashop_cart, $paynet_payment, $paynet_response);

        // Only another amount or currency is a money mismatch. Another transaction type alone
        // is the status of a later operation (a refund of the paid order): the notification
        // of that operation writes its own note.
        $money_mismatch    = in_array('amount', $fields, true) || in_array('currency', $fields, true);
        $paynet_payment_id = (int) $paynet_payment['id_paynet_payment'];
        $recorded_order_id = 0;

        if (!$this->lockCart($prestashop_cart))
        {
            $this->logError('Can not lock the cart', $prestashop_cart, $paynet_payment, $paynet_response);
            return $is_callback ? $this->displayResult(true, false, null, true) : $this->displayMessage(false, true, $prestashop_cart);
        }

        try
        {
            $noted               = true;
            $prestashop_order_id = $this->getOrderIdByCart($prestashop_cart);

            if ($prestashop_order_id)
            {
                $prestashop_order = new Order($prestashop_order_id);
                $noted = Validate::isLoadedObject($prestashop_order);

                // The order records this payment: it was paid by it (and may be refunded since),
                // a repeated result is not a mismatch
                if ($noted && $this->hasOrderPayment($prestashop_order, $paynet_payment_id))
                {
                    $recorded_order_id = (int) $prestashop_order->id;
                }
                elseif ($noted && $money_mismatch)
                {
                    $noted = $this->reportAmountMismatch($prestashop_order, $prestashop_cart, $paynet_payment_id);
                }
            }
        }
        catch (\Throwable $ex)
        {
            $this->logError('The merchant was not told: ' . $this->describeException($ex), $prestashop_cart, $paynet_payment, $paynet_response);
            $noted = false;
        }
        finally
        {
            $this->unlockCart($prestashop_cart);
        }

        if ($is_callback)
        {
            return $noted ? $this->displayResult(true, true) : $this->displayResult(true, false, null, true);
        }

        // A reload of the return page of a paid order shows the order
        return $recorded_order_id ? $this->displayOrderResult($prestashop_cart, $recorded_order_id)
                                  : $this->displayMessage(false, true, $prestashop_cart);
    }

    /**
     * True if the order has a positive payment with the transaction id of this attempt.
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     *
     * @return      boolean
     */
    protected function hasOrderPayment(Order $prestashop_order, $paynet_payment_id)
    {
        foreach ($prestashop_order->getOrderPaymentCollection() as $order_payment)
        {
            if ((float) $order_payment->amount > 0 && (string) $order_payment->transaction_id === (string) (int) $paynet_payment_id)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * True if every other attempt of the cart is a confirmed decline of the sale (the gateway
     * is asked for their status).
     *
     * @param       PaymentAggregate    $payment_aggregate      Payment aggregate.
     * @param       Cart                $prestashop_cart        Prestashop cart object.
     * @param       int                 $paynet_payment_id      PaynetEasy payment id of this attempt.
     *
     * @return      boolean|null        Null if the attempts could not be read.
     */
    protected function otherAttemptsDeclined(PaymentAggregate $payment_aggregate, Cart $prestashop_cart, $paynet_payment_id)
    {
        $rows = Db::getInstance()->executeS('
            SELECT `id_paynet_payment`, `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_prestashop_cart` = ' . (int) $prestashop_cart->id . '
              AND `id_paynet_payment` <> ' . (int) $paynet_payment_id, true, false);

        if (!is_array($rows))
        {
            $this->logError('The payments of the cart could not be read', $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return null;
        }

        foreach ($rows as $row)
        {
            $status = $payment_aggregate->getAttemptStatus(
                $prestashop_cart,
                (string) $row['id_paynet_payment'],
                $row['amount'],
                (string) $row['currency']
            );

            if ($status !== PaymentAggregate::ATTEMPT_DECLINED)
            {
                return false;
            }
        }

        return true;
    }

    /**
     * True if the order is not paid: it is in the payment error or the out of stock unpaid
     * state, or it has no payment (other than the given one) and was never in a paid state.
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id whose recorded payment is not counted, 0 for none.
     *
     * @return      boolean
     */
    protected function isUnpaidOrder(Order $prestashop_order, $paynet_payment_id = 0)
    {
        $unpaid_states = array();
        foreach (array('PS_OS_ERROR', 'PS_OS_OUTOFSTOCK_UNPAID') as $key)
        {
            $state = (int) Configuration::get($key);
            if ($state > 0)
            {
                $unpaid_states[] = $state;
            }
        }

        if (in_array($this->readOrderState($prestashop_order->id), $unpaid_states, true))
        {
            return true;
        }

        foreach ($prestashop_order->getOrderPaymentCollection() as $order_payment)
        {
            if (    (float) $order_payment->amount > 0
                &&  ((int) $paynet_payment_id <= 0 || (string) $order_payment->transaction_id !== (string) (int) $paynet_payment_id))
            {
                return false;
            }
        }

        // As Order::hasBeenPaid(), read without the history cache of the request (the order
        // may have been created or changed in this request)
        $paid_states = (int) Db::getInstance()->getValue('
            SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_history` oh
            INNER JOIN `' . _DB_PREFIX_ . 'order_state` os ON os.`id_order_state` = oh.`id_order_state`
            WHERE oh.`id_order` = ' . (int) $prestashop_order->id . ' AND os.`paid` = 1', false);

        return $paid_states === 0;
    }

    /**
     * The paid state for an order in the given state: an out of stock order stays out of stock.
     *
     * @param       int         $current_state      Current order state.
     *
     * @return      int
     */
    protected function getPaidState($current_state)
    {
        $oos_unpaid = (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');
        $oos_paid   = (int) Configuration::get('PS_OS_OUTOFSTOCK_PAID');

        if ($oos_unpaid > 0 && $oos_paid > 0 && (int) $current_state === $oos_unpaid)
        {
            return $oos_paid;
        }

        return (int) Configuration::get('PS_OS_PAYMENT');
    }

    /**
     * Current state of the order, read from the database without cache.
     *
     * @param       int         $prestashop_order_id    Prestashop order id.
     *
     * @return      int
     */
    protected function readOrderState($prestashop_order_id)
    {
        return (int) Db::getInstance()->getValue('
            SELECT `current_state` FROM `' . _DB_PREFIX_ . 'orders`
            WHERE `id_order` = ' . (int) $prestashop_order_id, false);
    }

    /**
     * Links the payment attempt with the order: the page of the payment shows this order.
     *
     * @param       int         $prestashop_order_id    Prestashop order id.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     *
     * @return      boolean
     */
    protected function linkAttempt($prestashop_order_id, Cart $prestashop_cart, $paynet_payment_id)
    {
        $linked = (bool) Db::getInstance()->update(
            'paynet_payments',
            array('id_prestashop_order' => (int) $prestashop_order_id),
            '`id_paynet_payment` = ' . (int) $paynet_payment_id . ' AND `id_prestashop_cart` = ' . (int) $prestashop_cart->id
        );

        if (!$linked)
        {
            $this->logError("The payment was not linked with order {$prestashop_order_id}", $prestashop_cart,
                            array('id_paynet_payment' => $paynet_payment_id));
        }

        return $linked;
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
     * @param       boolean     $gateway_approved           The gateway confirmed the approval of this payment in this request.
     */
    protected function displayOrderResult(Cart $prestashop_cart, $prestashop_order_id, $gateway_declined = false, $gateway_approved = false)
    {
        $prestashop_order = new Order((int) $prestashop_order_id);

        // An order that can not be read says nothing about the payment
        if (!Validate::isLoadedObject($prestashop_order))
        {
            return $this->displayMessage(false, true, $prestashop_cart);
        }

        if ($this->isUnpaidOrder($prestashop_order))
        {
            // An approved payment for another amount or currency also leaves the order unpaid
            // (payment error, out of stock unpaid): only a decline of the gateway lets the customer pay again, and only when no
            // money was taken for the order. An approval of this payment that did not pay the
            // order (the order of an earlier declined attempt) is checked by the merchant.
            $declined = !$gateway_approved && ($gateway_declined || $this->isDeclineOrder($prestashop_order));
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
        try
        {
            Db::getInstance()->getValue(
                "SELECT RELEASE_LOCK('" . $this->getCartLockName($prestashop_cart) . "')",
                false
            );
        }
        catch (\Throwable $ex)
        {
            // The lock ends with the database connection at the end of the request
            $this->logError('The lock of the cart was not released: ' . $this->describeException($ex), $prestashop_cart, null, null);
        }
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
     *
     * @return      boolean     True if the payment is recorded or the merchant is told, false if
     *                          recording failed and the result must come again.
     */
    protected function recordPaymentForExistingOrder($prestashop_order_id, Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        $prestashop_order = new Order((int) $prestashop_order_id);
        $paynet_payment_id = (int) $paynet_response->getPaymentPaynetId();

        if (!Validate::isLoadedObject($prestashop_order))
        {
            $this->logError("Order {$prestashop_order_id} of the cart could not be read", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return false;
        }

        // The cart was ordered with another payment method: this approved payment is not
        // part of that order, the merchant is told to check and refund it
        if ($prestashop_order->module !== $this->module->name)
        {
            return $this->reportExtraPayment($prestashop_order, $prestashop_cart, $paynet_payment_id);
        }

        // This payment may already be recorded for the order; another recorded payment means
        // that this one is an extra payment
        $own_payment       = null;
        $has_other_payment = false;
        foreach ($prestashop_order->getOrderPaymentCollection() as $order_payment)
        {
            if ((float) $order_payment->amount <= 0)
            {
                continue;
            }

            if ((string) $order_payment->transaction_id === (string) $paynet_payment_id)
            {
                $own_payment = $order_payment;
                continue;
            }

            $has_other_payment = true;
        }

        // An earlier request recorded this payment and may have stopped before the end:
        // the missing steps are completed, a second payment is not added
        if ($own_payment !== null)
        {
            return $this->completeOrderPayment($prestashop_order, $prestashop_cart, $paynet_payment_id, (float) $own_payment->amount);
        }

        // Another approved payment of the cart came after the order was paid (by another
        // payment or method): it is not added to the order, the merchant is told to check and refund it
        if ($has_other_payment || !$this->isUnpaidOrder($prestashop_order, $paynet_payment_id))
        {
            return $this->reportExtraPayment($prestashop_order, $prestashop_cart, $paynet_payment_id);
        }

        // Only an approval for the whole order amount in the order currency pays the order;
        // the order is not changed by another amount, the merchant is told
        $order_currency = Currency::getCurrencyInstance((int) $prestashop_order->id_currency);
        $paid_amount    = $this->getPaidAmount($prestashop_cart, $paynet_response, Validate::isLoadedObject($order_currency) ? $order_currency->iso_code : '');

        if ($paid_amount <= 0 || abs($paid_amount - (float) $prestashop_order->total_paid) >= 0.005)
        {
            return $this->reportAmountMismatch($prestashop_order, $prestashop_cart, $paynet_payment_id);
        }

        if (!$prestashop_order->addOrderPayment($paid_amount, null, (string) $paynet_payment_id))
        {
            $this->logError("Approved payment was not recorded for order {$prestashop_order->id}", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return false;
        }

        return $this->completeOrderPayment($prestashop_order, $prestashop_cart, $paynet_payment_id, $paid_amount);
    }

    /**
     * The steps after the payment was added to the order: the link of the payment with the
     * order and the paid state. Each step is checked, so a repeated request completes them.
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     * @param       float       $paid_amount            Amount of the recorded payment.
     *
     * @return      boolean     False if a step failed.
     */
    protected function completeOrderPayment(Order $prestashop_order, Cart $prestashop_cart, $paynet_payment_id, $paid_amount)
    {
        if (!$this->linkAttempt($prestashop_order->id, $prestashop_cart, $paynet_payment_id))
        {
            return false;
        }

        // An order that is paid already (or was finished by the merchant) is not changed
        if (!$this->isUnpaidOrder($prestashop_order, $paynet_payment_id))
        {
            return true;
        }

        // The order becomes paid only if the whole order amount was paid (an earlier version
        // recorded a payment for another amount too): otherwise the merchant is told
        if (abs((float) $paid_amount - (float) $prestashop_order->total_paid) >= 0.005)
        {
            return $this->reportAmountMismatch($prestashop_order, $prestashop_cart, $paynet_payment_id);
        }

        $paid_state = $this->getPaidState($this->readOrderState($prestashop_order->id));
        $prestashop_order->setCurrentState($paid_state);

        if ($this->readOrderState($prestashop_order->id) !== $paid_state)
        {
            $this->logError("Order {$prestashop_order->id} was not set to the paid state", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return false;
        }

        return true;
    }

    /**
     * Tells the merchant about an approved payment that is not part of the order:
     * an error in the log and a private message on the order (once per payment).
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     *
     * @return      boolean     False if the message was not saved.
     */
    protected function reportExtraPayment(Order $prestashop_order, Cart $prestashop_cart, $paynet_payment_id)
    {
        $prefix = 'PaynetEasy: one more approved payment ' . (int) $paynet_payment_id . ' for this order.';
        $text   = $prefix . ' It is not added to the order: check it in the PaynetEasy back office and refund it.';

        return $this->addMerchantNote($prestashop_order, $prestashop_cart, $paynet_payment_id, $prefix, $text,
                                      "Extra approved payment for order {$prestashop_order->id}");
    }

    /**
     * Tells the merchant about an approved payment that did not pay the order because its
     * amount or currency differs from the order total: the order stays unpaid. An error in
     * the log and a private message on the order (once per payment).
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     *
     * @return      boolean     False if the message was not saved.
     */
    protected function reportAmountMismatch(Order $prestashop_order, Cart $prestashop_cart, $paynet_payment_id)
    {
        $row = Db::getInstance()->getRow('
            SELECT `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_paynet_payment` = ' . (int) $paynet_payment_id . '
              AND `id_prestashop_cart` = ' . (int) $prestashop_cart->id, false);

        $paid = is_array($row) && $row['amount'] !== null
              ? number_format((float) $row['amount'], 2, '.', '') . ' ' . preg_replace('/[^A-Za-z]+/', '', (string) $row['currency'])
              : 'the cart total at the payment start';

        $order_currency = Currency::getCurrencyInstance((int) $prestashop_order->id_currency);
        $total = number_format((float) $prestashop_order->total_paid, 2, '.', '')
               . (Validate::isLoadedObject($order_currency) ? ' ' . preg_replace('/[^A-Za-z]+/', '', (string) $order_currency->iso_code) : '');

        $prefix = 'PaynetEasy: approved payment ' . (int) $paynet_payment_id . ' of ';
        $text   = $prefix . $paid . ' did not pay this order (order total ' . $total . ').'
                . ' Check the payment in the PaynetEasy back office and refund it or the difference.';

        return $this->addMerchantNote($prestashop_order, $prestashop_cart, $paynet_payment_id, $prefix, $text,
                                      "Approved payment amount differs from the total of order {$prestashop_order->id}");
    }

    /**
     * Adds a private message to the order once: a message that starts with the same prefix
     * (the same payment and case) is not repeated.
     *
     * @param       Order       $prestashop_order       Prestashop order object.
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     * @param       int         $paynet_payment_id      PaynetEasy payment id.
     * @param       string      $prefix                 Start of the message that names the payment and the case.
     * @param       string      $text                   Message.
     * @param       string      $reason                 Reason for the log.
     *
     * @return      boolean     False if the message was not saved.
     */
    protected function addMerchantNote(Order $prestashop_order, Cart $prestashop_cart, $paynet_payment_id, $prefix, $text, $reason)
    {
        $known = (int) Db::getInstance()->getValue('
            SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'message`
            WHERE `id_order` = ' . (int) $prestashop_order->id . " AND `message` LIKE '" . pSQL(addcslashes($prefix, '%_\\')) . "%'
        ", false);
        if ($known)
        {
            return true;
        }

        $this->logError($reason, $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));

        $message = new Message();
        $message->id_order = (int) $prestashop_order->id;
        $message->id_cart  = (int) $prestashop_cart->id;
        $message->message  = $text;
        $message->private  = 1;

        if (!$message->add())
        {
            $this->logError("The message for order {$prestashop_order->id} was not saved", $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return false;
        }

        return true;
    }

    /**
     * Creates order for cart if payment processed with error.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart object.
     *
     * @return      boolean     False if the order was not created.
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
        return $this->createOrder(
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
     *
     * @return      boolean     False if the order was not created or the merchant was not told.
     */
    protected function createOrderWithSuccessPayment(Cart $prestashop_cart, CallbackResponse $paynet_response)
    {
        // The order is created with the amount sent to the gateway: if the cart was
        // changed after the payment was started, PrestaShop marks the order as a payment error.
        if (!$this->createOrder(
            $prestashop_cart,
            $paynet_response,
            Configuration::get('PS_OS_PAYMENT'),
            $this->getPaidAmount($prestashop_cart, $paynet_response)
        ))
        {
            return false;
        }

        // Money was taken but the order is not paid for it: the merchant is told on the order.
        // Another paid state (out of stock paid, a state set by another module) is not a mismatch.
        $prestashop_order  = new Order((int) $this->module->currentOrder);
        $paynet_payment_id = (int) $paynet_response->getPaymentPaynetId();
        $order_currency    = Currency::getCurrencyInstance((int) $prestashop_order->id_currency);
        $paid_amount       = $this->getPaidAmount($prestashop_cart, $paynet_response, Validate::isLoadedObject($order_currency) ? $order_currency->iso_code : '');

        if ($paid_amount <= 0 || abs($paid_amount - (float) $prestashop_order->total_paid) >= 0.005)
        {
            return $this->reportAmountMismatch($prestashop_order, $prestashop_cart, $paynet_payment_id);
        }

        // The approval covers the order, but the order was created unpaid (out of stock unpaid):
        // the payment and the paid state are recorded as for a late approval
        if ($this->isUnpaidOrder($prestashop_order, $paynet_payment_id))
        {
            return $this->recordPaymentForExistingOrder($prestashop_order->id, $prestashop_cart, $paynet_response);
        }

        return true;
    }

    /**
     * Amount sent to the gateway for this payment, 0 if the currency differs.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart object.
     * @param       CallbackResponse        $paynet_response        PaynetEasy payment response.
     * @param       string|null             $currency               Currency to compare with (the cart currency if null).
     *
     * @return      float
     */
    protected function getPaidAmount(Cart $prestashop_cart, CallbackResponse $paynet_response, $currency = null)
    {
        Payneteasy::ensurePaymentColumns();

        $row = Db::getInstance()->getRow('
            SELECT `amount`, `currency` FROM `' . _DB_PREFIX_ . 'paynet_payments`
            WHERE `id_paynet_payment` = ' . (int) $paynet_response->getPaymentPaynetId() . '
              AND `id_prestashop_cart` = ' . (int) $prestashop_cart->id, false
        );

        if ($currency === null)
        {
            $currency = Currency::getCurrencyInstance($prestashop_cart->id_currency)->iso_code;
        }

        if (empty($row))
        {
            return 0;
        }

        // Payment started before the update: the amount was not saved
        if ($row['amount'] === null)
        {
            return (float) $prestashop_cart->getOrderTotal();
        }

        if ((string) $currency === '' || strcasecmp((string) $row['currency'], (string) $currency) !== 0)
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
     *
     * @return      boolean     False if the order was not created or not linked with the payment.
     */
    protected function createOrder(
        Cart $prestashop_cart,
        CallbackResponse $paynet_response,
        $order_status_id,
        $payment_amount,
        $order_comment = null)
    {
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

        if (!(int) $this->module->currentOrder)
        {
            $this->logError('The order was not created', $prestashop_cart, array('id_paynet_payment' => $paynet_payment_id));
            return false;
        }

        // A failed link is completed by the repeated notification (recordPaymentForExistingOrder())
        return $this->linkAttempt((int) $this->module->currentOrder, $prestashop_cart, $paynet_payment_id);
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
     * @param       int         $retry_after        Seconds for the Retry-After header of a notification to send again.
     */
    protected function displayResult($is_callback, $processed, $message = null, $retry = false, $retry_after = 60)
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
                header('Retry-After: ' . max(1, (int) $retry_after));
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
     * @param       boolean     $after_window       The request was refused by its window: a request without
     *                                              kept fields opens its own address again after the window.
     */
    protected function displayMessage($wait, $signed = true, $prestashop_cart = null, $after_window = false)
    {
        $shown = max(0, (int) Tools::getValue('pne_wait', 0));
        $key   = isset($_GET['r']) && is_string($_GET['r']) && preg_match('/^[0-9a-f]{32}$/', $_GET['r']) ? $_GET['r'] : '';

        // The same address of the request (a path of this shop): the window, not a counter, limits it
        $same_url = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $same_url = $wait && $after_window && $key === '' && preg_match('#^/(?![/\\\\])[^\s]*$#', $same_url) ? $same_url : '';

        // The page of a return opens itself again while its kept fields last
        if ($wait && $same_url === '' && ($key === '' || $shown >= self::MAX_WAIT_PAGES))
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
        $refresh = !$wait ? null
                 : ($same_url !== '' ? $same_url
                                     : $this->context->link->getModuleLink('payneteasy', 'finishsale', array('r' => $key, 'pne_wait' => $shown + 1), true));
        $delay   = $same_url !== '' ? self::WINDOW_SECONDS : self::WAIT_SECONDS;

        $html = function ($value)
        {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        die('<!DOCTYPE html><html><head><meta charset="utf-8">'
            . ($refresh !== null ? '<meta http-equiv="refresh" content="' . $delay . ';url=' . $html($refresh) . '">' : '')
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
