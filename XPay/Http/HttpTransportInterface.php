<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Http;

/**
 * The one HTTP interface {@see \XPayEG\Payment\XPay\ApiClient} sends every request through.
 * Kept free of any Magento class so the client that uses it stays testable without a framework;
 * the implementation Magento runs is backed by Guzzle.
 */
interface HttpTransportInterface
{
    /**
     * Perform one HTTP request and answer its response.
     *
     * @param string               $method          GET, POST or DELETE.
     * @param string               $url             Full request URL, query included.
     * @param array<string,string> $headers         Header name to value.
     * @param string|null          $body            Encoded request body, null for a bodyless method.
     * @param int                  $timeoutSeconds  Per-call timeout.
     * @param bool                 $followRedirects Whether a redirect answer is followed to its
     *                                              target; false hands the redirect answer itself back.
     *
     * @throws TransportFailure When no HTTP response arrived at all.
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        bool $followRedirects = true
    ): HttpResponse;
}
