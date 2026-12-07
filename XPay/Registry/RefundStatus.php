<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * Refund status wire strings, matching the platform's refund object schema.
 */
class RefundStatus
{
    public const PENDING = 'PENDING';
    public const REQUIRES_ACTION = 'REQUIRES_ACTION';
    public const SUCCEEDED = 'SUCCEEDED';
    public const FAILED = 'FAILED';
    public const CANCELED = 'CANCELED';

    /**
     * The states of a refund XPay has accepted but not finished: a store must not record them as
     * completed, and the merchant must not submit them again.
     *
     * @var string[]
     */
    public const IN_FLIGHT = [self::PENDING, self::REQUIRES_ACTION];
}
