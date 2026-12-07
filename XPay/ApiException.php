<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * The one exception type for every client-facing failure in this module.
 *
 * API errors, webhook verification failures, configuration problems. Carries a stable,
 * machine-readable code separate from its human message.
 *
 * Construction is through static factories only, so every throw site produces the same envelope
 * and the code catalogue stays closed. A high-cardinality value (an order id, a session id)
 * belongs in log context, never interpolated into the message — a message is an alert-grouping
 * key.
 */
class ApiException extends \Exception
{
    /**
     * @var string Stable code from ErrorCodes, or the XPay API's own.
     */
    private string $errorCode;

    /**
     * @var int HTTP status associated with the failure; 0 means transport failure or none.
     */
    private int $httpStatus;

    /**
     * @var string The request parameter the API named as the offender; empty when it named none.
     */
    private string $param;

    /**
     * @var string The documentation link the API named for the error; empty when it named none.
     */
    private string $docUrl;

    /**
     * @param string          $message    Human-readable, low-cardinality message.
     * @param string          $errorCode  Stable code from ErrorCodes, or the XPay API's own.
     * @param int             $httpStatus HTTP status; 0 means transport failure or none.
     * @param \Throwable|null $previous   The failure this one wraps, if any.
     * @param string          $param      The request parameter the API named as the offender.
     * @param string          $docUrl     The documentation link the API named for the error.
     */
    private function __construct(
        string $message,
        string $errorCode,
        int $httpStatus = 0,
        ?\Throwable $previous = null,
        string $param = '',
        string $docUrl = ''
    ) {
        parent::__construct($message, 0, $previous);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->param = $param;
        $this->docUrl = $docUrl;
    }

    /**
     * The stable, machine-readable code.
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * The HTTP status associated with the failure; 0 means transport failure or none.
     */
    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * The request parameter the API named as the offender; empty when it named none.
     */
    public function getParam(): string
    {
        return $this->param;
    }

    /**
     * The documentation link the API named for the error; empty when it named none.
     */
    public function getDocUrl(): string
    {
        return $this->docUrl;
    }

    /**
     * This module itself is misconfigured.
     *
     * A missing key or secret — its own fault, not the caller's.
     *
     * @param string $what What is not configured.
     */
    public static function notConfigured(string $what): self
    {
        return new self('XPay gateway is not configured: ' . $what, ErrorCodes::GATEWAY_NOT_CONFIGURED);
    }

    /**
     * A transport-level failure: no HTTP response arrived at all.
     *
     * @param string          $message  Low-cardinality message.
     * @param \Throwable|null $previous The transport's own failure, if any.
     */
    public static function transport(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, ErrorCodes::TRANSPORT_ERROR, 0, $previous);
    }

    /**
     * A structured error returned by the XPay API.
     *
     * Reads `code`, `message`, `param` and `doc_url` from the documented envelope
     * `{ error: { type, code, message, param, doc_url } }`. Trimmed-empty fields count as
     * missing: a blank code would defeat every code comparison downstream, and a blank message
     * would defeat alert grouping.
     *
     * @param array<string,mixed> $errorBody  Decoded `error` object.
     * @param int                 $httpStatus Response status.
     */
    public static function fromApiResponse(array $errorBody, int $httpStatus): self
    {
        $code = isset($errorBody['code']) && is_string($errorBody['code']) ? trim($errorBody['code']) : '';
        $code = '' !== $code ? $code : ErrorCodes::API_ERROR;
        $rawMessage = isset($errorBody['message']) && is_string($errorBody['message'])
            ? trim($errorBody['message'])
            : '';
        $message = '' !== $rawMessage ? $rawMessage : 'XPay API request failed';
        $param = isset($errorBody['param']) && is_string($errorBody['param']) ? $errorBody['param'] : '';
        $docUrl = isset($errorBody['doc_url']) && is_string($errorBody['doc_url']) ? $errorBody['doc_url'] : '';
        return new self($message, $code, $httpStatus, null, $param, $docUrl);
    }

    /**
     * A webhook signature or timestamp failure, thrown by {@see Signature}.
     *
     * @param string $errorCode Stable code from ErrorCodes.
     * @param string $message   Low-cardinality message.
     */
    public static function webhook(string $errorCode, string $message): self
    {
        return new self($message, $errorCode, 401);
    }

    /**
     * Another process is applying a payment transition to this order.
     *
     * The order lock is busy.
     */
    public static function orderLockBusy(): self
    {
        return new self('Another process is updating this order payment state', ErrorCodes::ORDER_LOCK_BUSY, 409);
    }

    /**
     * No enabled payment method can serve this order.
     */
    public static function paymentMethodsUnavailable(): self
    {
        return new self(
            'No enabled XPay payment method can serve this order',
            ErrorCodes::PAYMENT_METHODS_UNAVAILABLE,
            409
        );
    }
}
