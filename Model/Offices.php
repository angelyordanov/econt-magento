<?php

namespace Oxl\Delivery\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Oxl\Delivery\Helper\Data;
use Psr\Log\LoggerInterface;

/**
 * The offices and the Econtomats (APS) of Econt in Bulgaria, for the office picker of the checkout: when the shop
 * sets the shipping price itself (Model\ShopShipping), the customer chooses the office in the page of the shop and
 * not in the form of Econt.
 *
 * The list is the public nomenclature of Econt, which needs no account. It is kept in the cache for a day. A second
 * copy without a lifetime is used while Econt does not answer.
 */
class Offices
{
    public const REAL_URL = 'https://ee.econt.com/services/Nomenclatures/NomenclaturesService.getOffices.json';

    public const DEMO_URL = 'https://demo.econt.com/ee/services/Nomenclatures/NomenclaturesService.getOffices.json';

    public const REAL_LOCATOR_URL = 'https://officelocator.econt.com';

    public const DEMO_LOCATOR_URL = 'https://staging.officelocator.econt.com';

    private const COUNTRY = 'BGR';

    private const CACHE_KEY = 'oxl_delivery_offices_';

    private const CACHE_LIFETIME = 86400;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var ClientInterface
     */
    private $client;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var Data
     */
    private $helper;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var array|null
     */
    private $offices;

    /**
     * @param CacheInterface $cache
     * @param ClientInterface $client
     * @param Json $json
     * @param Data $helper
     * @param LoggerInterface $logger
     */
    public function __construct(
        CacheInterface $cache,
        ClientInterface $client,
        Json $json,
        Data $helper,
        LoggerInterface $logger
    ) {
        $this->cache = $cache;
        $this->client = $client;
        $this->json = $json;
        $this->helper = $helper;
        $this->logger = $logger;
    }

    /**
     * @return array [['code' => string, 'name' => string, 'aps' => bool, 'city_id' => int, 'city' => string,
     *     'post_code' => string, 'address' => string], ...]; empty when Econt has never answered
     */
    public function getList()
    {
        if ($this->offices !== null) {
            return $this->offices;
        }

        $key = self::CACHE_KEY . ($this->helper->isDemo() ? 'demo' : 'real');
        $offices = $this->read($key);
        if (!$offices) {
            $offices = $this->fetch();
            if ($offices) {
                $data = $this->json->serialize($offices);
                $this->cache->save($data, $key, [], self::CACHE_LIFETIME);
                $this->cache->save($data, $key . '_backup');
            } else {
                $offices = $this->read($key . '_backup');
            }
        }

        return $this->offices = $offices;
    }

    /**
     * @param string|null $code
     * @return array|null the office (see getList) or null when there is no office with this code
     */
    public function get($code)
    {
        $code = trim((string)$code);
        if ($code === '') {
            return null;
        }

        foreach ($this->getList() as $office) {
            if ($office['code'] === $code) {
                return $office;
            }
        }

        return null;
    }

    /**
     * The office locator of Econt: a page with a map, shown in a frame, that posts the chosen office to the shop.
     *
     * @return string its origin, without a path
     */
    public function getLocatorUrl()
    {
        return $this->helper->isDemo() ? self::DEMO_LOCATOR_URL : self::REAL_LOCATOR_URL;
    }

    /**
     * @param string $key
     * @return array
     */
    private function read($key)
    {
        $data = $this->cache->load($key);
        if (!$data) {
            return [];
        }

        try {
            $offices = $this->json->unserialize($data);
        } catch (\InvalidArgumentException $ex) {
            return [];
        }

        return is_array($offices) ? $offices : [];
    }

    /**
     * @return array empty on a connection error or an unexpected answer
     */
    private function fetch()
    {
        try {
            // The client is shared with the requests that carry the key of the shop: no such header here
            $this->client->setHeaders(['Content-Type' => 'application/json']);
            $this->client->setOptions([
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT => 20
            ]);
            $this->client->post(
                $this->helper->isDemo() ? self::DEMO_URL : self::REAL_URL,
                json_encode(['countryCode' => self::COUNTRY])
            );
            $status = (int)$this->client->getStatus();
            $result = json_decode((string)$this->client->getBody(), true);
        } catch (\Exception $ex) {
            $this->logger->error('Econt: getOffices failed: ' . $ex->getMessage());
            return [];
        }

        if ($status !== 200 || !is_array($result['offices'] ?? null)) {
            $this->logger->error(sprintf('Econt: getOffices failed [%d]', $status));
            return [];
        }

        $offices = [];
        foreach ($result['offices'] as $office) {
            $city = $office['address']['city'] ?? [];
            $code = trim((string)($office['code'] ?? ''));
            if ($code === '' || ($city['country']['code3'] ?? '') !== self::COUNTRY) {
                continue;
            }

            $offices[] = [
                'code' => $code,
                'name' => trim((string)($office['name'] ?? '')),
                'aps' => !empty($office['isAPS']),
                'city_id' => (int)($city['id'] ?? 0),
                'city' => trim((string)($city['name'] ?? '')),
                'post_code' => trim((string)($city['postCode'] ?? '')),
                'address' => trim((string)($office['address']['fullAddress'] ?? ''))
            ];
        }

        return $offices;
    }
}
