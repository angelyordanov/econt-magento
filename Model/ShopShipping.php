<?php

namespace Oxl\Delivery\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The shipping price that the shop charges the customer itself ("Shipping Price for the Customer" in the settings of
 * the carrier), instead of the price that Econt gives.
 *
 * A fixed price in the settings of the shop at Econt is added by Econt to the cash on delivery, so Econt refuses to
 * give a price for an order without cash on delivery. With the price here the shop is set at Econt to charge the
 * customer nothing: the shipping is part of the order total for every payment method, and with cash on delivery it
 * goes to Econt as a row of the order.
 */
class ShopShipping
{
    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * @param int|string|null $storeId
     * @return bool
     */
    public function isEnabled($storeId = null)
    {
        return $this->getNumber('shop_price', $storeId) !== null;
    }

    /**
     * @param float $itemsTotal what the customer pays for the items: with tax, after the cart discount
     * @param int|string|null $storeId
     * @return float|null null when the shop does not set the price itself
     */
    public function getPrice($itemsTotal, $storeId = null)
    {
        $price = $this->getNumber('shop_price', $storeId);
        if ($price === null) {
            return null;
        }

        $freeAbove = $this->getNumber('shop_free_above', $storeId);
        if ($freeAbove !== null && round((float)$itemsTotal, 2) > $freeAbove) {
            return 0.0;
        }

        return $price;
    }

    /**
     * @param string $field
     * @param int|string|null $storeId
     * @return float|null null for an empty or wrong value
     */
    private function getNumber($field, $storeId)
    {
        $value = trim((string)$this->scopeConfig->getValue(
            'carriers/econtdelivery/' . $field,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));

        return is_numeric($value) && (float)$value >= 0 ? round((float)$value, 2) : null;
    }
}
