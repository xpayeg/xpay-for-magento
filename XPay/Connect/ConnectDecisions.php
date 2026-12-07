<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Connect;

/**
 * Connect with XPay: the pure decision tables.
 *
 * The questions with security consequences, answered by pure functions so every row is pinned
 * without any host framework: whether the store can register a callback at all, when a Connect
 * click must (re)register the OAuth client and under what name, and when a token response cannot
 * be trusted. Plus the PKCE challenge itself.
 */
class ConnectDecisions
{
    /**
     * When a registration that never completed a consent is considered stale: six days.
     *
     * The platform deletes a never-consented client after seven; re-registering a day early
     * keeps that failure impossible.
     */
    public const CLIENT_STALE_SECONDS = 6 * 24 * 60 * 60;

    /**
     * RFC 7636 S256 code challenge for a verifier.
     *
     * @param string $verifier The PKCE verifier.
     */
    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * Whether this store can register a callback at all: XPay refuses a redirect URI that is not
     * HTTPS unless its host is the local machine. Mirrored here so a Connect click can say so up
     * front instead of relaying the platform's protocol error.
     *
     * @param string $url The admin callback URL, the redirect URI XPay would refuse.
     */
    public static function isHttpsReady(string $url): bool
    {
        if ('https' === strtolower((string) parse_url($url, PHP_URL_SCHEME))) {
            return true;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * The registration's display name: the store's name followed by its host, so a consent screen
     * and the merchant's list of connected apps identify this store and not just a bare title.
     * Entity-decoded and cut to 100 characters.
     *
     * @param string $storeName The name set under Store Information, possibly with HTML entities.
     * @param string $host      The storefront's host.
     */
    public static function registrationName(string $storeName, string $host): string
    {
        $title = trim(html_entity_decode($storeName, ENT_QUOTES));
        $name = '' !== $title ? $title . ' (' . $host . ')' : $host;
        return mb_substr($name, 0, 100);
    }

    /**
     * Whether a Connect click must (re)register the OAuth client before authorizing.
     *
     * @param ?array $stored      The stored client record, if any: client_id, redirect_uri,
     *                            created_at and completed_at.
     * @param string $callbackUrl This store's callback URL today.
     * @param int    $now         UTC seconds.
     */
    public static function clientNeedsRegistration(?array $stored, string $callbackUrl, int $now): bool
    {
        $hasClientId = null !== $stored
            && isset($stored['client_id'])
            && is_string($stored['client_id'])
            && '' !== $stored['client_id'];
        if (!$hasClientId) {
            return true;
        }
        // Redirect matching is exact: a moved host makes the stored registration name a
        // callback the platform would refuse.
        if (!isset($stored['redirect_uri']) || $stored['redirect_uri'] !== $callbackUrl) {
            return true;
        }
        $completed = isset($stored['completed_at']) ? (int) $stored['completed_at'] : 0;
        $created = isset($stored['created_at']) ? (int) $stored['created_at'] : 0;
        return 0 === $completed && ($now - $created) > self::CLIENT_STALE_SECONDS;
    }

    /**
     * The key pair out of a token response, or null when the response cannot be trusted.
     *
     * Fail closed on value: the mode must be the one this flow asked for, and each key must
     * carry that mode's own prefix — a key written into the wrong plane's fields would charge
     * the wrong plane.
     *
     * @param mixed $body Decoded token response.
     * @param bool  $live The mode this flow requested.
     *
     * @return array{restricted:string,publishable:string}|null
     */
    public static function keysFromTokenResponse($body, bool $live): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $mode = $live ? 'live' : 'test';
        if (!isset($body['xpay_mode']) || $body['xpay_mode'] !== $mode) {
            return null;
        }
        $restricted = $body['xpay_restricted_key'] ?? null;
        $publishable = $body['xpay_publishable_key'] ?? null;
        if (!is_string($restricted) || 0 !== strpos($restricted, 'rk_' . $mode . '_')) {
            return null;
        }
        if (!is_string($publishable) || 0 !== strpos($publishable, 'pk_' . $mode . '_')) {
            return null;
        }
        return [
            'restricted' => $restricted,
            'publishable' => $publishable,
        ];
    }

    /**
     * Bytes as base64url text, unpadded.
     *
     * @param string $bytes Raw bytes.
     */
    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
