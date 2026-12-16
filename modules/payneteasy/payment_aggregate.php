<?php

namespace PaynetEasy;

require_once __DIR__ . '/vendor/autoload.php';

use PaynetEasy\PaynetEasyApi\PaymentData\PaymentTransaction;
use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\PaymentData\Customer as PaynetCustomer;
use PaynetEasy\PaynetEasyApi\PaymentData\BillingAddress;
use PaynetEasy\PaynetEasyApi\PaymentData\QueryConfig;
use PaynetEasy\PaynetEasyApi\PaymentProcessor;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;
use PaynetEasy\PaynetEasyApi\Util\RegionFinder;

use Module;
use Cart;
use Address;
use Country;
use State;
use Customer;
use Shop;
use Currency;
use Validate;
use Configuration;
use Tools;
use RuntimeException;

/**
 * Aggregate with common payment methods.
 */
class PaymentAggregate
{
    /**
     * PaynetEasy module instance (for localization purpose only).
     *
     * @var Module
     */
    protected $module;

    /**
     * @param       Module      $module     PaynetEasy module instance
     */
    public function __construct(Module $module)
    {
        $this->module  = $module;
    }

    /**
     * Starts order processing.
     * Method executes query to PaynetEasy gateway and returns response from gateway.
     * After that user must be redirected to the Response::getRedirectUrl()
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     * @param       string      $return_url             Url for order processing after payment.
     * @param       string      $callback_url           Url for the gateway server callback.
     *
     * @return      Response        Gateway response object.
     */
    public function startSale(Cart $prestashop_cart, $return_url, $callback_url = null)
    {
        $payment_processor  = new PaymentProcessor;
        $paynet_transaction = $this->getPaynetTransaction($prestashop_cart, $return_url, $callback_url);

        return $payment_processor->executeQuery('sale-form', $paynet_transaction);
    }

    /**
     * Finish order processing.
     * Method checks callback data and returns object with them.
     * After that order processing result can be displayed.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart.
     * @param       CallbackResponse        $callback               Callback object.
     * @param       string                  $paynet_payment_id      Gateway payment id saved when the payment was started.
     * @param       float                   $amount                 Amount sent to the gateway (cart total if null).
     * @param       string                  $currency               Currency sent to the gateway (cart currency if null).
     * @param       boolean                 $server_callback        True for the gateway server callback, false for the customer return.
     *
     * @return      CallbackResponse        Callback object.
     */
    public function finishSale(Cart $prestashop_cart, CallbackResponse $callback, $paynet_payment_id, $amount = null, $server_callback = false, $currency = null)
    {
        $payment_processor  = new PaymentProcessor;
        // A signed result "error" ends with an exception: finishsale handles it as a failed payment
        $payment_processor->setErrorCallbackThrows(true);
        $paynet_transaction = $this->getPaynetTransaction($prestashop_cart);

        // The callback is compared with the data of the started payment, not with the request
        $paynet_transaction->getPayment()->setPaynetId($paynet_payment_id);

        if (!is_null($amount))
        {
            $paynet_transaction->getPayment()->setAmount($amount);
        }

        if (is_string($currency) && $currency !== '')
        {
            $paynet_transaction->getPayment()->setCurrency($currency);
        }

        if ($server_callback)
        {
            $callback_response = $payment_processor->processPaynetEasyCallback($callback, $paynet_transaction);
        }
        else
        {
            // The customer may come back while the payment is still processing (3-D Secure,
            // bank processing): such a return changes nothing, the customer waits
            $payment_processor->setCustomerReturnProcessingAllowed(true);
            $paynet_transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);
            $callback_response = $payment_processor->processCustomerReturn($callback, $paynet_transaction);
        }

