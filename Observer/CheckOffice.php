<?php

namespace Oxl\Delivery\Observer;

use Magento\Checkout\Model\Session;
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
     */
    public function __construct(
        Session $checkoutSession,
        ShopShipping $shopShipping,
        Offices $offices,
        Order $orderHelper,
        Data $helper
    ) {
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

        if (!$order || strpos((string)$order->getShippingMethod(), 'econtdelivery_') !== 0
            || !$this->shopShipping->isEnabled($order->getStoreId())
        ) {
            return;
        }

        $office = $this->offices->get($this->checkoutSession->getEcontOfficeCode());
        $address = $order->getShippingAddress();
        if (!$office || !$address) {
            throw new LocalizedException(__('Please choose an Econt office or Econtomat.'));
        }

        $address->setStreet(mb_substr($office['code'] . ' - ' . $office['name'] . ', ' . $office['address'], 0, 255));
        $address->setCity($office['city']);
        $address->setPostcode($office['post_code']);
        $address->setCountryId('BG');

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
