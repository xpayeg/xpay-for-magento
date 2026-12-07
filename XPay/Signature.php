<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * Verifies the `XPay-Signature: t=<unix>,v1=<hex>` header on inbound webhooks. The scheme is
 * `v1 = HMAC-SHA256(secret, "<timestamp>.<raw body>")` as lowercase hex, checked constant-time,
 * with a replay window this module enforces itself — the platform signs the request but leaves
 * the tolerance check to the receiver.
 *
 * A `v1` value of any length is compared, lowercased, and one that matches nothing answers
 * `webhook_signature_invalid`. A header with no `t=<digits>` or no non-empty `v1` answers
 * `webhook_signature_invalid` before the time check.
 *
 * Fail-closed by design: every branch that is not a proven-valid signature throws.
 */
class Signature
{
    public const DEFAULT_TOLERANCE = 300;

    /**
     * Verify a webhook signature header against the raw request body.
     *
     * @param string $rawBody   Exact request body bytes — never re-encoded JSON, which would
     *                          change the bytes and break the HMAC.
     * @param string $header    Raw XPay-Signature header value.
     * @param string $secret    The endpoint's signing secret.
     * @param int    $now       Current unix time.
     * @param int    $tolerance Max allowed |now - t| in seconds.
     *
     * @throws ApiException On any verification failure.
     */
    public static function verify(
        string $rawBody,
        string $header,
        string $secret,
        int $now,
        int $tolerance = self::DEFAULT_TOLERANCE
    ): void {
        if ('' === $secret) {
            throw ApiException::webhook(ErrorCodes::WEBHOOK_NOT_CONFIGURED, 'No webhook signing secret is configured');
        }
        if ('' === trim($header)) {
            throw ApiException::webhook(ErrorCodes::WEBHOOK_SIGNATURE_MISSING, 'XPay-Signature header is missing');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (2 !== count($pair)) {
                continue;
            }
            if ('t' === $pair[0] && ctype_digit($pair[1])) {
                $timestamp = (int) $pair[1];
            } elseif ('v1' === $pair[0] && '' !== $pair[1]) {
                $signatures[] = strtolower($pair[1]);
            }
        }

        if (null === $timestamp || [] === $signatures) {
            throw ApiException::webhook(ErrorCodes::WEBHOOK_SIGNATURE_INVALID, 'XPay-Signature header is malformed');
        }

        if (abs($now - $timestamp) > $tolerance) {
            throw ApiException::webhook(
                ErrorCodes::WEBHOOK_TIMESTAMP_TOLERANCE,
                'Webhook timestamp is outside the allowed tolerance'
            );
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $candidate) {
            // Constant-time compare closes the byte-by-byte timing side channel on signature
            // guessing.
            if (hash_equals($expected, $candidate)) {
                return;
            }
        }

        throw ApiException::webhook(ErrorCodes::WEBHOOK_SIGNATURE_INVALID, 'Webhook signature does not match');
    }
}
