<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use XPayEG\Payment\XPay\Http\HttpResponse;
use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Http\TransportFailure;

/**
 * This module's one path onto the wire: Guzzle, the HTTP client Magento itself ships as a root
 * dependency at every supported version. A failure that never reached a server -- a timeout, a
 * DNS failure, a refused connection -- becomes {@see TransportFailure}; nothing else escapes this
 * class as Guzzle's own exception type.
 */
class GuzzleTransport implements HttpTransportInterface
{
    /**
     * How long a connection attempt itself may take, separate from the caller's own read/write
     * timeout: a slow DNS lookup or an unreachable host must not consume the whole budget before
     * the request even starts.
     */
    private const CONNECT_TIMEOUT_SECONDS = 10;

    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        bool $followRedirects = true
    ): HttpResponse {
        try {
            $response = $this->client->request($method, $url, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => $timeoutSeconds,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'http_errors' => false,
                'allow_redirects' => $followRedirects,
            ]);
        } catch (TransferException $failure) {
            throw new TransportFailure($failure->getMessage(), 0, $failure);
        }

        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[$name] = implode(', ', $values);
        }

        return new HttpResponse($response->getStatusCode(), $responseHeaders, (string) $response->getBody());
    }
}
