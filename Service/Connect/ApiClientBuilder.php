<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Connect;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\PackageInfo;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\Connect\ConnectClient;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Registry\Hosts;

/**
 * Builds an XPay API client for an explicit key: the one stored in configuration (through
 * {@see \XPayEG\Payment\Model\ApiClientFactory}), a freshly delivered Connect key still being
 * validated, or a key that has already been replaced and is only needed one more time to retire
 * its own webhook endpoint. It also builds the OAuth client, which needs the same user agent but
 * authenticates with nothing at all, so it cannot be constructed by dependency injection any more
 * than the keyed API client can.
 */
class ApiClientBuilder
{
    private const MODULE_NAME = 'XPayEG_Payment';

    private const FALLBACK_VERSION = '0.0.0';

    private HttpTransportInterface $transport;

    private EventSinkInterface $eventSink;

    private StoreManagerInterface $storeManager;

    private PackageInfo $packageInfo;

    private Config $config;

    public function __construct(
        HttpTransportInterface $transport,
        EventSinkInterface $eventSink,
        StoreManagerInterface $storeManager,
        PackageInfo $packageInfo,
        Config $config
    ) {
        $this->transport = $transport;
        $this->eventSink = $eventSink;
        $this->storeManager = $storeManager;
        $this->packageInfo = $packageInfo;
        $this->config = $config;
    }

    /**
     * A client authenticated with the key it is given.
     *
     * @param string $apiKey The key to authenticate with.
     */
    public function forKey(string $apiKey): ApiClient
    {
        return new ApiClient(
            $apiKey,
            $this->transport,
            $this->eventSink,
            $this->userAgent(),
            $this->config->apiBase()
        );
    }

    /**
     * The OAuth handshake client, sharing this same store's transport, event sink and user agent.
     */
    public function connectClient(): ConnectClient
    {
        return new ConnectClient(
            $this->transport,
            $this->eventSink,
            $this->userAgent(),
            $this->config->apiBase()
        );
    }

    /**
     * The API base every call of this module goes to: production, or the staging override from
     * the deployment configuration.
     */
    public function apiBase(): string
    {
        return $this->config->apiBase();
    }

    /**
     * The OAuth issuer, derived from the same API base so the two never name different
     * environments.
     */
    public function oauthBase(): string
    {
        return Hosts::oauthBase($this->config->apiBase());
    }

    /**
     * The default store's own secure base URL, with no trailing slash: the base every URL this
     * module registers with XPay is built from.
     */
    public function defaultStoreSecureBaseUrl(): string
    {
        $store = $this->defaultStore();
        if (null === $store) {
            return '';
        }
        return rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/');
    }

    private function userAgent(): string
    {
        return 'XPay-Magento/' . $this->moduleVersion() . '; ' . $this->defaultStoreBaseUrl();
    }

    private function moduleVersion(): string
    {
        $version = $this->packageInfo->getVersion(self::MODULE_NAME);
        return '' !== $version ? $version : self::FALLBACK_VERSION;
    }

    private function defaultStoreBaseUrl(): string
    {
        $store = $this->defaultStore();
        return null !== $store ? rtrim((string) $store->getBaseUrl(), '/') : '';
    }

    private function defaultStore(): ?StoreInterface
    {
        try {
            $store = $this->storeManager->getDefaultStoreView();
            if (null === $store) {
                $store = $this->firstStore();
            }
        } catch (NoSuchEntityException $exception) {
            $store = null;
        }
        return $store;
    }

    private function firstStore(): ?StoreInterface
    {
        foreach ($this->storeManager->getStores() as $store) {
            return $store;
        }
        return null;
    }
}
