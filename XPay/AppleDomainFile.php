<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Http\TransportFailure;

/**
 * Apple verifies a website for Apple Pay by fetching a domain association file, issued for the
 * merchant's Apple Merchant ID, from a fixed path at the domain root. This class holds the rules
 * about that file and about the request that checks it, with no Magento class in it.
 *
 * Readiness is judged by fetching the live address, not by whether a file was uploaded: a store
 * behind a proxy or installed in a subfolder may never route the path to Magento, and a merchant
 * may host the file another way.
 */
class AppleDomainFile
{
    /**
     * Apple's path. Domains registered in the Apple Developer portal are verified at the path with
     * `.txt`; the path without it is served too, for registrations made through Apple's API.
     */
    public const PATH = '/.well-known/apple-developer-merchantid-domain-association';

    /** Upper bound on an accepted upload; Apple's file is a few kilobytes. */
    public const MAX_BYTES = 65536;

    /** Lower bound on the encoded payload, line breaks not counted; Apple's file is far longer. */
    public const MIN_PAYLOAD = 64;

    /** How long the check waits for the store's own answer. */
    public const CHECK_TIMEOUT_SECONDS = 10;

    /**
     * Whether a request path is one of the two addresses the file is served at.
     */
    public static function isPath(string $path): bool
    {
        return self::PATH === $path || self::PATH . '.txt' === $path;
    }

    /**
     * The address Apple verifies, shown to the merchant and checked.
     */
    public static function url(string $host): string
    {
        return 'https://' . $host . self::PATH . '.txt';
    }

    /**
     * Whether text has the shape of a domain association file: an encoded payload (wrapped base64,
     * or hex in older files) and nothing else, so a 404 page or an error message served with
     * status 200 cannot pass.
     *
     * Both base64 alphabets are accepted. Apple issues the file in the URL-safe variant (`-` and
     * `_` where standard base64 has `+` and `/`), so a class without those two characters rejects
     * every genuine file.
     */
    public static function isAssociationText(string $text): bool
    {
        $text = trim($text);
        return strlen($text) <= self::MAX_BYTES
            && 1 === preg_match('#^[A-Za-z0-9+/=_\-\r\n]+$#', $text)
            && strlen((string) preg_replace('/[\r\n]/', '', $text)) >= self::MIN_PAYLOAD;
    }

    /**
     * Whether a fetched body is the domain association file. When a file was uploaded, the body
     * must be exactly that file, once both are trimmed.
     */
    public static function isFileBody(string $body, string $uploaded): bool
    {
        if (!self::isAssociationText($body)) {
            return false;
        }
        $uploaded = trim($uploaded);
        return '' === $uploaded || trim($body) === $uploaded;
    }

    /**
     * Fetch the file from the address Apple verifies. Apple requires HTTPS without redirects, so
     * a redirect answer is an answer, not a detour. A failure to get any response is not found.
     */
    public static function isServedAt(HttpTransportInterface $transport, string $host, string $uploaded): bool
    {
        try {
            $response = $transport->send(
                'GET',
                self::url($host),
                [],
                null,
                self::CHECK_TIMEOUT_SECONDS,
                false
            );
        } catch (TransportFailure $failure) {
            return false;
        }
        return 200 === $response->status && self::isFileBody($response->body, $uploaded);
    }
}
