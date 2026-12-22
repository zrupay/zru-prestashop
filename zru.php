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

require_once dirname(__FILE__) . '/lib/ZRU/ZRUClient.php';

class Zru extends PaymentModule
{
    /**
     * Validation errors of the configuration form
     *
     * @var array
     */
    private $postErrors = array();

    /**
     * Build module
     *
     * @see PaymentModule::__construct()
     */
    public function __construct()
    {
        $this->name = 'zru';
        $this->tab = 'payments_gateways';
        $this->version = '1.2.0';
        $this->author = 'Zru';
        $this->module_key = '26f33953dc3c6c678b10fb0314dc92b2';
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;
        $this->controllers = array(
            'payment',
            'validation',
        );
        $this->ps_versions_compliancy = array('min' => '1.7.6.0', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('Zru');
        $this->description = $this->l('Allows to receive payments from several payment gateways');
        $this->confirmUninstall = $this->l('Are you sure you want to delete your details?');

        /* Add configuration warnings if needed */
        if (!Configuration::get('ZRU_KEY')
            || !Configuration::get('ZRU_SECRET_KEY')
            || !Configuration::get('ZRU_TITLE')
            || !Configuration::get('ZRU_DESCRIPTION')) {
            $this->warning = $this->l('Module configuration is incomplete.');
        }
    }

    /**
     * Install module
     *
     * @see PaymentModule::install()
     */
    public function install()
    {
        return parent::install()
            && Configuration::updateValue('ZRU_KEY', '')
            && Configuration::updateValue('ZRU_SECRET_KEY', '')
            && Configuration::updateValue('ZRU_TITLE', '')
            && Configuration::updateValue('ZRU_DESCRIPTION', '')
            && Configuration::updateValue('ZRU_IFRAME', '')
            && Configuration::updateValue('ZRU_ICON', '')
            && Configuration::updateValue('ZRU_REFUND', 'active')
            && $this->registerHook('actionOrderSlipAdd')
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn');
    }

    /**
     * Uninstall module
     *
     * @see PaymentModule::uninstall()
     */
    public function uninstall()
    {
        return Configuration::deleteByName('ZRU_KEY')
            && Configuration::deleteByName('ZRU_SECRET_KEY')
            && Configuration::deleteByName('ZRU_TITLE')
            && Configuration::deleteByName('ZRU_DESCRIPTION')
            && Configuration::deleteByName('ZRU_IFRAME')
            && Configuration::deleteByName('ZRU_ICON')
            && Configuration::deleteByName('ZRU_REFUND')
            && parent::uninstall();
    }

    /**
     * Validate submited data
     */
    private function postValidation()
    {
        $this->postErrors = array();
        if (Tools::isSubmit('submitUpdate')) {
            if (trim((string) Tools::getValue('ZRU_KEY')) === '') {
                $this->postErrors[] = $this->l('The "Key" field is required.');
            }
            /* The secret key is write-only: an empty value keeps the stored one,
               so it is only required while there is none configured. */
            if (trim((string) Tools::getValue('ZRU_SECRET_KEY')) === '' && !Configuration::get('ZRU_SECRET_KEY')) {
                $this->postErrors[] = $this->l('The "Secret Key" field is required.');
            }
            if (!Tools::getValue('ZRU_TITLE')) {
                $this->postErrors[] = $this->l('The "Title" field is required.');
            }
            if (!Tools::getValue('ZRU_DESCRIPTION')) {
                $this->postErrors[] = $this->l('The "Description" field is required.');
            }
        }
    }

    /**
     * Update submited configurations
     */
    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitUpdate')) {
            $this->postValidation();

            if (!count($this->postErrors)) {
                Configuration::updateValue('ZRU_KEY', trim((string) Tools::getValue('ZRU_KEY')));
                /* Write-only secret key: the form never preloads it, so an empty
                   submission means "keep the current one". */
                $secretKey = trim((string) Tools::getValue('ZRU_SECRET_KEY'));
                if ($secretKey !== '') {
                    Configuration::updateValue('ZRU_SECRET_KEY', $secretKey);
                }
                Configuration::updateValue('ZRU_TITLE', Tools::getValue('ZRU_TITLE'));
                Configuration::updateValue('ZRU_DESCRIPTION', Tools::getValue('ZRU_DESCRIPTION'));
                Configuration::updateValue('ZRU_IFRAME', Tools::getValue('ZRU_IFRAME') ? 'active' : '');
                Configuration::updateValue('ZRU_ICON', Tools::getValue('ZRU_ICON'));
                Configuration::updateValue('ZRU_REFUND', Tools::getValue('ZRU_REFUND') ? 'active' : '');
                $output .= $this->displayConfirmation($this->l('Settings updated'));
            } else {
                foreach ($this->postErrors as $err) {
                    $output .= $this->displayError($err);
                }
            }
        }

