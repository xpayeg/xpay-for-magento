<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * Every stable error code this module throws itself, plus the XPay API codes it branches on.
 * Single source of truth: a call site never compares a raw code literal, and a new code is
 * never invented inline.
 *
 * Codes this module mints carry a subsystem prefix. Codes without one are copied verbatim from
 * the XPay API's own error catalogue.
 */
class ErrorCodes
{
    // Webhook receiver.
    public const WEBHOOK_SIGNATURE_MISSING = 'webhook_signature_missing';
    public const WEBHOOK_SIGNATURE_INVALID = 'webhook_signature_invalid';
    public const WEBHOOK_TIMESTAMP_TOLERANCE = 'webhook_timestamp_out_of_tolerance';
    public const WEBHOOK_PAYLOAD_MALFORMED = 'webhook_payload_malformed';
    public const WEBHOOK_NOT_CONFIGURED = 'webhook_not_configured';
    public const WEBHOOK_APPLY_FAILED = 'webhook_apply_failed';
    public const WEBHOOK_ORDER_NOT_FOUND = 'webhook_order_not_found';

    // Gateway and configuration.
    public const GATEWAY_NOT_CONFIGURED = 'gateway_not_configured';
    public const AMOUNT_ABOVE_LINE_CEILING = 'amount_above_line_ceiling';
    public const ORDER_LOCK_BUSY = 'order_lock_busy';
    public const PAYMENT_METHODS_UNAVAILABLE = 'payment_methods_unavailable';

    // Connect (OAuth).
    public const CONNECT_REGISTRATION_FAILED = 'connect_registration_failed';
    public const CONNECT_EXCHANGE_FAILED = 'connect_exchange_failed';

    // OAuth wire code (RFC 6749 section 4.1.2.1) the callback branches on.
    public const OAUTH_ACCESS_DENIED = 'access_denied';

    // API client fallbacks.
    public const TRANSPORT_ERROR = 'transport_error';
    public const API_ERROR = 'api_error';

    // XPay API codes this module branches on.
    public const API_RESOURCE_MISSING = 'resource_missing';
    public const API_PERMISSION_DENIED = 'permission_denied';
    public const API_MERCHANT_NOT_ACTIVATED = 'merchant_not_activated';
    public const API_RESOURCE_INVALID_STATE = 'resource_invalid_state';
}
