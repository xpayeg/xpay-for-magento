<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Http\TransportFailure;
use XPayEG\Payment\XPay\Registry\Hosts;

/**
 * The only path to the XPay API.
 *
 * Every REST call goes through the one {@see request()} function: one place for auth headers,
 * idempotency binding, logging and error mapping. Nothing may bypass it.
 *
 * Credentials and the base URL always come from server-side configuration, never from request
 * input. Payload field names follow the XPay API's own camelCase contract.
 */
class ApiClient
{
    /**
     * The XPay API version this module is written for. Sent on every request and set on the
     * webhook endpoint it creates, so what the module reads never changes when the merchant
     * upgrades their account's API version.
     */
    public const API_VERSION = '2026-06-01';

    /**
     * Request timeout for writes and background reads.
     */
    public const WRITE_TIMEOUT_SECONDS = 30;

    /**
     * Timeout for a read that blocks a shopper-facing render.
     *
     * Failing open to a pending UI after this beats holding a worker through an API brown-out
     * while a customer waits.
     */
    public const SHOPPER_READ_TIMEOUT_SECONDS = 5;

    /**
     * @var string
     */
    private string $apiKey;

    /**
     * @var bool
     */
    private bool $liveMode;

    /**
     * @var HttpTransportInterface
     */
    private HttpTransportInterface $transport;

    /**
     * @var EventSinkInterface
     */
    private EventSinkInterface $eventSink;

    /**
     * @var string
     */
    private string $userAgent;

    /**
     * @var string
     */
    private string $apiBase;

    /**
     * @param string                 $apiKey     Restricted or secret key, test or live.
     * @param HttpTransportInterface $transport  The one HTTP path this client sends through.
     * @param EventSinkInterface     $eventSink  Where this client's diagnostic events go.
     * @param string                 $userAgent  User-Agent header value for every call.
     * @param string                 $apiBase    The API base every call goes to; production
     *                                           unless a staging override is configured.
     */
    public function __construct(
        string $apiKey,
        HttpTransportInterface $transport,
        EventSinkInterface $eventSink,
        string $userAgent,
        string $apiBase = Hosts::API_BASE
    ) {
        if ('' === $apiKey) {
            throw ApiException::notConfigured('API key');
        }
        $this->apiKey = $apiKey;
        $this->liveMode = self::isLiveKey($apiKey);
        $this->transport = $transport;
        $this->eventSink = $eventSink;
        $this->userAgent = $userAgent;
        $this->apiBase = $apiBase;
    }

    /**
     * Whether a key is a live-mode key.
     *
     * Live or test is authoritative from the key itself, mirroring how the API's own guard
     * treats it — never from a settings toggle that could drift out of sync with the pasted
     * key.
     *
     * @param string $key The API key.
     */
    public static function isLiveKey(string $key): bool
    {
        return 0 === strpos($key, 'sk_live_') || 0 === strpos($key, 'rk_live_') || 0 === strpos($key, 'pk_live_');
    }

    /**
     * Whether this client is on the live plane.
     */
    public function isLiveMode(): bool
    {
        return $this->liveMode;
    }

    /* -- Checkout sessions -------------------------------------------------- */

    /**
     * Create a checkout session.
     *
     * @param array<string,mixed> $body            CreateCheckoutSession payload (camelCase).
     * @param string              $idempotencyKey  Order-derived key.
     *
     * @return array<string,mixed> Decoded session object.
     */
    public function createCheckoutSession(array $body, string $idempotencyKey): array
    {
        return $this->request('POST', '/checkout/sessions', $body, $idempotencyKey);
    }

    /**
     * Read a session, for state verification.
     *
     * @param string   $sessionId      cs_... id.
     * @param int|null $timeoutSeconds Override for shopper-facing reads; null = default.
     *
     * @return array<string,mixed> Decoded session object.
     */
    public function getCheckoutSession(string $sessionId, ?int $timeoutSeconds = null): array
    {
        return $this->request('GET', '/checkout/sessions/' . rawurlencode($sessionId), [], null, $timeoutSeconds);
    }

    /* -- Refunds -------------------------------------------------------------- */

    /**
     * Create a refund.
     *
     * @param array<string,mixed> $body           { paymentIntentId, amount?, reason? }.
     * @param string              $idempotencyKey Refund-scoped key.
     *
     * @return array<string,mixed> Decoded refund object.
     */
    public function createRefund(array $body, string $idempotencyKey): array
    {
        return $this->request('POST', '/refunds', $body, $idempotencyKey);
    }

    /* -- Webhook endpoints ------------------------------------------------------ */

