<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * Webhook event types this module subscribes to and handles. Values are the exact wire strings
 * from the XPay webhook contract; the receiver must stay forward-compatible, so every other
 * event type is acknowledged and ignored, never treated as an error.
 */
class EventNames
{
    public const CHECKOUT_SESSION_COMPLETED = 'checkout.session.completed';
    public const CHECKOUT_SESSION_EXPIRED = 'checkout.session.expired';

    /**
     * A deferred processor completes the session with an unpaid status the moment its payment
     * reference is issued, so `completed` alone never means money moved. The verdict arrives
     * later on one of these two.
     */
    public const CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED = 'checkout.session.async_payment_succeeded';
    public const CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED = 'checkout.session.async_payment_failed';

    /**
     * A declined attempt. The event's object is a payment intent, not a session — it carries the
     * session's own metadata and the checkout session id for ownership.
     */
    public const PAYMENT_INTENT_FAILED = 'payment_intent.payment_failed';

    /**
     * Refund mirroring: `charge.refunded` is the money-settled signal, fired only for a
     * completed refund; `refund.failed` is the decline. Refunds are immutable once created, so
     * there is no corresponding "updated" event.
     */
    public const CHARGE_REFUNDED = 'charge.refunded';
    public const REFUND_FAILED = 'refund.failed';

    /**
     * Every event type this module applies. The one list driving both the endpoint this module
     * registers itself for and the routing table that dispatches an inbound delivery — so the
     * two can never drift apart.
     *
     * @var string[]
     */
    public const SUBSCRIBED = [
        self::CHECKOUT_SESSION_COMPLETED,
        self::CHECKOUT_SESSION_EXPIRED,
        self::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
        self::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
        self::PAYMENT_INTENT_FAILED,
        self::CHARGE_REFUNDED,
        self::REFUND_FAILED,
    ];
}