        return $output . $this->renderForm();
    }

    /**
     * Build the configuration form
     *
     * @return string
     */
    private function renderForm()
    {
        $hasSecretKey = (string) Configuration::get('ZRU_SECRET_KEY') !== '';

        $fieldsForm = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Zru settings'),
                    'icon' => 'icon-cogs',
                ),
                'description' => $this->l('To use Zru you need a customer account. Get the credentials of your application at zrupay.com.'),
                'input' => array(
                    array(
                        'type' => 'text',
                        'label' => $this->l('Key'),
                        'name' => 'ZRU_KEY',
                        'required' => true,
                    ),
                    array(
                        'type' => 'password',
                        'label' => $this->l('Secret Key'),
                        'name' => 'ZRU_SECRET_KEY',
                        'desc' => $hasSecretKey
                            ? $this->l('A secret key is already configured. Leave this field blank to keep it.')
                            : $this->l('Enter the secret key of your Zru environment.'),
                        'required' => !$hasSecretKey,
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Title'),
                        'name' => 'ZRU_TITLE',
                        'desc' => $this->l('Name of the payment option shown on the checkout page.'),
                        'required' => true,
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Description'),
                        'name' => 'ZRU_DESCRIPTION',
                        'desc' => $this->l('Description of the payment option shown on the checkout page.'),
                        'required' => true,
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Image'),
                        'name' => 'ZRU_ICON',
                        'desc' => $this->l('URL of an image shown with the payment option (optional).'),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('IFrame'),
                        'name' => 'ZRU_IFRAME',
                        'is_bool' => true,
                        'desc' => $this->l('Show the payment page inside the shop instead of redirecting to Zru.'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => 1,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => 0,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Refund in Zru'),
                        'name' => 'ZRU_REFUND',
                        'is_bool' => true,
                        'desc' => $this->l('Refund the payment in Zru when a credit slip is created for the order (partial refund or product return). Credit slips compensated with a voucher are never refunded.'),
                        'values' => array(
                            array(
                                'id' => 'refund_on',
                                'value' => 1,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'refund_off',
                                'value' => 0,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->title = $this->displayName;
        $helper->submit_action = 'submitUpdate';
        $helper->fields_value = array(
            'ZRU_KEY' => Tools::getValue('ZRU_KEY', Configuration::get('ZRU_KEY')),
            /* The stored secret key is never sent back to the browser */
            'ZRU_SECRET_KEY' => '',
            'ZRU_TITLE' => Tools::getValue('ZRU_TITLE', Configuration::get('ZRU_TITLE')),
            'ZRU_DESCRIPTION' => Tools::getValue('ZRU_DESCRIPTION', Configuration::get('ZRU_DESCRIPTION')),
            'ZRU_ICON' => Tools::getValue('ZRU_ICON', Configuration::get('ZRU_ICON')),
            'ZRU_IFRAME' => Tools::getValue('ZRU_IFRAME', Configuration::get('ZRU_IFRAME') == 'active' ? 1 : 0),
            'ZRU_REFUND' => Tools::getValue('ZRU_REFUND', Configuration::get('ZRU_REFUND') == 'active' ? 1 : 0),
        );

        return $helper->generateForm(array($fieldsForm));
    }

    /**
     * Build and display payment option
     *
     * @param array $params
     * @return \PrestaShop\PrestaShop\Core\Payment\PaymentOption[]
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->isPayment() || !$this->checkCurrency($params['cart'])) {
            return array();
        }

        $this->context->smarty->assign('path', $this->_path);
        $this->context->smarty->assign('title', Configuration::get('ZRU_TITLE'));
        $this->context->smarty->assign('description', Configuration::get('ZRU_DESCRIPTION'));
        $this->context->smarty->assign('icon', Configuration::get('ZRU_ICON'));

        $paymentOption = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $paymentOption->setModuleName($this->name)
            ->setCallToActionText(Configuration::get('ZRU_TITLE'))
            ->setAction($this->context->link->getModuleLink($this->name, 'payment', array(
                'token' => Tools::getToken(false),
            ), true))
            ->setAdditionalInformation($this->context->smarty->fetch(
                'module:zru/views/templates/hook/payment_options.tpl'
            ));

        return array($paymentOption);
    }

    /**
     * Build and display confirmation
     *
     * @param array $params
     * @return string Templatepart
     */
    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->isPayment() || !isset($params['order'])) {
            return '';
        }

        $this->context->smarty->assign(array(
            'path' => $this->_path,
            'shop_name' => $this->context->shop->name,
            'amount' => $this->context->getCurrentLocale()->formatPrice(
                $params['order']->getOrdersTotalPaid(),
                (new Currency($params['order']->id_currency))->iso_code
            ),
        ));

        return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
    }

    /**
     * PrestaShop has created a credit slip (partial refund, standard refund or
     * product return) for an order: refund that amount in Zru.
     *
     * The refund is only requested here. It is registered in the order (negative
     * payment, "Refunded" status) by the sale_refund notification Zru sends,
     * so refunds made from the Zru panel are registered in the same way.
     *
     * @param array $params order, productList, qtyList
     */
    public function hookActionOrderSlipAdd($params)
    {
        if (Configuration::get('ZRU_REFUND') != 'active' || !isset($params['order'])) {
            return;
        }

        $order = $params['order'];
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return;
        }

        /* Only an employee logged in the back office can trigger a refund */
        $employee = $this->context->employee;
        if (!Validate::isLoadedObject($employee) || !$employee->isLoggedBack()) {
            return;
        }

        /* The merchant compensates the customer with a voucher: no money goes back */
        if ($this->isVoucherRefund()) {
            return;
        }

        $amount = $this->getLastOrderSlipAmount($order);
        if ($amount <= 0) {
            return;
        }

        $payments = $this->getOrderPaymentTotals($order);
        if ($payments['sale_id'] === '') {
            $this->reportRefund($order, $this->l('The refund has not been sent to Zru: the order has no Zru payment.'), true);
            return;
        }

        $refundable = Tools::ps_round($payments['paid'] - $payments['refunded'], 2);
        if ($refundable <= 0) {
            $this->reportRefund($order, $this->l('The refund has not been sent to Zru: the payment is already fully refunded.'), true);
            return;
        }
        if ($amount > $refundable) {
            $amount = $refundable;
        }

        if (!$this->isPayment()) {
            $this->reportRefund($order, $this->l('The refund has not been sent to Zru: the module configuration is incomplete.'), true);
            return;
        }

        try {
            $zru = new ZRU\ZRUClient(Configuration::get('ZRU_KEY'), Configuration::get('ZRU_SECRET_KEY'));
            $result = $zru->Sale(array('id' => $payments['sale_id']))->refund(array('amount' => $amount));
        } catch (\Exception $e) {
            $this->reportRefund($order, sprintf(
                $this->l('Zru has rejected the refund of %1$s: %2$s. The credit slip has been created but no money has been refunded.'),
                number_format($amount, 2, '.', ''),
                Tools::substr(strip_tags((string) $e), 0, 300)
            ), true);

            return;
        }

        if (is_object($result) && isset($result->success) && !$result->success) {
            $this->reportRefund($order, sprintf(
                $this->l('Zru has rejected the refund of %1$s: %2$s. The credit slip has been created but no money has been refunded.'),
                number_format($amount, 2, '.', ''),
                Tools::substr(strip_tags(json_encode($result)), 0, 300)
            ), true);

            return;
        }

        $this->reportRefund($order, sprintf(
            $this->l('Refund of %s sent to Zru.'),
            number_format($amount, 2, '.', '')
        ), false);
    }

    /**
     * The credit slip being created is compensated with a voucher.
     *
     * @return bool
     */
    private function isVoucherRefund()
    {
        /* Legacy order page (PrestaShop 1.7.6) */
        if (Tools::getValue('generateDiscountRefund') || Tools::getValue('generateDiscount')) {
            return true;
        }

        /* Order page of PrestaShop 1.7.7 and later */
        $cancelProduct = Tools::getValue('cancel_product');

        return is_array($cancelProduct) && !empty($cancelProduct['voucher']);
    }

    /**
     * Amount, tax included, of the credit slip just created for the order.
     *
     * @param Order $order
     * @return float
     */
    private function getLastOrderSlipAmount($order)
    {
        $slip = Db::getInstance()->getRow(
            'SELECT `total_products_tax_incl`, `total_shipping_tax_incl`
            FROM `' . _DB_PREFIX_ . 'order_slip`
            WHERE `id_order` = ' . (int) $order->id . '
            ORDER BY `id_order_slip` DESC',
            false
        );
        if (!is_array($slip)) {
            return 0.0;
        }

        return (float) Tools::ps_round(
            (float) $slip['total_products_tax_incl'] + (float) $slip['total_shipping_tax_incl'],
            2
        );
    }

    /**
     * Zru payment of an order: sale id, amount paid and amount already
     * refunded. Refunds are stored as negative payments of the same sale.
     *
     * @param Order $order
     * @return array sale_id, paid, refunded
     */
    public function getOrderPaymentTotals($order)
    {
        $totals = array('sale_id' => '', 'paid' => 0.0, 'refunded' => 0.0);

        foreach ($order->getOrderPaymentCollection() as $orderPayment) {
            $transactionId = (string) $orderPayment->transaction_id;
            if ($transactionId === '') {
                continue;
            }
            if ($totals['sale_id'] === '' && (float) $orderPayment->amount > 0) {
                $totals['sale_id'] = $transactionId;
            }
            if ($transactionId !== $totals['sale_id']) {
                continue;
            }
            if ((float) $orderPayment->amount > 0) {
                $totals['paid'] += (float) $orderPayment->amount;
            } else {
                $totals['refunded'] -= (float) $orderPayment->amount;
            }
        }

        $totals['paid'] = (float) Tools::ps_round($totals['paid'], 2);
        $totals['refunded'] = (float) Tools::ps_round($totals['refunded'], 2);

        return $totals;
    }

    /**
     * Tell the employee what happened with the refund and leave a trace in
     * the PrestaShop logs.
     *
     * @param Order $order
     * @param string $message
     * @param bool $isError
     */
    private function reportRefund($order, $message, $isError)
    {
        try {
            PrestaShopLogger::addLog('Zru: ' . $message, $isError ? 3 : 1, null, 'Order', (int) $order->id, true);
        } catch (\Exception $e) {
            /* Ignored on purpose: a logging failure must not break the credit slip */
        }

        $message = 'Zru: ' . $message;

        /* Order page of PrestaShop 1.7.7 and later (Symfony) */
        try {
            if (class_exists('\\PrestaShop\\PrestaShop\\Adapter\\SymfonyContainer')) {
                $container = \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance();
                if ($container) {
                    $session = null;
                    if ($container->has('request_stack')
                        && method_exists($container->get('request_stack'), 'getSession')) {
                        $session = $container->get('request_stack')->getSession();
                    } elseif ($container->has('session')) {
                        $session = $container->get('session');
                    }
                    if ($session) {
                        $session->getFlashBag()->add($isError ? 'error' : 'success', $message);

                        return;
                    }
                }
            }
        } catch (\Throwable $e) {
            /* Fall back to the legacy controller below */
        }

        /* Legacy order page (PrestaShop 1.7.6) */
        $controller = $this->context->controller;
        if (is_object($controller)) {
            if ($isError && isset($controller->errors) && is_array($controller->errors)) {
                $controller->errors[] = $message;
            } elseif (!$isError && isset($controller->confirmations) && is_array($controller->confirmations)) {
                $controller->confirmations[] = $message;
            }
        }
    }

    /**
     * Check if the cart currency is allowed for this module
     *
     * @param Cart $cart
     * @return bool
     */
    public function checkCurrency($cart)
    {
        $currencyOrder = new Currency($cart->id_currency);
        $currenciesModule = $this->getCurrency($cart->id_currency);

        /* Radio/default modes return a single Currency object */
        if ($currenciesModule instanceof Currency) {
            return (int) $currencyOrder->id === (int) $currenciesModule->id;
        }

        if (is_array($currenciesModule)) {
            foreach ($currenciesModule as $currencyModule) {
                if ($currencyOrder->id == $currencyModule['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check if payment is active
     *
     * @return bool
     */
    public function isPayment()
    {
        if (!$this->active) {
            return false;
        }

        if (!Configuration::get('ZRU_KEY')
            || !Configuration::get('ZRU_SECRET_KEY')
            || !Configuration::get('ZRU_TITLE')
            || !Configuration::get('ZRU_DESCRIPTION')) {
            return false;
        }

        return true;
    }
}
