<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\OrderSync;

use Magento\Sales\Model\Order\Payment;
use XPayEG\Payment\XPay\Lifecycle;

/**
 * Every fact this module keeps about one order's XPay payment, held on the payment's own
 * additional information under `xpayeg_*` keys: Magento's native place for a gateway's per-order
 * bookkeeping, so the module adds no table and no column of its own.
 */
class PaymentFacts
{
    /** Written by the checkout session endpoint; read here for ownership checks. */
    public const SESSION_ID = 'xpayeg_session_id';

    /** The session counter, written each time a session is created. */
    public const SESSION_ATTEMPT = 'xpayeg_session_attempt';

    public const PAYMENT_INTENT_ID = 'xpayeg_payment_intent_id';
    public const CUSTOMER_ID = 'xpayeg_customer_id';

    /** Newest-first-dropped list of applied event ids, capped so it never grows without bound. */
    public const PROCESSED_EVENTS = 'xpayeg_processed_events';

    /** Durable markers: once set, a marker is never cleared, and it is the backstop the event-id dedupe alone cannot give. */
    public const AWAITING_PAYMENT = 'xpayeg_awaiting_payment';
    public const PAID_AFTER_CANCEL = 'xpayeg_paid_after_cancel';

    /**
     * Every refund recorded against this payment, oldest first, whether submitted through this
     * store's own Refund button or mirrored in from a dashboard-issued one. One shared ledger so
     * either source sees what the other already recorded.
     */
    public const REFUND_LEDGER = 'xpayeg_refund_ledger';

    private const PROCESSED_EVENTS_KEPT = 20;

    public static function sessionId(Payment $payment): ?string
    {
        return self::readString($payment, self::SESSION_ID);
    }

    /** How many sessions this order has had created; 0 before the first. */
    public static function sessionAttempt(Payment $payment): int
    {
        $value = $payment->getAdditionalInformation(self::SESSION_ATTEMPT);
        return is_int($value) ? $value : 0;
    }

    public static function paymentIntentId(Payment $payment): ?string
    {
        return self::readString($payment, self::PAYMENT_INTENT_ID);
    }

    public static function setSessionAttempt(Payment $payment, int $attempt): void
    {
        $payment->setAdditionalInformation(self::SESSION_ATTEMPT, $attempt);
    }

    public static function setPaymentIntentId(Payment $payment, string $paymentIntentId): void
    {
        $payment->setAdditionalInformation(self::PAYMENT_INTENT_ID, $paymentIntentId);
    }

    public static function setCustomerId(Payment $payment, string $customerId): void
    {
        $payment->setAdditionalInformation(self::CUSTOMER_ID, $customerId);
    }

    /**
     * @return string[] Oldest first.
     */
    public static function processedEvents(Payment $payment): array
    {
        $value = $payment->getAdditionalInformation(self::PROCESSED_EVENTS);
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter($value, 'is_string'));
    }

    /**
     * Appends one event id to the dedupe list, deduping and capping it the same way the core
     * lifecycle rules do everywhere else this module remembers an event.
     */
    public static function rememberProcessedEvent(Payment $payment, string $eventId): void
    {
        $updated = Lifecycle::rememberEvent(self::processedEvents($payment), $eventId, self::PROCESSED_EVENTS_KEPT);
        $payment->setAdditionalInformation(self::PROCESSED_EVENTS, $updated);
    }

    public static function hasMarker(Payment $payment, string $marker): bool
    {
        return null !== $payment->getAdditionalInformation($marker);
    }

    /**
     * Every refund on this payment's ledger, oldest first: each entry's own id and its amount in
     * the order's base currency (null when that could never be stated). Older entries may also
     * carry a `processing` key; nothing reads it.
     *
     * @return array<int, array{id:string, amount:?int}>
     */
    public static function refundLedger(Payment $payment): array
    {
        $value = $payment->getAdditionalInformation(self::REFUND_LEDGER);
        if (!is_array($value)) {
            return [];
        }

        $ledger = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || !isset($entry['id']) || !is_string($entry['id']) || '' === $entry['id']) {
                continue;
            }
            $ledger[] = [
                'id' => $entry['id'],
                'amount' => isset($entry['amount']) && is_int($entry['amount']) ? $entry['amount'] : null,
            ];
        }
        return $ledger;
    }

    /**
     * Every refund id already on the ledger, in the same order -- what a caller checks a new
     * refund id against before mirroring it in a second time.
     *
     * @return string[]
     */
    public static function refundIds(Payment $payment): array
    {
        return array_column(self::refundLedger($payment), 'id');
    }

    /**
     * Appends one refund to the ledger. The id joins the ledger whether or not the amount is
     * known, so a redelivered or re-read report can never mirror the same refund twice.
     */
    public static function appendRefundLedgerEntry(Payment $payment, string $refundId, ?int $baseAmount): void
    {
        $ledger = self::refundLedger($payment);
        $ledger[] = ['id' => $refundId, 'amount' => $baseAmount];
        $payment->setAdditionalInformation(self::REFUND_LEDGER, $ledger);
    }

    /**
     * Sets one of this class's own marker constants. The value is a timestamp only for a human
     * reading the raw data; every caller treats the marker as a plain boolean.
     */
    public static function setMarker(Payment $payment, string $marker): void
    {
        $payment->setAdditionalInformation($marker, (string) time());
    }

    /**
     * Records the payment intent id a session (or a payment intent snapshot inside one) carries,
     * when it carries one. Leaves whatever is already recorded alone otherwise -- a redelivery
     * must never erase a fact an earlier delivery already wrote.
     *
     * @param array<string,mixed> $session
     */
    public static function recordIds(Payment $payment, array $session): void
    {
        $intentId = '';
        if (isset($session['paymentIntent']) && is_array($session['paymentIntent'])) {
            $intentId = isset($session['paymentIntent']['id']) && is_string($session['paymentIntent']['id'])
                ? $session['paymentIntent']['id']
                : '';
        }
        if ('' === $intentId && isset($session['paymentIntentId']) && is_string($session['paymentIntentId'])) {
            $intentId = $session['paymentIntentId'];
        }
        if ('' !== $intentId) {
            self::setPaymentIntentId($payment, $intentId);
        }
    }

    /**
     * The XPay customer id a session names, from whichever field the session carried it in, or
     * null when it names none -- a value that does not look like a real customer id is treated
     * the same as none at all.
     *
     * @param array<string,mixed> $session
     */
    public static function customerIdFromSession(array $session): ?string
    {
        $customerId = '';
        if (isset($session['customerId']) && is_string($session['customerId'])) {
            $customerId = $session['customerId'];
        } elseif (
            isset($session['customer']) && is_array($session['customer'])
            && isset($session['customer']['id']) && is_string($session['customer']['id'])
        ) {
            $customerId = $session['customer']['id'];
        }
        return '' !== $customerId && 0 === strpos($customerId, 'cus_') ? $customerId : null;
    }

    private static function readString(Payment $payment, string $key): ?string
    {
        $value = $payment->getAdditionalInformation($key);
        return is_string($value) && '' !== $value ? $value : null;
    }
}