        // An approved result is confirmed by the library with a status request
        return $callback_response;
    }

    /**
     * True, if the request carries the gateway signature for this cart: the status, the payment
     * id and the cart id are signed with the key of the shop. A request without it is not
     * from the gateway.
     *
     * @param       Cart                    $prestashop_cart        Prestashop cart.
     * @param       CallbackResponse        $callback               Request fields.
     *
     * @return      boolean
     */
    public function isSignedRequest(Cart $prestashop_cart, CallbackResponse $callback)
    {
        try
        {
            $key     = (string) Configuration::get('PAYNETEASY_SIGNING_KEY');
            $control = (string) $callback->getControlCode();

            return  $key !== ''
                &&  (int) $prestashop_cart->id > 0
                &&  (string) $callback->getPaymentClientId() === (string) (int) $prestashop_cart->id
                &&  $control !== ''
                &&  hash_equals(sha1($callback->getStatus() . $callback->getPaymentPaynetId() .
                                     $callback->getPaymentClientId() . $key), $control);
        }
        catch (\Exception $e)
        {
            return false;
        }
    }

    /**
     * True, if the signed request could not be processed now and the result may still come:
     * the status request failed or the gateway does not confirm the approval yet. Data that
     * do not match the payment are final.
     *
     * @param       \Exception      $exception
     *
     * @return      boolean
     */
    public function isTemporaryFailure(\Exception $exception)
    {
        // A failure of the database (PHP 8.1+ throws it): the result may still be recorded
        if ($exception instanceof \mysqli_sql_exception || $exception instanceof \PDOException)
        {
            return true;
        }

        if (!$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
        {
            // Not a check of the data: a failure of the shop or of the request
            return !$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ResponseException
                && !$exception instanceof RuntimeException;
        }

        // The status request did not go through
        if ($exception->getPrevious() !== null)
        {
            return true;
        }

        // The gateway does not report the payment as approved yet. An error answer to the status
        // request lists all fields, the status among them: it is temporary too. A lost approval
        // costs more than a few repeated notifications.
        return (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $exception->getMessage());
    }

    /**
     * Get PaynetEasy payment transaction object by Prestashop cart object.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     * @param       string      $return_url             Url for final payment processing.
     * @param       string      $callback_url           Url for the gateway server callback.
     *
     * @return      PaynetTransaction       PaynetEasy payment transaction
     */
    protected function getPaynetTransaction(Cart $prestashop_cart, $return_url = null, $callback_url = null)
    {
        $paynet_transaction = new PaymentTransaction;

        $paynet_transaction
            ->setPayment($this->getPaynetPayment($prestashop_cart))
            ->setQueryConfig($this->getQueryConfig($return_url, $callback_url))
        ;

        return $paynet_transaction;
    }

    /**
     * Get PaynetEasy query config object.
     *
     * @param       string      $return_url             Url for final payment processing.
     * @param       string      $callback_url           Url for the gateway server callback.
     *
     * @return      QueryConfig     PaynetEasy payment transaction
     */
    protected function getQueryConfig($return_url = null, $callback_url = null)
    {
        // The gateway of the active mode is reached over https only
        $gateway_url = Configuration::get('PAYNETEASY_GATEWAY_MODE') === 'production'
            ? Configuration::get('PAYNETEASY_PRODUCTION_GATEWAY')
            : Configuration::get('PAYNETEASY_SANDBOX_GATEWAY');

        if (!\PaynetEasy::isHttpsUrl($gateway_url))
        {
            throw new RuntimeException('Gateway url must start with https://');
        }

        $query_config = new QueryConfig;

        $query_config
            ->setEndPoint((int) Configuration::get('PAYNETEASY_END_POINT'))
            ->setLogin(Configuration::get('PAYNETEASY_LOGIN'))
            ->setSigningKey(Configuration::get('PAYNETEASY_SIGNING_KEY'))
            ->setGatewayMode(Configuration::get('PAYNETEASY_GATEWAY_MODE'))
            ->setGatewayUrlSandbox(Configuration::get('PAYNETEASY_SANDBOX_GATEWAY'))
            ->setGatewayUrlProduction(Configuration::get('PAYNETEASY_PRODUCTION_GATEWAY'))
        ;

        if (Validate::isUrl($return_url))
        {
            $query_config
                ->setRedirectUrl($return_url)
                ->setCallbackUrl(Validate::isUrl($callback_url) ? $callback_url : $return_url)
            ;
        }

        return $query_config;
    }

    /**
     * Get PaynetEasy payment object by Prestashop cart object.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     *
     * @return      Payment     PaynetEasy payment transaction
     */
    protected function getPaynetPayment(Cart $prestashop_cart)
    {
        $paynet_payment = new Payment;

        $paynet_payment
            ->setClientId($prestashop_cart->id)
            ->setDescription($this->getPaynetOrderDescription($prestashop_cart))
            ->setAmount($prestashop_cart->getOrderTotal())
            ->setCurrency(Currency::getCurrencyInstance($prestashop_cart->id_currency)->iso_code)
            ->setCustomer($this->getPaynetCustomer($prestashop_cart))
            ->setBillingAddress($this->getPaynetAddress($prestashop_cart))
        ;

        return $paynet_payment;
    }

    /**
     * Get PaynetEasy address object by Prestashop cart object.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     *
     * @return      BillingAddress      PaynetEasy payment transaction
     */
    protected function getPaynetAddress(Cart $prestashop_cart)
    {
        $paynet_address     = new BillingAddress;
        $prestashop_address = new Address(intval($prestashop_cart->id_address_invoice));
        $prestashop_country = new Country(intval($prestashop_address->id_country));

        // In Prestashop to many countries has states.
        // PaynetEasy API requires state code only for some countries.
        if (    RegionFinder::hasStates($prestashop_country->iso_code)
            &&  Country::containsStates($prestashop_address->id_country))
        {
            $prestashop_state = new State($prestashop_address->id_state);
            $paynet_address->setState($prestashop_state->iso_code);
        }

        // The gateway takes a phone of 6-15 digits and + - ( ) and spaces: a customer
        // with a mobile phone only, or a phone written with dots, can still pay
        $phone = self::gatewayPhone($prestashop_address->phone);
        $cell  = self::gatewayPhone($prestashop_address->phone_mobile);

        if ($phone !== '' || $cell !== '')
        {
            $paynet_address->setPhone($phone !== '' ? $phone : $cell);
        }

        if ($cell !== '')
        {
            $paynet_address->setCellPhone($cell);
        }

        // Address and city up to 50 characters, postcode up to 10: the limits of the gateway
        $paynet_address
            ->setCountry($prestashop_country->iso_code)
            ->setCity(self::cut($prestashop_address->city, 50))
            ->setFirstLine(self::cut($prestashop_address->address1, 50))
            ->setZipCode(self::cut($prestashop_address->postcode, 10))
        ;

        return $paynet_address;
    }

    /**
     * Get PaynetEasy customer object by Prestashop cart object.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     *
     * @return      PaynetCustomer      PaynetEasy payment transaction
     */
    protected function getPaynetCustomer(Cart $prestashop_cart)
    {
        $paynet_customer     = new PaynetCustomer;
        $prestashop_customer = new Customer(intval($prestashop_cart->id_customer));

        $paynet_customer
            ->setEmail($prestashop_customer->email)
            ->setFirstName($prestashop_customer->firstname)
            ->setLastName($prestashop_customer->lastname)
            ->setIpAddress(Tools::getRemoteAddr())
        ;

        return $paynet_customer;
    }

    /**
     * Get PaynetEasy payment description by Prestashop cart object.
     *
     * @param       Cart        $prestashop_cart        Prestashop cart.
     *
     * @return      string      PaynetEasy payment description.
     */
    protected function getPaynetOrderDescription(Cart $prestashop_cart)
    {
        $prestashop_shop = new Shop($prestashop_cart->id_shop);
        return "{$this->l('Shopping in')}: {$prestashop_shop->name}; {$this->l('Order id')}: {$prestashop_cart->id}";
    }

    /**
     * Translates phrase.
     *
     * @param       string      $phrase     Phrase.
     *
     * @return      string      Translated phrase.
     */
    private function l($phrase)
    {
        return $this->module->l($phrase);
    }

    /**
     * The phone in the form the gateway takes, or an empty string.
     *
     * @param       string      $phone      Phone of the address
     *
     * @return      string
     */
    protected static function gatewayPhone($phone)
    {
        $phone = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '')
        {
            return '';
        }

        $phone = (strpos($phone, '+') === 0 ? '+' : '') . $digits;

        return strlen($phone) >= 6 && strlen($phone) <= 15 ? $phone : '';
    }

    /**
     * The text cut to the given number of characters.
     *
     * @param       string      $text
     * @param       integer     $length
     *
     * @return      string
     */
    protected static function cut($text, $length)
    {
        $text = trim((string) $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
    }
}

