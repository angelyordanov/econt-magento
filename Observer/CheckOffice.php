<?php

namespace Oxl\Delivery\Observer;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Oxl\Delivery\Helper\Data;
use Oxl\Delivery\Helper\Order;
use Oxl\Delivery\Model\Offices;
use Oxl\Delivery\Model\ShopShipping;

/**
 * With the price of the shop (Model\ShopShipping) the customer chooses the Econt office in the office picker of the
 * checkout. No order is placed without an office of the list, so nothing goes to an address. The office becomes the
 * shipping address of the order, whatever the checkout has sent as street and city.
 */
class CheckOffice implements \Magento\Framework\Event\ObserverInterface
{
    private const COUNTRY = 'BG';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Session
     */
    private $checkoutSession;

    /**
     * @var ShopShipping
     */
    private $shopShipping;

    /**
     * @var Offices
     */
    private $offices;

    /**
     * @var Order
     */
    private $orderHelper;

    /**
     * @var Data
     */
    private $helper;

    /**
     * @param Session $checkoutSession
     * @param ShopShipping $shopShipping
     * @param Offices $offices
     * @param Order $orderHelper
     * @param Data $helper
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        Session $checkoutSession,
        ShopShipping $shopShipping,
        Offices $offices,
        Order $orderHelper,
        Data $helper,
        ScopeConfigInterface $scopeConfig
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->checkoutSession = $checkoutSession;
        $this->shopShipping = $shopShipping;
        $this->offices = $offices;
        $this->orderHelper = $orderHelper;
        $this->helper = $helper;
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     * @throws LocalizedException
     */
    public function execute(\Magento\Framework\Event\Observer $observer)
    {
        $order = $observer->getEvent()->getOrder();
        $quote = $observer->getEvent()->getQuote();

        if (!$order || !$quote || strpos((string)$order->getShippingMethod(), 'econtdelivery_') !== 0
            || !$this->shopShipping->isEnabled($order->getStoreId())
        ) {
            return;
        }

        $office = $this->offices->get($this->checkoutSession->getEcontOfficeCode());
        $address = $order->getShippingAddress();
        if (!$office || !$address) {
            throw new LocalizedException(__('Please choose an Econt office or Econtomat.'));
        }

        // The totals of the quote are calculated for the address that the checkout has sent. The office is in
        // Bulgaria, so an address in another country would leave the order with the tax of that country.
        $taxAddress = $this->scopeConfig->getValue(
            'tax/calculation/based_on',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        ) === 'billing' ? $quote->getBillingAddress() : $quote->getShippingAddress();
        if ($quote->getShippingAddress()->getCountryId() !== self::COUNTRY
            || $taxAddress->getCountryId() !== self::COUNTRY
        ) {
            throw new LocalizedException(
                __('Econt delivers to an office in Bulgaria only. Please choose Bulgaria as the country.')
            );
        }

        // Kept with the order: it is sent to Econt from the order (Helper\Order::getCustomerInfo)
        $this->orderHelper->setDeliveryData($order, Order::OFFICE_CODE, $office['code']);

        $address->setStreet(mb_substr($office['code'] . ' - ' . $office['name'] . ', ' . $office['address'], 0, 255));
        $address->setCity($office['city']);
        $address->setPostcode($office['post_code']);
        $address->setCountryId(self::COUNTRY);

        $problem = $this->helper->getCustomerInfoProblem(
            array_filter($this->orderHelper->getCustomerInfo($order), function ($value) {
                return $value !== null && $value !== '';
            }),
            (string)$order->getOrderCurrencyCode()
        );
        if ($problem !== null) {
            throw new LocalizedException(__('Econt does not accept the delivery: %1', $problem));
        }
    }
}
