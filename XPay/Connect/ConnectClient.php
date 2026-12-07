<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Connect;

use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Http\TransportFailure;
use XPayEG\Payment\XPay\Registry\ErrorCodes;
use XPayEG\Payment\XPay\Registry\Hosts;

/**
 * The HTTP half of Connect with XPay: dynamic client registration and the authorization-code
 * exchange, against XPay's OAuth issuer.
 *
 * Kept apart from the main API client on purpose — these two endpoints authenticate with
 * nothing (a public client, proven by PKCE) and speak OAuth's flat
 * `{ error, error_description }` envelope, where the main client authenticates with a merchant
 * key and speaks the API's own nested error shape.
 *
 * The token response's access token is deliberately never returned to a caller: it is
 * short-lived, and the module's own delivered fields are the whole point of the exchange. Not
 * handing it out is how nothing downstream can ever store it.
 */
class ConnectClient
{
    /**
     * Both calls sit between an admin click and a browser navigation, so they get the write
     * budget, not the shopper one.
     */
    public const TIMEOUT_SECONDS = 30;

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
     * @param HttpTransportInterface $transport The one HTTP path this client sends through.
     * @param EventSinkInterface     $eventSink Where this client's diagnostic events go.
     * @param string                 $userAgent User-Agent header value for every call.
     * @param string                 $apiBase   The API base the OAuth issuer hangs off;
     *                                          production unless a staging override is
     *                                          configured.
     */
    public function __construct(
        HttpTransportInterface $transport,
        EventSinkInterface $eventSink,
        string $userAgent,
        string $apiBase = Hosts::API_BASE
    ) {
        $this->transport = $transport;
        $this->eventSink = $eventSink;
        $this->userAgent = $userAgent;
        $this->apiBase = $apiBase;
    }

    /**
     * Register this store as an OAuth client.
     *
     * @param array<string,mixed> $body RFC 7591 registration document.
     *
     * @return array<string,mixed> Decoded registration response, client id guaranteed.
     *
     * @throws ApiException When registration fails or the response carries no client id.
     */
    public function registerClient(array $body): array
    {
        $response = $this->request(
            '/oauth2/register',
            (string) json_encode($body),
            'application/json',
            // The registration document is names and URLs, no secrets — loggable as-is, and
            // support needs it verbatim when a registration is refused.
            ['body' => $body]
        );

        $hasClientId = isset($response['client_id'])
            && is_string($response['client_id'])
            && '' !== $response['client_id'];
        if (!$hasClientId) {
            throw ApiException::fromApiResponse(
                [
                    'code' => ErrorCodes::CONNECT_REGISTRATION_FAILED,
                    'message' => 'Client registration response missing client_id',
                ],
                502
            );
        }

        return $response;
    }

    /**
     * Exchange the authorization code for the key payload.
     *
     * @param string $clientId    The registered client.
     * @param string $redirectUri The exact registered redirect URI.
     * @param string $code        The single-use authorization code.
     * @param string $verifier    The PKCE verifier minted at flow start.
     *
     * @return array<string,mixed> Decoded token response. The delivered `xpay_*` fields are the
     *                             point; the `access_token` inside is discarded by every caller.
     *
     * @throws ApiException When the exchange is refused or fails.
     */
    public function exchange(string $clientId, string $redirectUri, string $code, string $verifier): array
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'code_verifier' => $verifier,
        ];

        return $this->request(
            '/oauth2/token',
            http_build_query($form, '', '&', PHP_QUERY_RFC3986),
            'application/x-www-form-urlencoded',
            // Never the body: it carries the code and the verifier, and holding both redeems
            // the code. The masked code is enough to join this line to the authorize redirect.
            ['code' => self::masked($code)]
        );
    }

    /**
     * One POST to the OAuth issuer, logged as a request/response pair.
     *
     * @param string               $path        Path under the issuer, starting with '/'.
     * @param string               $body        Encoded request body.
     * @param string               $contentType Body encoding.
     * @param array<string,mixed>  $logContext  What of the request is safe to log.
     *
     * @return array<string,mixed> Decoded JSON response.
     *
     * @throws ApiException On transport failure or any non-2xx.
     */
    private function request(string $path, string $body, string $contentType, array $logContext): array
    {
        $url = Hosts::oauthBase($this->apiBase) . $path;

        $this->eventSink->event('connect.request', array_merge(['path' => $path], $logContext));

        $started = microtime(true);
        try {
            $response = $this->transport->send(
                'POST',
                $url,
                [
                    'Content-Type' => $contentType,
                    'User-Agent' => $this->userAgent,
                ],
                $body,
                self::TIMEOUT_SECONDS
            );
        } catch (TransportFailure $failure) {
            $this->eventSink->event('connect.transport_error', [
                'path' => $path,
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                'error' => $failure->getMessage(),
            ]);
            throw ApiException::transport('Could not reach the XPay OAuth service', $failure);
        }

        $json = $response->json();

        $this->eventSink->event('connect.response', [
            'path' => $path,
            'status' => $response->status,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            // The decoded body, whole: the module's secret keys live on the full-mask list, so
            // what a real logger writes to disk is safe to share.
            'response' => is_array($json) ? $json : null,
        ]);

        if ($response->status >= 200 && $response->status < 300 && is_array($json)) {
            return $json;
        }

        // OAuth's error envelope is flat, unlike the API's nested one — mapped here onto the
        // same exception type so a caller branches on codes the one existing way.
        $rawCode = $json['error'] ?? null;
        $code = is_string($rawCode) && '' !== trim($rawCode) ? trim($rawCode) : ErrorCodes::CONNECT_EXCHANGE_FAILED;
        $rawMessage = $json['error_description'] ?? null;
        $message = is_string($rawMessage) && '' !== trim($rawMessage) ? trim($rawMessage) : 'XPay OAuth request failed';
        throw ApiException::fromApiResponse(['code' => $code, 'message' => $message], $response->status);
    }

    /**
     * A code safe to log: first six characters, nothing more.
     *
     * Enough to join a log line to its authorize redirect, useless to redeem.
     *
     * @param string $value The authorization code.
     */
    private static function masked(string $value): string
    {
        return substr($value, 0, 6) . '...';
    }
}
