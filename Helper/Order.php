<?php

namespace Oxl\Delivery\Helper;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\OfflinePayments\Model\Cashondelivery;
use Oxl\Delivery\Model\Offices;
use Oxl\Delivery\Model\OxlDeliveryFactory;
use Oxl\Delivery\Model\ShopShipping;
use Oxl\Delivery\Model\TaxDepartments;

class Order extends \Magento\Framework\App\Helper\AbstractHelper
{
    public const OFFICE_CODE = 'econt_office_code';

    public const CUSTOMER_INFO_ID = 'econt_customer_info_id';

    /**
     * In kg
     */
    private const SHIPPING_WEIGHT = 0.001;

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Oxl\Delivery\Model\OxlDelivery
     */
    protected $oxlDeliveryFactory;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    protected $messageManager;

    /**
     * @var \Magento\Framework\HTTP\ClientInterface
     */
    protected $client;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var \Oxl\Delivery\Model\TaxDepartments
     */
    protected $taxDepartments;

    /**
     * @var \Oxl\Delivery\Model\ShopShipping
     */
    protected $shopShipping;

    /**
     * @var \Oxl\Delivery\Model\Offices
     */
    protected $offices;

    /**
     * Get the module config data
     *
     * @param \Magento\Framework\App\Helper\Context $context
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Oxl\Delivery\Model\OxlDeliveryFactory $oxldelivery
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     * @param \Magento\Framework\HTTP\ClientInterface $client
     * @param \Oxl\Delivery\Model\TaxDepartments $taxDepartments
     * @param \Oxl\Delivery\Model\ShopShipping $shopShipping
     * @param \Oxl\Delivery\Model\Offices $offices
     */
    public function __construct(
        Context $context,
        Session $checkoutSession,
        OxlDeliveryFactory $oxldelivery,
        ManagerInterface $messageManager,
        ClientInterface $client,
        TaxDepartments $taxDepartments,
        ShopShipping $shopShipping,
        Offices $offices
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->oxlDeliveryFactory = $oxldelivery->create();
        $this->messageManager = $messageManager;
        $this->client = $client;
        $this->logger = $context->getLogger();
        $this->taxDepartments = $taxDepartments;
        $this->shopShipping = $shopShipping;
        $this->offices = $offices;
        parent::__construct($context);
    }
    /**
     * If there is an order in Econt syste, it will be updated. If not - will be created.
     *
     * @param int $order If there is a order in our system, the order_id will be used.
     * @param bool $get_new_price If this is set to true, will send another request to Econt service
     * in order to fetch the order price. This is used in admin dashboard to recalculate shipping
     *
     * @return string - the new price
     * @return bool - false - to finish the execution
     */
    public function syncOrder($order = null, $get_new_price = false)
    {
        try {
            if ($order === null) {
                return false;
            }
            
            if (is_int($order)) {
                $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
                $order = $objectManager->create(\Magento\Sales\Api\Data\OrderInterface::class)->load((int)($order));
            }
            
            if ($order->getShippingMethod() != 'econtdelivery_econtdelivery') {
                return false;
            }

            $isCod = $order->getPayment()->getMethod() === Cashondelivery::PAYMENT_METHOD_CASHONDELIVERY_CODE;

            $data = [
                'id' => '',
                'orderNumber' => (string)$order->getIncrementId(),
                'status' => $order->getStatus(),
                'orderTime' => '',
                'cod' =>  $isCod? true : '',
                'partialDelivery' => '',
                'currency' => $order->getOrderCurrencyCode(),
                // Printed on the waybill, where the shop finds the parcel's order by it. In Bulgarian whatever the
                // locale of the request: an order created in the admin is sent in the language of the admin.
                'shipmentDescription' => 'Поръчка ' . $order->getIncrementId(),
                'shipmentNumber' => '',
                'customerInfo' => $this->getCustomerInfo($order),
                'items' => [
                    
                ],
                "packCount" => null,
                "receiverShareAmount" => null
            ];

            // The shipping that the shop charges itself is part of the cash on delivery, so it is a row for Econt
            $shipping = $isCod ? $this->getShopShipping($order, $order->getStoreId()) : null;
            $problems = $isCod ? $this->getCashOnDeliveryProblems($order->getAllVisibleItems(), $shipping) : [];
            if ($problems) {
                $message = implode('; ', $problems);
                $this->logger->critical('Econt: order ' . $order->getIncrementId() . ' was not sent, ' . $message);
                $this->addOrderComment($order, __('Econt: the order was not sent. %1', $message));
                return false;
            }

            $taxDepartments = $this->getTaxDepartments()['departments'];

            foreach ($order->getAllVisibleItems() as $item) {
                $weight = floatval($item->getWeight());
                $quantity = $this->getItemQuantity($item);

                $department = $this->getDepartment($taxDepartments, $item->getTaxPercent());

                foreach ($this->splitToWholeCents($this->getItemTotal($item), $quantity) as $part) {
                    $orderItem = [
                        'name' => $item->getName(),
                        'SKU' => $item->getSku(),
                        'URL' => '',
                        'count' => $part['count'],
                        'hideCount' => '',
                        'totalPrice' => $part['total'],
                        'totalWeight' => $weight * $part['count']
                    ];
                    if ($department !== null) {
                        $orderItem['alternativeDepartment'] = $department;
                    }

                    array_push($data['items'], $orderItem);
                }
            }

            if ($shipping) {
                $shippingItem = [
                    'name' => (string)__('Shipping'),
                    'SKU' => '',
                    'URL' => '',
                    'count' => 1,
                    'hideCount' => 1,
                    'totalPrice' => $shipping['total'],
                    'totalWeight' => 0
                ];
                $department = $this->getDepartment($taxDepartments, $shipping['tax_percent']);
                if ($department !== null) {
                    $shippingItem['alternativeDepartment'] = $department;
                }

                array_push($data['items'], $this->moveWeightToShipping($data['items'], $shippingItem));
            }

            if ($order->getTotalItemCount() > 1 && $data['cod']) {
                $data['partialDelivery'] = true;
            }

            $url = $this->oxlDeliveryFactory->getEcontCustomerInfoUrl() . 'services/OrdersService.updateOrder.json';
            $headers = [
                'Content-Type' => 'application/json',
                'Authorization' => $this->oxlDeliveryFactory->getPrivateKey()
            ];
            $payload = json_encode($data);
            $this->client->setHeaders($headers);
            $this->client->setOptions([
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT => 6
            ]);
            $this->client->post($url, $payload);

            $res = $this->client->getBody();
            $response = json_decode($res, true);

            // Econt returns an error as an object with a type and a message, e.g. ExAccessDenied for a wrong key
            if (!is_array($response) || array_key_exists('type', $response)) {
                $message = is_array($response) ? ($response['type'] . ': ' . ($response['message'] ?? '')) : (string)$res;
                $this->logger->error('Econt: updateOrder failed. ' . $message);
                $this->addOrderComment($order, __('Econt: the order was not sent. %1', $message));
            }

            $this->checkoutSession->unsEcontShippingPriceCod();
        } catch (\Exception $ex) {
            $this->logger->error($ex->getMessage());
            $this->messageManager->addErrorMessage($ex->getMessage());
            if (is_object($order)) {
                $this->addOrderComment($order, __('Econt: the order was not sent. %1', $ex->getMessage()));
            }
            return false;
        }
    }

