<?php

namespace Oxl\Delivery\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Oxl\Delivery\Helper\Data;
use Psr\Log\LoggerInterface;

/**
 * The offices and the Econtomats (APS) of Econt in Bulgaria, for the office picker of the checkout: when the shop
 * sets the shipping price itself (Model\ShopShipping), the customer chooses the office in the page of the shop and
 * not in the form of Econt.
 *
 * The list is the public nomenclature of Econt, which needs no account. It is kept in the cache for a day. A second
 * copy without a lifetime is used while Econt does not answer: after a failed request Econt is not asked again for
 * a few minutes, and only one request at a time asks it, so a slow Econt does not hold every request of the shop.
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

    private const RETRY_AFTER = 300;

    private const LOCK_NAME = 'oxl_delivery_offices';

    private const TIMEOUT = 10;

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
     * @var LockManagerInterface
     */
    private $lockManager;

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
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CacheInterface $cache,
        ClientInterface $client,
        Json $json,
        Data $helper,
        LoggerInterface $logger,
        LockManagerInterface $lockManager
    ) {
        $this->lockManager = $lockManager;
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

        $mode = $this->helper->isDemo() ? 'demo' : 'real';
        $key = self::CACHE_KEY . $mode;

        $offices = $this->read($key);
        if ($offices !== null) {
            return $this->offices = $offices;
        }

        $backup = $this->read($key . '_backup') ?? [];

        // Another request is asking Econt right now: the last known list is good enough
        $lock = self::LOCK_NAME . '_' . $mode;
        if (!$this->lockManager->lock($lock, 0)) {
            return $backup;
        }

        try {
            $offices = $this->fetch();
            if ($offices) {
                $data = $this->json->serialize($offices);
                $this->cache->save($data, $key, [], self::CACHE_LIFETIME);
                $this->cache->save($data, $key . '_backup');
            } else {
                // Also an empty list: the next requests wait for the retry time instead of for Econt
                $offices = $backup;
                $this->cache->save($this->json->serialize($offices), $key, [], self::RETRY_AFTER);
            }
        } finally {
            $this->lockManager->unlock($lock);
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
     * @return array|null null when the cache has no such entry
     */
    private function read($key)
    {
        $data = $this->cache->load($key);
        if (!is_string($data) || $data === '') {
            return null;
        }

        try {
            $offices = $this->json->unserialize($data);
        } catch (\InvalidArgumentException $ex) {
            return null;
        }

        return is_array($offices) ? $offices : null;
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
                CURLOPT_TIMEOUT => self::TIMEOUT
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

            // Some offices take only post, cargo or pallets: Econt refuses a waybill of the shop to them
            // ("Невалиден обслужващ офис. Допустими офиси за този тип пратка са ...")
            if (!in_array('courier', (array)($office['shipmentTypes'] ?? []), true)) {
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
