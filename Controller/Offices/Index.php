<?php

namespace Oxl\Delivery\Controller\Offices;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Oxl\Delivery\Model\Offices;

/**
 * The offices of Econt for the office picker of the checkout (see Model\Offices).
 */
class Index implements HttpGetActionInterface
{
    /**
     * @var JsonFactory
     */
    private $resultJsonFactory;

    /**
     * @var Offices
     */
    private $offices;

    /**
     * @param JsonFactory $resultJsonFactory
     * @param Offices $offices
     */
    public function __construct(JsonFactory $resultJsonFactory, Offices $offices)
    {
        $this->resultJsonFactory = $resultJsonFactory;
        $this->offices = $offices;
    }

    /**
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        return $this->resultJsonFactory->create()->setData(['offices' => $this->offices->getList()]);
    }
}