    /**
     * Keeps with the order where Econt delivers it: the office of the office picker or the customer info id of the
     * Econt form. It is in the additional information of the payment, which is saved with the order and needs no
     * column of its own.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $key OFFICE_CODE or CUSTOMER_INFO_ID
     * @param string $value
     * @return void
     */
    public function setDeliveryData($order, $key, $value)
    {
        if ($order->getPayment()) {
            $order->getPayment()->setAdditionalInformation($key, (string)$value);
        }
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @param string $key OFFICE_CODE or CUSTOMER_INFO_ID
     * @return string|null
     */
    public function getDeliveryData($order, $key)
    {
        return $order->getPayment() ? $order->getPayment()->getAdditionalInformation($key) : null;
    }

    /**
     * Who gets the shipment and where. With the price of the shop (Model\ShopShipping) it is the customer of the
     * order and the office of the office picker; otherwise the customer info of the confirmed Econt form.
     * Both are taken from the order, where the checkout has left them (Observer\CheckOffice,
     * Observer\CheckShippingPrice), and not from the session of whoever sends the order.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array
     */
    public function getCustomerInfo($order)
    {
        $info = [
            'id' => '',
            'name' => '',
            'face' => '',
            'phone' => '',
            'email' => '',
            'countryCode' => '',
            'cityName' => '',
            'postCode' => '',
            'officeCode' => '',
            'zipCode' => '',
            'address' => '',
            'priorityFrom' => '',
            'priorityTo' => ''
        ];

        $office = $this->offices->get($this->getDeliveryData($order, self::OFFICE_CODE));
        $address = $order->getShippingAddress();
        if (!$office || !$address) {
            $info['id'] = (string)$this->getDeliveryData($order, self::CUSTOMER_INFO_ID);

            return $info;
        }

        $person = trim($address->getFirstname() . ' ' . $address->getLastname());
        $company = trim((string)$address->getCompany());

        // The contact person always: Econt takes some names for a company (a name with "ООД", "ЕТ" ..., or the name
        // of one of its company clients) and then refuses the order without one ("За юридическо лице,
        // задължително се попълва упълномощено лице.")
        $info['name'] = $company !== '' ? $company : $person;
        $info['face'] = $person;
        $info['phone'] = (string)$address->getTelephone();
        $info['email'] = (string)($order->getCustomerEmail() ?: $address->getEmail());
        $info['countryCode'] = 'BGR';
        $info['cityName'] = $office['city'];
        $info['postCode'] = $office['post_code'];
        $info['officeCode'] = $office['code'];

        return $info;
    }

    /**
     * What the customer pays for the row: with tax and after the cart discount.
     *
     * @param \Magento\Sales\Model\Order\Item|\Magento\Quote\Model\Quote\Item $item
     * @return float
     */
    private function getItemTotal($item)
    {
        return round(
            (float)$item->getRowTotal()
            + (float)$item->getTaxAmount()
            + (float)$item->getDiscountTaxCompensationAmount()
            - (float)$item->getDiscountAmount(),
            2
        );
    }

    /**
     * @param \Magento\Sales\Model\Order\Item|\Magento\Quote\Model\Quote\Item $item
     * @return int
     */
    private function getItemQuantity($item)
    {
        return (int)($item->getQtyOrdered() ?? $item->getQty());
    }

    /**
     * Econt takes the total of a row and refuses it when the price of one piece is not in whole cents
     * ("Сумата на НП по опис и сбора от редовете в описа не може да се разминават"). Such a row, e.g. 7 pieces for
     * 10.94 after a cart discount, goes as two rows with the same total: 6 x 1.56 and 1 x 1.58.
     *
     * @param float $total
     * @param int $quantity
     * @return array [['count' => int, 'total' => float], ...]
     */
    private function splitToWholeCents($total, $quantity)
    {
        $cents = (int)round($total * 100);
        if ($quantity <= 1 || $cents % $quantity === 0) {
            return [['count' => $quantity, 'total' => $cents / 100]];
        }

        $unit = (int)round($cents / $quantity);
        $rest = $cents - $unit * ($quantity - 1);
        if ($rest < 0) {
            $unit = intdiv($cents, $quantity);
            $rest = $cents - $unit * ($quantity - 1);
        }

        return [
            ['count' => $quantity - 1, 'total' => $unit * ($quantity - 1) / 100],
            ['count' => 1, 'total' => $rest / 100]
        ];
    }

    /**
     * @return array see TaxDepartments::parse
     */
    private function getTaxDepartments()
    {
        return $this->taxDepartments->parse($this->scopeConfig->getValue('carriers/econtdelivery/tax_departments'));
    }

    /**
     * Econt's waybill form refuses a row without a weight ("Моля, въведете тегло."), and the shipping has none.
     * It gets a gram from the heaviest row, so the weight of the parcel, which Econt prices, stays the same.
     *
     * @param array $items the rows of the products, the heaviest one is changed
     * @param array $shippingItem
     * @return array the row of the shipping
     */
    private function moveWeightToShipping(array &$items, array $shippingItem)
    {
        $heaviest = null;
        foreach ($items as $index => $item) {
            if ($heaviest === null || $item['totalWeight'] > $items[$heaviest]['totalWeight']) {
                $heaviest = $index;
            }
        }

        if ($heaviest !== null && $items[$heaviest]['totalWeight'] > self::SHIPPING_WEIGHT) {
            $items[$heaviest]['totalWeight'] = round($items[$heaviest]['totalWeight'] - self::SHIPPING_WEIGHT, 3);
            $shippingItem['totalWeight'] = self::SHIPPING_WEIGHT;
        }

        return $shippingItem;
    }

    /**
     * @param array $departments
     * @param float|string|null $taxPercent
     * @return string|null null for the main tax group
     */
    private function getDepartment($departments, $taxPercent)
    {
        if ($taxPercent === null) {
            return null;
        }

        $department = $departments[$this->taxDepartments->formatTaxPercent($taxPercent)] ?? '';

        return $department === '' ? null : $department;
    }

    /**
     * The shipping that the shop charges the customer itself (Model\ShopShipping): what the customer pays for it,
     * with tax, and its tax rate. Econt adds nothing for the shipping in this case, so with cash on delivery it is
     * a row of the order, with the department of its tax rate.
     *
     * The tax rate is taken from the amounts. The tax of the shipping is rounded together with the rows of the
     * order, so 3.33 + 0.66 for a price of 3.99 gives 19.82%: the rate of the table within half a percent is taken.
     *
     * @param \Magento\Sales\Model\Order|\Magento\Quote\Model\Quote\Address $source an order or a shipping address
     * @param int|string|null $storeId
     * @return array|null ['total' => float, 'tax_percent' => string] or null when there is no such shipping
     */
    public function getShopShipping($source, $storeId = null)
    {
        if (!$this->shopShipping->isEnabled($storeId)) {
            return null;
        }

        $amount = (float)$source->getShippingAmount();
        $tax = (float)$source->getShippingTaxAmount();
        $inclTax = $source->getShippingInclTax() !== null ? (float)$source->getShippingInclTax() : $amount + $tax;
        $total = round($inclTax - (float)$source->getShippingDiscountAmount(), 2);
        if ($total <= 0) {
            return null;
        }

        $taxPercent = $amount > 0 ? $tax / $amount * 100 : 0;
        foreach (array_keys($this->getTaxDepartments()['departments']) as $listed) {
            if (abs((float)$listed - $taxPercent) <= 0.5) {
                $taxPercent = (float)$listed;
                break;
            }
        }

        return ['total' => $total, 'tax_percent' => $this->taxDepartments->formatTaxPercent($taxPercent)];
    }

    /**
     * Why an order with these items cannot go to Econt with cash on delivery. Econt issues the receipt of such an
     * order from its rows, so a row that would get a wrong tax group or that Econt refuses must stop the order:
     * - the table with the departments is broken;
     * - an item has a tax rate without a row in the table, or no tax rate at all (e.g. a bundle with a dynamic
     *   price). Econt would register it in the main tax group. Not checked while the table is empty: the shop
     *   sells without the departments;
     * - the total of a row is less than a cent for each piece (3 pieces for 0.02), so it cannot go as rows with
     *   a price in whole cents.
     *
     * @param iterable $items quote or order items
     * @param array|null $shipping the shipping that the shop charges itself (getShopShipping)
     * @return string[] empty when the order is fine
     */
    public function getCashOnDeliveryProblems($items, $shipping = null)
    {
        $config = $this->getTaxDepartments();
        $problems = [];
        foreach ($config['errors'] as $error) {
            $problems[] = 'the setting "Tax Rate Departments" is wrong: ' . $error;
        }

        foreach ($items as $item) {
            $name = '"' . $item->getSku() . '"';

            if ($config['departments']) {
                $taxPercent = $item->getTaxPercent();
                if ($taxPercent === null) {
                    $problems[] = 'the item ' . $name . ' has no tax rate';
                } else {
                    $taxPercent = $this->taxDepartments->formatTaxPercent($taxPercent);
                    if (!array_key_exists($taxPercent, $config['departments'])) {
                        $problems[] = 'no department for the tax rate ' . $taxPercent . '% of the item ' . $name;
                    }
                }
            }

            $cents = (int)round($this->getItemTotal($item) * 100);
            $quantity = $this->getItemQuantity($item);
            if ($cents < 0 || ($cents > 0 && $cents < $quantity)) {
                $problems[] = 'the total ' . number_format($cents / 100, 2, '.', '') . ' of ' . $quantity
                    . ' pieces of the item ' . $name . ' cannot be split in whole cents';
            }
        }

        if ($shipping && $config['departments']
            && !array_key_exists($shipping['tax_percent'], $config['departments'])
        ) {
            $problems[] = 'no department for the tax rate ' . $shipping['tax_percent'] . '% of the shipping';
        }

        return array_values(array_unique($problems));
    }

    /**
     * Leaves the failure in the order history, so it is seen in the admin and not only in the log.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param \Magento\Framework\Phrase|string $comment
     * @return void
     */
    private function addOrderComment($order, $comment)
    {
        try {
            if ($order->getId()) {
                $order->addCommentToStatusHistory((string)$comment)->save();
            }
        } catch (\Exception $ex) {
            $this->logger->error($ex->getMessage());
        }
    }
}
