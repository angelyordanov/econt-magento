<?php

namespace Oxl\Delivery\Observer;

use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Oxl\Delivery\Helper\Data;
use Oxl\Delivery\Model\ShopShipping;

class CheckShippingPrice implements \Magento\Framework\Event\ObserverInterface
{
    /**
     * @var \Oxl\Delivery\Helper\Data
     */
    protected $helper;

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Oxl\Delivery\Model\ShopShipping
     */
    protected $shopShipping;

    /**
     * Constructor
     *
     * @param \Oxl\Delivery\Helper\Data $helper
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Oxl\Delivery\Model\ShopShipping $shopShipping
     */
    public function __construct(Data $helper, Session $checkoutSession, ShopShipping $shopShipping)
    {
        $this->helper = $helper;
        $this->checkoutSession = $checkoutSession;
        $this->shopShipping = $shopShipping;
    }

    /**
     * Before the order is placed, asks Econt for the shipping price again without the cache: the Econt form keeps its
     * customer info id when the customer changes the address in it. The order is not placed without a price from
     * Econt or with another price; the new price is in the session for the next calculation of the shipping.
     *
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function execute(\Magento\Framework\Event\Observer $observer)
    {
        $order = $observer->getEvent()->getOrder();
        $quote = $observer->getEvent()->getQuote();

        if (!$order || !$quote || strpos((string)$order->getShippingMethod(), 'econtdelivery_') !== 0) {
            return;
        }

        $address = $quote->getShippingAddress();
        $itemsTotal = $this->helper->getQuoteItemsTotal($quote);

        // With the price of the shop Econt delivers to the office of the office picker (Observer\CheckOffice).
        // Otherwise it delivers to the address of its form, so no order goes without a confirmed form.
        $cost = $this->shopShipping->getPrice($itemsTotal, $quote->getStoreId());
        if ($cost === null) {
            $customerInfoId = trim((string)$this->checkoutSession->getEcontId());
            if ($customerInfoId === '') {
                throw new LocalizedException(
                    __("You can't submit order, if shipping price is not calculated properly!")
                );
            }

            // Kept with the order: it is sent to Econt from the order (Helper\Order::getCustomerInfo)
            if ($order->getPayment()) {
                $order->getPayment()->setAdditionalInformation(\Oxl\Delivery\Helper\Order::CUSTOMER_INFO_ID, $customerInfoId);
            }
        }

        if ($cost === null) {
            $cost = $this->helper->getQuoteShippingCost(
                $this->checkoutSession,
                $quote,
                $itemsTotal,
                $address->getWeight(),
                true
            );
        }

        if ($cost === null) {
            throw new LocalizedException(__("You can't submit order, if shipping price is not calculated properly!"));
        }

        // The price of the carrier is the shipping amount of the order, or the amount with tax when the shipping
        // prices of the shop include tax
        $withTax = $this->helper->shippingPriceIncludesTax($quote->getStoreId());
        $charged = $withTax && $order->getBaseShippingInclTax() !== null
            ? (float)$order->getBaseShippingInclTax()
            : (float)$order->getBaseShippingAmount();

        if (abs($cost - $charged) >= 0.005) {
            $address->setCollectShippingRates(true);
            throw new LocalizedException(
                __('The Econt shipping price has changed. Please review the updated total and place your order again.')
            );
        }
    }
}