    /**
     * Create a webhook endpoint for this key's plane.
     *
     * The response carries the signing secret exactly once — the caller must store it.
     *
     * @param array<string,mixed> $body           { url, enabledEvents, description? }.
     * @param string              $idempotencyKey Caller-derived key.
     *
     * @return array<string,mixed> Decoded endpoint object, secret included.
     */
    public function createWebhookEndpoint(array $body, string $idempotencyKey): array
    {
        return $this->request('POST', '/webhook-endpoints', $body, $idempotencyKey);
    }

    /**
     * List this plane's webhook endpoints.
     *
     * @return array<string,mixed> { object: "list", data: endpoint[] } for this plane.
     */
    public function listWebhookEndpoints(): array
    {
        return $this->request('GET', '/webhook-endpoints');
    }

    /**
     * Delete a webhook endpoint.
     *
     * @param string $endpointId we_... id to delete.
     */
    public function deleteWebhookEndpoint(string $endpointId): void
    {
        $this->request('DELETE', '/webhook-endpoints/' . rawurlencode($endpointId));
    }

    /* -- Account ---------------------------------------------------------------- */

    /**
     * The account this key belongs to.
     *
     * @param int|null $timeoutSeconds Per-call override.
     *
     * @return array<string,mixed> Decoded account object.
     */
    public function getAccount(?int $timeoutSeconds = null): array
    {
        return $this->request('GET', '/account', [], null, $timeoutSeconds);
    }

    /* -- Transport ---------------------------------------------------------------- */

    /**
     * A key safe to log: prefix and last four characters, nothing in between.
     *
     * @param string $key The API key.
     */
    private static function maskedKey(string $key): string
    {
        if (strlen($key) <= 12) {
            return substr($key, 0, 3) . '...';
        }
        return substr($key, 0, 8) . '...' . substr($key, -4);
    }

    /**
     * The one function every REST call goes through.
     *
     * @param string               $method          GET, POST or DELETE.
     * @param string               $path            API path starting with '/'.
     * @param array<string,mixed>  $payload         Body for a write.
     * @param string|null          $idempotencyKey  Sent only on writes.
     * @param int|null             $timeoutSeconds  Per-call override; null = the write timeout.
     *
     * @return array<string,mixed> Decoded JSON response.
     */
    private function request(
        string $method,
        string $path,
        array $payload = [],
        ?string $idempotencyKey = null,
        ?int $timeoutSeconds = null
    ): array {
        $query = ['liveMode' => $this->liveMode ? 'true' : 'false'];
        $url = $this->apiBase . $path . '?' . http_build_query($query);

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'User-Agent' => $this->userAgent,
            'X-API-Version' => self::API_VERSION,
        ];

        $bodyless = in_array($method, ['GET', 'DELETE'], true);
        $requestBody = $bodyless ? null : (string) json_encode($payload);

        if (null !== $idempotencyKey) {
            $headers['Idempotency-Key'] = IdempotencyKey::bindToBody($idempotencyKey, $payload);
        }

        $this->eventSink->event('api.request', [
            'path' => $path,
            'method' => $method,
            'api_key' => self::maskedKey($this->apiKey),
            'body' => null !== $requestBody ? $payload : null,
            'live_mode' => $this->liveMode,
        ]);

        $started = microtime(true);
        try {
            $response = $this->transport->send(
                $method,
                $url,
                $headers,
                $requestBody,
                $timeoutSeconds ?? self::WRITE_TIMEOUT_SECONDS
            );
        } catch (TransportFailure $failure) {
            $this->eventSink->event('api.transport_error', [
                'path' => $path,
                'method' => $method,
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                'error' => $failure->getMessage(),
            ]);
            throw ApiException::transport('Could not reach the XPay API', $failure);
        }

        $json = $response->json();

        $this->eventSink->event('api.response', [
            'path' => $path,
            'method' => $method,
            'status' => $response->status,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'live_mode' => $this->liveMode,
            // The decoded body whole, or the raw text when it is not JSON: what support reads to
            // answer "what did XPay actually say". The redactor scrubs it on the way to disk.
            'response' => is_array($json) ? $json : $response->body,
        ]);

        if ($response->status >= 200 && $response->status < 300) {
            return is_array($json) ? $json : [];
        }

        $hasErrorBody = is_array($json) && isset($json['error']) && is_array($json['error']);
        $errorBody = $hasErrorBody ? $json['error'] : [];
        throw ApiException::fromApiResponse($errorBody, $response->status);
    }

    /**
     * The event's API version when it is dated and not this module's own. Only an endpoint
     * without the module's version (added by hand in the XPay dashboard, or not yet replaced
     * after an update) sends another one. Events sent before XPay dated its versions carry no
     * date and are not flagged.
     *
     * @param array<string,mixed> $event Verified event envelope.
     */
    public static function foreignApiVersion(array $event): ?string
    {
        $version = $event['api_version'] ?? null;
        if (!is_string($version) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $version)) {
            return null;
        }
        return self::API_VERSION === $version ? null : $version;
    }
}
