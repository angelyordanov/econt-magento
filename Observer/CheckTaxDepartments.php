<?php

namespace Oxl\Delivery\Observer;

use Magento\Framework\Exception\LocalizedException;
use Magento\OfflinePayments\Model\Cashondelivery;
use Oxl\Delivery\Helper\Order;
use Psr\Log\LoggerInterface;

/**
 * Online sales without a cash register: Econt issues the receipt of an order with cash on delivery from its rows and
 * takes the tax group of each row from its department. An order that Econt would refuse or register with a wrong tax
 * is not placed at all (see Helper\Order::getCashOnDeliveryProblems).
 */
class CheckTaxDepartments implements \Magento\Framework\Event\ObserverInterface
{
    /**
     * @var Order
     */
    protected $helper;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @param Order $helper
     * @param LoggerInterface $logger
     */
    public function __construct(Order $helper, LoggerInterface $logger)
    {
        $this->helper = $helper;
        $this->logger = $logger;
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

        if (!$order || !$quote || strpos((string)$order->getShippingMethod(), 'econtdelivery_') !== 0) {
            return;
        }

        if ($quote->getPayment()->getMethod() !== Cashondelivery::PAYMENT_METHOD_CASHONDELIVERY_CODE) {
            return;
        }

        $problems = $this->helper->getCashOnDeliveryProblems(
            $quote->getAllVisibleItems(),
            $this->helper->getShopShipping($quote->getShippingAddress(), $quote->getStoreId())
        );
        if ($problems) {
            $this->logger->critical(sprintf(
                'Econt: the order of quote %s with cash on delivery is refused: %s. '
                . 'See the settings of the carrier (Tax Rate Departments).',
                $quote->getId(),
                implode('; ', $problems)
            ));

            throw new LocalizedException(
                __('We cannot take this order with cash on delivery at the moment. Please contact us.')
            );
        }
    }
}
