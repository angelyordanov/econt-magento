<?php

namespace Oxl\Delivery\Model\Api;

use \Oxl\Delivery\Api\OxlDeliveryManagementInterface;
use \Oxl\Delivery\Model\OxlDeliveryFactory;
use \Oxl\Delivery\Helper\DataFactory;
use \Oxl\Delivery\Model\Offices;
use \Magento\Framework\Data\Form\FormKey;
use \Magento\Framework\Exception\AuthorizationException;

class OxlDeliveryManagement implements OxlDeliveryManagementInterface
{
    public const SEVERE_ERROR = 0;
    public const SUCCESS = 1;
    public const LOCAL_ERROR = 2;

    /**
     * @var \Oxl\Delivery\Model\OxlDeliveryFactory
     */
    protected $testApiFactory;

    /**
     * @var \Oxl\Delivery\Helper\Data
     */
    protected $helper;

    /**
     * @var \Oxl\Delivery\Model\Offices
     */
    protected $offices;

    /**
     * @var \Magento\Framework\Data\Form\FormKey
     */
    protected $formKey;
    
    /**
     * Constructor
     *
     * @param OxlDeliveryFactory $testApiFactory
     * @param DataFactory $data
     * @param Offices $offices
     * @param FormKey $formKey
     */
    public function __construct(
        OxlDeliveryFactory $testApiFactory,
        DataFactory $data,
        Offices $offices,
        FormKey $formKey
    ) {
        $this->testApiFactory = $testApiFactory;
        $this->helper = $data;
        $this->offices = $offices;
        $this->formKey = $formKey;
    }

    /**
     * The requests that change the checkout session are for guests too, so they are open to everyone. The form key
     * of the session keeps another site from sending them with the cookie of the customer.
     *
     * @param string|null $formKey
     * @return void
     * @throws AuthorizationException
     */
    private function checkFormKey($formKey)
    {
        if (!is_string($formKey) || $formKey === '' || !hash_equals($this->formKey->getFormKey(), $formKey)) {
            throw new AuthorizationException(__('Invalid Form Key. Please refresh the page.'));
        }
    }

    /**
     * Get iframe url.
     *
     * @api
     *
     * @return \Oxl\Delivery\Api\Data\OxlDeliveryInterface
     */
    public function getIframeData()
    {
        $model = $this->testApiFactory
                ->create();
        
        $model->prepareModel(['shop_id', 'customer_info_url']);

        return $model;
    }

    /**
     * Set payment data.
     *
     * @api
     *
     * @param string $econt_id
     * @param float $shipping_price
     * @param float $shipping_price_cod
     * @param string $form_key
     *
     * @return int status
     */
    public function setPaymentData(
        $econt_id = null,
        $shipping_price = null,
        $shipping_price_cod = null,
        $form_key = null
    ) {
        $this->checkFormKey($form_key);

        $model = $this->testApiFactory->create();
        if (! $econt_id) {
            return self::SEVERE_ERROR;
        }

        // Only the customer info id of the confirmed Econt form is kept. The prices come from the Econt server
        // (Helper\Data::getQuoteShippingCost), so the prices in the request are not used. The form keeps its id when
        // the customer changes the address in it, so the prices for the id are asked again.
        $model->getCheckoutSession()->setEcontId($econt_id);
        $model->getCheckoutSession()->setEcontServerPrices(null);

        return self::SUCCESS;
    }

    /**
     * Keeps the Econt office that the customer chose in the office picker of the checkout.
     *
     * @api
     *
     * @param string $office_code
     * @param string $form_key
     *
     * @return int status
     */
    public function setOffice($office_code = null, $form_key = null)
    {
        $this->checkFormKey($form_key);

        $office = $this->offices->get($office_code);
        $this->testApiFactory->create()->getCheckoutSession()->setEcontOfficeCode($office ? $office['code'] : null);

        return $office ? self::SUCCESS : self::LOCAL_ERROR;
    }
}
