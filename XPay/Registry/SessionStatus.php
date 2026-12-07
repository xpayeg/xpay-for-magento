<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * Checkout-session status wire strings. Never re-derive one from a constant name at runtime,
 * and never compare against a raw literal.
 */
class SessionStatus
{
    public const OPEN = 'open';
    public const COMPLETE = 'complete';
}
