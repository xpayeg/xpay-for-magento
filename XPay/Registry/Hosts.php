<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * The XPay platform's hosts, and the allowlist for any URL a browser is sent to. Credentials
 * and base URLs resolve server-side only; nothing here ever reads either from request input.
 * The allowlist is the sole control on an API-returned redirect or hosted-checkout URL — nothing
 * else in the module validates one before it reaches a browser.
 */
class Hosts
{
    public const API_BASE = 'https://api.xpay.app';
    public const SDK_URL = 'https://checkout.xpay.app/v1/sdk.js';

    /** The merchant-facing dashboard, linked from a paid order's recorded payment identifiers. */
    public const DASHBOARD_BASE = 'https://app.xpay.app';

    /** The public guides. */
    public const DOCS_BASE = 'https://docs.xpay.app';

    /**
     * @var string[]
     */
    public const ALLOWED_HOSTS = ['checkout.xpay.app', 'api.xpay.app', 'xpay.app'];

    /**
     * The OAuth issuer.
     *
     * Derived from the API base so the two can never point at different environments.
     *
     * @param string $apiBase The API base the issuer hangs off; production unless a staging
     *                        override is configured.
     */
    public static function oauthBase(string $apiBase = self::API_BASE): string
    {
        return rtrim($apiBase, '/') . '/api/auth';
    }

    /**
     * The Apple Pay section of this module's page in the public guide, in the reader's language:
     * `ar` when the locale code starts with `ar_`, else `en`. Magento offers five Arabic locales,
     * all of which start so, and no other locale it offers starts with `ar`.
     *
     * @param string $locale A Magento locale code such as `ar_EG` or `en_US`.
     */
    public static function applePayGuideUrl(string $locale): string
    {
        return self::DOCS_BASE . '/' . (0 === strpos($locale, 'ar_') ? 'ar' : 'en') . '/plugins/magento#apple-pay';
    }

    /**
     * True when a browser may be sent to a URL.
     *
     * HTTPS only, and a host that is one of {@see ALLOWED_HOSTS} or a subdomain of one. A
     * backslash or userinfo anywhere in the URL is refused on sight — some parsers read
     * `https://evil.com\@xpay.app/` as host `xpay.app`, but a browser treats a backslash as a
     * forward slash and navigates to `evil.com`. Neither ever appears in a legitimate URL from
     * this platform.
     *
     * The host of the configured API base is allowed as well, as that exact host and nothing
     * beneath it. It comes from the deployment configuration and never from request input, so
     * a staging environment keeps working while no other host is added.
     *
     * @param string $url     URL returned by the XPay API.
     * @param string $apiBase The API base in use; production unless a staging override is
     *                        configured.
     */
    public static function isAllowedUrl(string $url, string $apiBase = self::API_BASE): bool
    {
        if (false !== strpos($url, '\\')) {
            return false;
        }
        if (null !== parse_url($url, PHP_URL_USER)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            return false;
        }
        $host = strtolower($host);

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $scheme = is_string($scheme) ? strtolower($scheme) : '';
        if ('https' !== $scheme) {
            return false;
        }

        foreach (self::ALLOWED_HOSTS as $allowed) {
            $suffix = '.' . $allowed;
            if ($allowed === $host || 0 === substr_compare($host, $suffix, -strlen($suffix))) {
                return true;
            }
        }

        $apiHost = parse_url($apiBase, PHP_URL_HOST);
        return is_string($apiHost) && '' !== $apiHost && strtolower($apiHost) === $host;
    }
}
