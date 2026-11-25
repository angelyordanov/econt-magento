<?php

namespace Oxl\Delivery\Model\Carrier;

use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;

/**
 * Custom shipping model
 */
class Shippingmodule extends AbstractCarrier implements CarrierInterface
{
    /**
     * @var string
     */
    protected $_code = 'econtdelivery';// phpcs:ignore

    /**
     * @var \Magento\Shipping\Model\Rate\ResultFactory
     */
    private $rateResultFactory;

    /**
     * @var \Magento\Quote\Model\Quote\Address\RateResult\MethodFactory
     */
    private $rateMethodFactory;

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Oxl\Delivery\Helper\Data
     */
    private $helper;

    /**
     * @var \Oxl\Delivery\Model\ShopShipping
     */
    private $shopShipping;

    /**
     * @var \Magento\Shipping\Model\Tracking\Result\StatusFactory
     */
    private $trackStatusFactory;

    /**
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory $rateErrorFactory
     * @param \Psr\Log\LoggerInterface $logger
     * @param \Magento\Shipping\Model\Rate\ResultFactory $rateResultFactory
     * @param \Magento\Quote\Model\Quote\Address\RateResult\MethodFactory $rateMethodFactory
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Oxl\Delivery\Helper\Data $helper
     * @param \Oxl\Delivery\Model\ShopShipping $shopShipping
     * @param \Magento\Shipping\Model\Tracking\Result\StatusFactory $trackStatusFactory
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory $rateErrorFactory,
        \Psr\Log\LoggerInterface $logger,
        \Magento\Shipping\Model\Rate\ResultFactory $rateResultFactory,
        \Magento\Quote\Model\Quote\Address\RateResult\MethodFactory $rateMethodFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Oxl\Delivery\Helper\Data $helper,
        \Oxl\Delivery\Model\ShopShipping $shopShipping,
        \Magento\Shipping\Model\Tracking\Result\StatusFactory $trackStatusFactory,
        array $data = []
    ) {
        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);

        $this->rateResultFactory = $rateResultFactory;
        $this->rateMethodFactory = $rateMethodFactory;
        $this->checkoutSession = $checkoutSession;
        $this->helper = $helper;
        $this->shopShipping = $shopShipping;
        $this->trackStatusFactory = $trackStatusFactory;
    }

    /**
     * Custom Shipping Rates Collector
     *
     * @param RateRequest $request
     * @return \Magento\Shipping\Model\Rate\Result|bool
     */
    public function collectRates(RateRequest $request)
    {
        if (!$this->getConfigFlag('active')) {
            return false;
        }

        // The price comes from the Econt server for the customer info id from the Econt form, not from the prices
        // that the browser sends. Until the customer confirms the form, or if Econt gives no price, it is 0 and the
        // order is not placed (Observer\CheckShippingPrice).
        // The quote of the rate request; the checkout session may have another one in a REST request
        $items = $request->getAllItems();
        $quote = $items ? reset($items)->getQuote() : $this->checkoutSession->getQuote();

        // The price of the shop, when it sets one: known before the Econt form, the same for every payment method
        $itemsTotal = $this->helper->getQuoteItemsTotal($quote);
        $price = $this->shopShipping->getPrice($itemsTotal, $quote->getStoreId());

        // With the price of the shop Econt delivers to an office of the office picker, and those are in Bulgaria:
        // the method is not offered for an address in another country, whose tax the totals would get
        if ($price !== null && $request->getDestCountryId() && $request->getDestCountryId() !== 'BG') {
            return false;
        }

        if ($price === null) {
            $price = $this->helper->getQuoteShippingCost(
                $this->checkoutSession,
                $quote,
                $itemsTotal,
                $request->getPackageWeight()
            ) ?? 0;
        }

        /** @var \Magento\Shipping\Model\Rate\Result $result */
        $result = $this->rateResultFactory->create();

        /** @var \Magento\Quote\Model\Quote\Address\RateResult\Method $method */
        $method = $this->rateMethodFactory->create();

        $method->setCarrier($this->_code);
        $method->setCarrierTitle($this->getConfigData('title'));

        $method->setMethod($this->_code);
        $method->setMethodTitle($this->getConfigData('name'));

        // $shippingCost = (float)$this->getConfigData('shipping_cost');
        $shippingCost = $price;

        $method->setPrice($shippingCost);
        $method->setCost($shippingCost);

        $result->append($method);

        return $result;
    }

    /**
     * The tracking numbers of the carrier lead to the tracking page of Econt: Magento then offers the carrier for
     * a tracking number of a shipment and links the number in the e-mails and in the account of the customer.
     *
     * @return bool
     */
    public function isTrackingAvailable()
    {
        return true;
    }

    /**
     * @param string $number
     * @return \Magento\Shipping\Model\Tracking\Result\Status
     */
    public function getTrackingInfo($number)
    {
        $status = $this->trackStatusFactory->create();
        $status->setCarrier($this->_code);
        $status->setCarrierTitle($this->getConfigData('title'));
        $status->setTracking($number);
        $status->setUrl('https://www.econt.com/services/track-shipment/' . rawurlencode((string)$number));

        return $status;
    }

    /**
     * Get allowed shipping methods
     *
     * @return array
     */
    public function getAllowedMethods()
    {
        return [$this->_code => $this->getConfigData('name')];
    }
}
