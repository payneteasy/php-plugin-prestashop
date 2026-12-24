<?php

/**
 * Displays order confirmation page.
 */
class PaynetEasyConfirmationModuleFrontController extends ModuleFrontController
{
    public function __construct()
    {
        parent::__construct();

        $this->ssl = true;
        $this->display_column_left = false;
        $this->display_column_right = false;
    }

    /**
     * Displays order confirmation page.
     */
	public function display()
	{
		$cart = $this->context->cart;

		$this->context->smarty->assign(array(
			'order_total' => $cart->getOrderTotal(true, Cart::BOTH),
			'is_empty' => $cart->nbProducts() == 0,
			// The payment starts only with the random start token of the visitor cookie
			'payneteasy_start_token' => PaynetEasy::getStartToken($this->context)
		));

		$this->setTemplate('confirmation.tpl');
		$this->skipOutdatedThemeTemplate();

        parent::display();
	}

    /**
     * A copy of the template in the theme made from an earlier version starts the payment by a
     * link without the token, and the payment would never start: such a copy is not used, the
     * template of the module is shown instead. A copy with the start token is kept.
     */
    protected function skipOutdatedThemeTemplate()
    {
        $own = _PS_MODULE_DIR_ . $this->module->name . '/views/templates/front/confirmation.tpl';

        // PrestaShop 1.6 gives the full path of the template it found (the theme copy first)
        if (!is_string($this->template) || $this->template === $own || !is_file($this->template) || !is_file($own))
        {
            return;
        }

        $contents = is_readable($this->template) ? file_get_contents($this->template) : false;

        // The copy must post the token field itself: an input named "token" whose value is the
        // start token, inside a form (a comment that names the variable is not enough)
        $has_field = false;
        if (is_string($contents) && stripos($contents, '<form') !== false && preg_match_all('/<input\b[^>]*>/i', $contents, $inputs))
        {
            foreach ($inputs[0] as $input)
            {
                if (    preg_match('/\bname\s*=\s*["\']token["\']/i', $input)
                    &&  preg_match('/\bvalue\s*=\s*["\']\{\$payneteasy_start_token\b/', $input))
                {
                    $has_field = true;
                    break;
                }
            }
        }

        if (!$has_field)
        {
            $this->template = $own;
        }
    }
}

