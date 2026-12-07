<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * A checkout session's payment-status wire strings, kept apart from {@see SessionStatus}
 * because the two travel on the session together but mean different things.
 */
class PaymentStatus
{
    public const PAID = 'paid';
    public const UNPAID = 'unpaid';
    public const NO_PAYMENT_REQUIRED = 'no_payment_required';
}
