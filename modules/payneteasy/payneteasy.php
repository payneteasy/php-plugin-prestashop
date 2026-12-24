<?php

if (!defined('_PS_VERSION_'))
{
    exit;
}

/**
 * Payment module for PaynetEasy payment form.
 *
 * @author imenem
 */
class PaynetEasy extends PaymentModule
{
    /**
     * Name for forms submit input.
     *
     * @var string
     */
    protected $submit_action;

    /**
     * Set up module metadata.
     */
    public function __construct()
    {
        $this->name            = 'payneteasy';
        $this->tab             = 'payments_gateways';
        $this->version         = '1.1.12';
        $this->author          = 'Artem Ponomarenko';
        $this->currencies_mode = 'radio';
        $this->submit_action   = 'submit_' . $this->name;

        parent::__construct();

        $this->displayName      = $this->l('PaynetEasy payment form');
        $this->description      = $this->l('Accepts payments by credit cards with PaynetEasy payment form.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall?');
    }

    /**
     * Creates settings in database.
     *
     * @return      boolean     Operation result (true if success).
     */
    public function install()
    {
        if (!parent::install())
        {
            return false;
        }

        // PrestaShop 1.7+ lists the payment methods by paymentOptions, 1.6 by displayPayment
        $hooks = array('displayPayment', 'displayPaymentReturn');
        if (version_compare(_PS_VERSION_, '1.7', '>='))
        {
            $hooks[] = 'paymentOptions';
        }

        if (!$this->registerHooks($hooks))
        {
            return false;
        }

        if (!$this->createPaynetPaymentsTable())
        {
            return false;
        }

        if (Shop::isFeatureActive())
        {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        if (!$this->saveConfig())
        {
            return false;
        }

        return true;
    }

    /**
     * Deletes settings from database.
     *
     * @return      boolean     Operation result (true if success).
     */
    public function uninstall()
    {
        if (!parent::uninstall())
        {
            return false;
        }

        return $this->deleteConfigValues(array(
            'PAYNETEASY_END_POINT',
            'PAYNETEASY_LOGIN',
            'PAYNETEASY_SIGNING_KEY',
            'PAYNETEASY_SANDBOX_GATEWAY',
            'PAYNETEASY_PRODUCTION_GATEWAY',
            'PAYNETEASY_GATEWAY_MODE'
        ));
    }

    /**
     * Creates configuration form.
     * Saves configuration if form is submitted.
     *
     * @return      string      Configuration form html with operation result if form is submitted.
     */
    public function getContent()
    {
        if (!Tools::isSubmit($this->submit_action))
        {
            return $this->generateConfigForm();
        }

        // The gateways are reached over https only
        if (    !self::isHttpsUrl(Tools::getValue('PAYNETEASY_SANDBOX_GATEWAY'))
            ||  !self::isHttpsUrl(Tools::getValue('PAYNETEASY_PRODUCTION_GATEWAY')))
        {
            return $this->displayError($this->l('Gateway url must start with https://.')) . $this->generateConfigForm();
        }

        if (!$this->saveConfig())
        {
            return $this->displayError($this->l('Can not save configuration.')) . $this->generateConfigForm();
        }

        return $this->displayConfirmation($this->l('Configuration saved.')) . $this->generateConfigForm();
    }

    /**
     * Display "Pay by PaynetEasy" button.
     *
     * @return      string      "Pay bu PaynetEasy" button html.
     */
    public function hookDisplayPayment()
    {
        if (!$this->active)
        {
			return;
        }

        return $this->display(__FILE__, 'payment.tpl');
    }

    /**
     * The payment option of the checkout of PrestaShop 1.7+: it starts the payment form.
     *
     * @param       array       $params     Hook parameters
     *
     * @return      array       Payment options
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active || !class_exists('PrestaShop\\PrestaShop\\Core\\Payment\\PaymentOption'))
        {
            return array();
        }

        // The payment starts only with the random start token of the visitor cookie (see
        // startsale): the checkout form posts it as a field, and the address carries it too
        // for a theme or a one-page checkout that opens the address of the option itself
        $token  = self::getStartToken($this->context);
        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
               ->setCallToActionText($this->l('Pay by card (PaynetEasy)'))
               ->setAction($this->context->link->getModuleLink($this->name, 'startsale', array('token' => $token), true))
               ->setInputs(array(array('type' => 'hidden', 'name' => 'token', 'value' => $token)));

        return array($option);
    }

    /**
     * Display success message after payment.
     *
     * @return      string      Success message html.
     */
    public function hookDisplayPaymentReturn()
    {
		if (!$this->active)
        {
			return;
        }

		return $this->display(__FILE__, 'payment_return.tpl');

    }

    /**
     * Creates database table for paynet payment identifier.
     *
     * @return      boolean     Operation result (true if success).
     */
    protected function createPaynetPaymentsTable()
    {
		return Db::getInstance()->Execute('
		CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'paynet_payments` (
			`id_paynet_payment` bigint(20) unsigned NOT NULL,
			`id_prestashop_cart` int(10) unsigned NOT NULL,
			`id_prestashop_order` int(10) unsigned,
			`amount` decimal(20,2) DEFAULT NULL,
			`currency` char(3) DEFAULT NULL,
			`return_token` char(64) DEFAULT NULL,
			`redirect_url` varchar(1024) DEFAULT NULL,
			`created` int(10) unsigned DEFAULT NULL,
			`return_key` char(32) DEFAULT NULL,
			`return_data` text DEFAULT NULL,
			`return_at` int(10) unsigned DEFAULT NULL,
			PRIMARY KEY (`id_paynet_payment`),
            INDEX (`id_prestashop_cart`),
            INDEX (`id_prestashop_order`),
            INDEX (`return_key`)
		) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8');
    }

    /**
     * Saves configuration to database.
     *
     * @return      boolean     Operation result (true if success).
     */
    protected function saveConfig() {
        return $this->updateConfigValues(array(
            'PAYNETEASY_END_POINT',
            'PAYNETEASY_LOGIN',
            'PAYNETEASY_SIGNING_KEY',
            'PAYNETEASY_SANDBOX_GATEWAY',
            'PAYNETEASY_PRODUCTION_GATEWAY',
            'PAYNETEASY_GATEWAY_MODE'
        ));
    }

    /**
     * Generates configuration form.
     *
     * @return      string      Configuration form html.
     */
    protected function generateConfigForm()
    {
        $helper = new HelperForm();
        $helper->module          = $this;
        $helper->name_controller = $this->name;
        $helper->token           = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex    = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->title           = $this->displayName;
        $helper->submit_action   = $this->submit_action;

        return $helper->generateForm(array(array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Settings'),
                ),
                'input'  => array(
                    $this->configTextField($helper, 'PAYNETEASY_END_POINT', 'End point'),
                    $this->configTextField($helper, 'PAYNETEASY_LOGIN', 'Login'),
                    $this->configKeyField($helper, 'PAYNETEASY_SIGNING_KEY', 'Signing key'),
                    $this->configTextField($helper, 'PAYNETEASY_SANDBOX_GATEWAY', 'Sandbox gateway url'),
                    $this->configTextField($helper, 'PAYNETEASY_PRODUCTION_GATEWAY', 'Production gateway url'),
                    $this->configRadioField($helper, 'PAYNETEASY_GATEWAY_MODE', 'Gateway mode', array('sandbox', 'production'))
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                    'class' => 'button'
                )
            )
        )));
    }

    /**
     * Updates configuration keys values.
     * For each key in array value will be taken from the request ($_POST or $_GET).
     *
     * @param       array       $config_keys        Configuration keys to update.
     *
     * @return      boolean     Operation result (true if success).
     */
    protected function updateConfigValues(array $config_keys)
    {
        foreach ($config_keys as $config_key)
        {
            // The form does not show the saved key: an empty field keeps it
            if (    $config_key === 'PAYNETEASY_SIGNING_KEY'
                &&  trim((string) Tools::getValue($config_key, '')) === ''
                &&  (string) Configuration::get($config_key) !== '')
            {
                continue;
            }

            if (!Configuration::updateValue($config_key, Tools::getValue($config_key, '')))
            {
                return false;
            }
        }

        return true;
    }

    /**
     * Deletes configuration keys values.
     *
     * @param       array       $config_keys        Configuration keys to delete.
     *
     * @return      boolean     Operation result (true if success).
     */
    protected function deleteConfigValues(array $config_keys)
    {
        foreach ($config_keys as $config_key)
        {
            if (!Configuration::deleteByName($config_key))
            {
                return false;
            }
        }

        return true;
    }

    /**
     * Register hooks.
     *
     * @param       array       $hook_names         Array with hook names.
     *
     * @return      boolean     Operation result (true if success).
     */
    protected function registerHooks(array $hook_names)
    {
        foreach ($hook_names as $hook_name)
        {
            if (!$this->registerHook($hook_name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Creates text field for configuration form.
     * Field value will be taken from configuration.
     *
     * @param       HelperForm      $helper             Form helper.
     * @param       string          $config_key         Configuration key.
     * @param       string          $field_label        Field label.
     * @param       boolean         $required           Does field required or not.
     * @param       integer         $size               Field length.
     *
     * @return      string          Form field html.
     */
    protected function configTextField(HelperForm $helper, $config_key, $field_label, $required = true, $size = 50) {
        $this->loadConfigValue($helper, $config_key);

        return array(
            'type'     => 'text',
            'label'    => $this->l($field_label),
            'name'     => $config_key,
            'size'     => $size,
            'required' => $required
        );

    }

    /**
     * Creates radiobutton field for configuration form.
     * Field value will be taken from configuration.
     *
     * Options array must be in format ['first_option', 'second_option', ...].
     * Each option will be used as radiobutton option id, value and label (with localization).
     *
     * @param       HelperForm      $helper             Form helper.
     * @param       string          $config_key         Configuration key.
     * @param       string          $field_label        Field label.
     * @param       array           $options            Array with radiobutton options.
     * @param       boolean         $required           Does field required or not.
     *
     * @return      string          Form field html.
     */
    protected function configRadioField(HelperForm $helper, $config_key, $field_label, array $options, $required = true)
    {
        $this->loadConfigValue($helper, $config_key);

        return array(
            'type'      => 'radio',
            'label'     => $this->l($field_label),
            'name'      => $config_key,
            'required'  => $required,
            'values'    => array_map(function($value)
            {
                return array(
                    'id'    => $value,
                    'value' => $value,
                    'label' => $this->l($value)
                );
            },
            $options)
        );
    }

    /**
     * Creates the field of the signing key: a password field without the saved value.
     *
     * @param       HelperForm      $helper             Form helper.
     * @param       string          $config_key         Configuration key.
     * @param       string          $field_label        Field label.
     *
     * @return      array           Form field.
     */
    protected function configKeyField(HelperForm $helper, $config_key, $field_label)
    {
        $saved = (string) Configuration::get($config_key) !== '';
        $helper->fields_value[$config_key] = '';

        return array(
            'type'     => 'password',
            'label'    => $this->l($field_label),
            'name'     => $config_key,
            'size'     => 50,
            'required' => !$saved,
            'desc'     => $saved ? $this->l('A key is saved: leave the field empty to keep it.') : ''
        );
    }

    /**
     * Loads configuration value from database to form helper.
     *
     * @param       HelperForm      $helper             Form helper.
     * @param       string          $config_key         Configuration key.
     */
    protected function loadConfigValue(HelperForm $helper, $config_key)
    {
        $helper->fields_value[$config_key] = Configuration::get($config_key);
    }


    /**
     * True if the url is an absolute https url.
     *
     * @param       mixed       $url        Url to check.
     *
     * @return      boolean
     */
    public static function isHttpsUrl($url)
    {
        return is_string($url) && preg_match('#^https://[a-z0-9.-]+(:[0-9]+)?(/\S*)?$#i', $url) === 1;
    }

    /**
     * Name of the field of the visitor cookie that keeps the start token
     */
    const START_TOKEN_FIELD = 'payneteasy_start_token';

    /**
     * The random start token of the visitor: created once in the cookie of the shop and reused
     * while the cookie keeps it. It does not depend on the customer, so a one-page checkout that
     * creates the guest customer only on confirmation still sends the right token.
     *
     * @param       Context     $context    Shop context.
     *
     * @return      string      The token, empty if the shop has no visitor cookie.
     */
    public static function getStartToken($context)
    {
        $token = self::readStartToken($context);

        if ($token === '' && isset($context->cookie) && is_object($context->cookie))
        {
            $token = bin2hex(random_bytes(16));
            $context->cookie->{self::START_TOKEN_FIELD} = $token;

            // The checkout of PrestaShop 1.7+ draws the payment options after it has written
            // the cookie for the page: the new token is written now (before any output)
            if (method_exists($context->cookie, 'write'))
            {
                $context->cookie->write();
            }
        }

        return $token;
    }

    /**
     * The start token kept in the visitor cookie, without creating one.
     *
     * @param       Context     $context    Shop context.
     *
     * @return      string      The token, empty if there is none.
     */
    public static function readStartToken($context)
    {
        if (!isset($context->cookie) || !is_object($context->cookie) || !isset($context->cookie->{self::START_TOKEN_FIELD}))
        {
            return '';
        }

        $token = (string) $context->cookie->{self::START_TOKEN_FIELD};

        return preg_match('/^[0-9a-f]{32}$/', $token) ? $token : '';
    }

    /**
     * Adds the amount, currency and return token columns to tables created by earlier versions.
     */
    public static function ensurePaymentColumns()
    {
        static $checked = false;

        if ($checked)
        {
            return;
        }

        $db      = Db::getInstance();
        $table   = _DB_PREFIX_ . 'paynet_payments';
        $columns = array();

        foreach ((array) $db->executeS('SHOW COLUMNS FROM `' . $table . '`') as $row)
        {
            $columns[] = $row['Field'];

            // Gateway ids do not fit into int: widen the column of tables created by older versions
            if ('id_paynet_payment' == $row['Field'] && 0 !== stripos($row['Type'], 'bigint'))
            {
                $db->execute('ALTER TABLE `' . $table . '` MODIFY `id_paynet_payment` bigint(20) unsigned NOT NULL');
            }
        }

        if (!in_array('amount', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `amount` decimal(20,2) DEFAULT NULL');
        }

        if (!in_array('currency', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `currency` char(3) DEFAULT NULL');
        }

        if (!in_array('return_token', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `return_token` char(64) DEFAULT NULL');
        }

        // The payment form of an attempt and its start time: a repeated start of the
        // payment opens the same form instead of a new sale
        if (!in_array('redirect_url', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `redirect_url` varchar(1024) DEFAULT NULL');
        }

        if (!in_array('created', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `created` int(10) unsigned DEFAULT NULL');
        }

        // The fields of a customer return kept for a few minutes (see finishsale)
        if (!in_array('return_key', $columns))
        {
            $db->execute('ALTER TABLE `' . $table . '` ADD `return_key` char(32) DEFAULT NULL, ADD `return_data` text DEFAULT NULL, ADD `return_at` int(10) unsigned DEFAULT NULL, ADD INDEX (`return_key`)');
        }

        $checked = true;
    }
}