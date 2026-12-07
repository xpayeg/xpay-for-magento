<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use XPayEG\Payment\XPay\Registry\Hosts;

/**
 * The module's connected credentials and their derived facts. Reads go through Magento's own
 * scope config, which decrypts the three key paths on the way out because their backend model is
 * declared in config.xml; a wrong or rotated encryption key decrypts to an empty string rather
 * than raising an error, so an empty value here is always treated as "not connected", never as a
 * fault of its own.
 *
 * Values are written only through {@see CredentialWriter}; this class never writes.
 *
 * A staging environment can replace the XPay API base and the checkout SDK URL, and only through
 * the deployment configuration: the keys `xpayeg/api_base` and `xpayeg/sdk_url` in
 * `app/etc/env.php` or `app/etc/config.php`, or the environment variables
 * `MAGENTO_DC_XPAYEG__API_BASE` and `MAGENTO_DC_XPAYEG__SDK_URL`. Neither has an admin field or a
 * configuration path, because anyone who can save the Payment Methods section could otherwise
 * point the stored keys at another host.
 */
class Config
{
    public const XML_PATH_RESTRICTED_KEY = 'payment/xpayeg/restricted_key';
    public const XML_PATH_PUBLISHABLE_KEY = 'payment/xpayeg/publishable_key';
    public const XML_PATH_WEBHOOK_SECRET = 'payment/xpayeg/webhook_secret';
    public const XML_PATH_DIAGNOSTICS = 'payment/xpayeg/diagnostics';
    public const XML_PATH_COLOR_MODE = 'payment/xpayeg/color_mode';

    public const DEPLOYMENT_KEY_API_BASE = 'xpayeg/api_base';
    public const DEPLOYMENT_KEY_SDK_URL = 'xpayeg/sdk_url';

    public const PLANE_TEST = 'test';
    public const PLANE_LIVE = 'live';

    private const TEST_PREFIX = 'rk_test_';
    private const LIVE_PREFIX = 'rk_live_';

    private ScopeConfigInterface $scopeConfig;

    private Flags $flags;

    private DeploymentConfig $deploymentConfig;

    public function __construct(ScopeConfigInterface $scopeConfig, Flags $flags, DeploymentConfig $deploymentConfig)
    {
        $this->scopeConfig = $scopeConfig;
        $this->flags = $flags;
        $this->deploymentConfig = $deploymentConfig;
    }

    /**
     * The restricted key, or null when nothing is connected.
     */
    public function restrictedKey(): ?string
    {
        return $this->readSecret(self::XML_PATH_RESTRICTED_KEY);
    }

    /**
     * The publishable key, or null when nothing is connected.
     */
    public function publishableKey(): ?string
    {
        return $this->readSecret(self::XML_PATH_PUBLISHABLE_KEY);
    }

    /**
     * The webhook signing secret, or null when nothing is connected.
     */
    public function webhookSecret(): ?string
    {
        return $this->readSecret(self::XML_PATH_WEBHOOK_SECRET);
    }

    /**
     * True once a restricted key is stored, whichever plane it belongs to.
     */
    public function isConnected(): bool
    {
        return null !== $this->restrictedKey();
    }

    /**
     * The plane the stored restricted key belongs to, derived from its own prefix -- never from
     * a separate toggle that could drift out of sync with the key actually stored. Anything that
     * is not one of the two recognised prefixes, including no key at all, has no plane.
     *
     * @return self::PLANE_TEST|self::PLANE_LIVE|null
     */
    public function plane(): ?string
    {
        $key = $this->restrictedKey();
        if (null === $key) {
            return null;
        }
        if (0 === strpos($key, self::TEST_PREFIX)) {
            return self::PLANE_TEST;
        }
        if (0 === strpos($key, self::LIVE_PREFIX)) {
            return self::PLANE_LIVE;
        }
        return null;
    }

    /**
     * Whether routine tracing should be written alongside failures.
     */
    public function diagnosticsEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_DIAGNOSTICS);
    }

    /**
     * The Theme setting as the checkout element takes it: `light` or `dark` pass through, and
     * anything else, Automatic included, is `system`.
     */
    public function colorMode(): string
    {
        $mode = (string) $this->scopeConfig->getValue(self::XML_PATH_COLOR_MODE);
        return in_array($mode, ['light', 'dark'], true) ? $mode : 'system';
    }

    /**
     * The staging override of the API base, else production; no trailing slash. It is written by
     * hand in app/etc/env.php, never saved from an admin screen, so no admin user can point the
     * stored keys at another host.
     */
    public function apiBase(): string
    {
        $value = trim((string) $this->deploymentConfig->get(self::DEPLOYMENT_KEY_API_BASE));
        return '' !== $value ? rtrim($value, '/') : Hosts::API_BASE;
    }

    /**
     * The staging override of the browser SDK URL, else the pinned production URL; same source
     * as the API base.
     */
    public function sdkUrl(): string
    {
        $value = trim((string) $this->deploymentConfig->get(self::DEPLOYMENT_KEY_SDK_URL));
        return '' !== $value ? $value : Hosts::SDK_URL;
    }

    /**
     * True when a restricted key is stored and a Connect has since read the account with it and
     * found the permissions the module needs. Only the connection panel asks: checkout, the
     * return page and refunds test {@see isConnected()}, since they need the key and not the
     * proof.
     */
    public function isKeyValidated(): bool
    {
        return $this->isConnected() && (bool) $this->flags->get(Flags::KEY_VALIDATED);
    }

    /**
     * Whether the connection has a webhook: an endpoint is recorded or a signing secret is stored,
     * whatever the endpoint's health.
     */
    public function isWebhookConfigured(): bool
    {
        $endpoint = $this->flags->get(Flags::WEBHOOK_ENDPOINT);
        $hasEndpoint = is_array($endpoint) && !empty($endpoint['id']);
        return $hasEndpoint || null !== $this->webhookSecret();
    }

    private function readSecret(string $path): ?string
    {
        $value = $this->scopeConfig->getValue($path);
        if (!is_string($value) || '' === $value) {
            return null;
        }
        return $value;
    }
}
