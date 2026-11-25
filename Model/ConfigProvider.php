<?php

namespace Oxl\Delivery\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\LayoutInterface;

class ConfigProvider implements ConfigProviderInterface
{
    /** @var LayoutInterface  */
    protected $layout;

    /** @var array  */
    protected $blocks;

    /** @var ShopShipping */
    protected $shopShipping;

    /** @var Offices */
    protected $offices;

    /** @var UrlInterface */
    protected $url;

    /** @var Session */
    protected $checkoutSession;

    /**
     * @param LayoutInterface $layout
     * @param array $blockIds
     * @param ShopShipping|null $shopShipping
     * @param Offices|null $offices
     * @param UrlInterface|null $url
     * @param Session|null $checkoutSession
     */
    public function __construct(
        LayoutInterface $layout,
        $blockIds,
        ShopShipping $shopShipping = null,
        Offices $offices = null,
        UrlInterface $url = null,
        Session $checkoutSession = null
    ) {
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();

        $this->layout = $layout;
        $this->blocks = $this->buildBlocks($blockIds);
        $this->shopShipping = $shopShipping ?: $objectManager->get(ShopShipping::class);
        $this->offices = $offices ?: $objectManager->get(Offices::class);
        $this->url = $url ?: $objectManager->get(UrlInterface::class);
        $this->checkoutSession = $checkoutSession ?: $objectManager->get(Session::class);
    }
    
    /**
     * Build blocks
     *
     * @param array $blockIds
     * @return array
     */
    public function buildBlocks($blockIds)
    {
        $blocks = [];
        foreach ($blockIds as $blockName => $blockId) {
            $blocks[$blockName] = $this->constructBlock($blockId);
        }
        return $blocks;
    }

    /**
     * Construct block by its ID
     *
     * @param string $blockId
     * @return string
     */
    public function constructBlock($blockId)
    {
        $block = $this->layout->createBlock(\Magento\Cms\Block\Block::class)
                 ->setBlockId($blockId)->toHtml();
        return $block;
    }

    /**
     * Retrieve associative array of checkout configuration
     *
     * @return array
     */
    public function getConfig()
    {
        // econt_shop_shipping_price: the shop sets the shipping price itself, so the checkout keeps the price of
        // the carrier and does not replace it with the price from the Econt form
        $config = $this->blocks + ['econt_shop_shipping_price' => $this->shopShipping->isEnabled()];

        // econt_office_picker: with the price of the shop the customer chooses the Econt office in the page of the
        // shop (Model\Offices). "office" is the office chosen earlier in this session.
        if ($config['econt_shop_shipping_price']) {
            $config['econt_office_picker'] = [
                'offices_url' => $this->url->getUrl('econt/offices'),
                'set_office_url' => $this->url->getUrl('rest/V1/econt/delivery/set-office'),
                'locator_url' => $this->offices->getLocatorUrl(),
                'office' => (string)$this->checkoutSession->getEcontOfficeCode()
            ];
        }

        return $config;
    }
}
