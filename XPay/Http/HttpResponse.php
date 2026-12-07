<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Http;

/**
 * One HTTP response, as the transport implementation read it off the wire.
 */
class HttpResponse
{
    /**
     * @param int                   $status  HTTP status code.
     * @param array<string,string>  $headers Header name to value.
     * @param string                $body    Raw response body.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body
    ) {
    }

    /**
     * The body decoded as JSON, or null when it is empty or not valid JSON.
     *
     * @return mixed
     */
    public function json()
    {
        if ('' === $this->body) {
            return null;
        }
        $decoded = json_decode($this->body, true);
        return JSON_ERROR_NONE === json_last_error() ? $decoded : null;
    }
}
