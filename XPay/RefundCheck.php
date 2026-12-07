<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * Whether a refund response actually states the figure that was requested.
 */
class RefundCheck
{
    /**
     * True when the response states an amount or a currency that differs from what was requested.
     * A field the response leaves out passes: only a present-and-different value is a mismatch.
     * The platform echoes back the same integer this module sent, in the base currency it was
     * sent in, so an exact match is what a correct response looks like.
     *
     * @param array<string,mixed> $refund           Refund object from the API.
     * @param int                 $expectedMinor    The base amount this module sent.
     * @param string              $expectedCurrency The base currency, uppercase.
     */
    public static function mismatch(array $refund, int $expectedMinor, string $expectedCurrency): bool
    {
        $actualMinor = isset($refund['amount']) ? Money::parseMinor($refund['amount']) : null;
        $actualCurrency = isset($refund['currency']) && is_string($refund['currency'])
            ? strtoupper($refund['currency'])
            : '';

        if (isset($refund['amount']) && null === $actualMinor) {
            return true;
        }
        if (null !== $actualMinor && $actualMinor !== $expectedMinor) {
            return true;
        }
        return '' !== $actualCurrency && $actualCurrency !== $expectedCurrency;
    }
}
