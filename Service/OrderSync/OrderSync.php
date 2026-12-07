<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\OrderSync;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use XPayEG\Payment\Model\OrderLock;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Lifecycle;

/**
 * The only writer of this module's XPay-driven order state. Every entry point takes this order's
 * lock, reloads the order bypassing whatever instance a caller already holds, dedupes the event
 * id, and only then runs the matching transition -- so two deliveries touching the same order can
 * never interleave their reads and writes, and a redelivered event can never apply twice.
 *
 * @see Transitions for what each transition actually does to the order.
 */
class OrderSync
{
    /** Seconds to wait for another delivery already holding this order's lock. */
    private const WAIT_SECONDS = 5;

    private OrderLock $orderLock;

    private OrderFactory $orderFactory;

    private Transitions $transitions;

    private EventSinkInterface $events;

    private OrderResource $orderResource;

    public function __construct(
        OrderLock $orderLock,
        OrderFactory $orderFactory,
        Transitions $transitions,
        EventSinkInterface $events,
        OrderResource $orderResource
    ) {
        $this->orderLock = $orderLock;
        $this->orderFactory = $orderFactory;
        $this->transitions = $transitions;
        $this->events = $events;
        $this->orderResource = $orderResource;
    }

    /**
     * Applies a paid session. The source decides whether the writer waits for the order lock:
     * the webhook waits, the success-page check never does and leaves a busy order to whoever
     * holds it.
     *
     * @param array<string,mixed> $session
     * @param string              $via     One of the Transitions VIA_ constants.
     */
    public function markPaid(int $orderId, array $session, string $via, string $eventId = ''): void
    {
        $wait = Transitions::VIA_WEBHOOK === $via ? self::WAIT_SECONDS : 0;
        $this->apply($orderId, $eventId, function (Order $order) use ($session, $via): void {
            $this->transitions->markPaid($order, $session, $via);
        }, self::sessionIdFrom($session), $wait);
    }

    /**
     * @param array<string,mixed> $session
     */
    public function markAwaitingPayment(int $orderId, array $session, string $eventId = ''): void
    {
        $this->apply($orderId, $eventId, function (Order $order) use ($session): void {
            $this->transitions->markAwaitingPayment($order, $session);
        }, self::sessionIdFrom($session));
    }

    /**
     * @param array<string,mixed> $session
     */
    public function markAsyncFailed(int $orderId, array $session, string $eventId = ''): void
    {
        $this->apply($orderId, $eventId, function (Order $order) use ($session): void {
            $this->transitions->markAsyncFailed($order, $session);
        }, self::sessionIdFrom($session));
    }

    /**
     * @param array<string,mixed> $session
     */
    public function markExpired(int $orderId, array $session = [], string $eventId = ''): void
    {
        $this->apply($orderId, $eventId, function (Order $order) use ($session): void {
            $this->transitions->markExpired($order, $session);
        }, self::sessionIdFrom($session));
    }

    /**
     * @param array<string,mixed> $paymentIntent
     */
    public function noteDeclined(int $orderId, array $paymentIntent, string $eventId = ''): void
    {
        $this->apply($orderId, $eventId, function (Order $order) use ($paymentIntent): void {
            $this->transitions->noteDeclined($order, $paymentIntent);
        }, self::sessionIdFromPaymentIntent($paymentIntent));
    }

    /**
     * Acquires this order's lock, reloads it fresh, skips an event id already applied, and runs
     * the given transition -- in that order, and always under the same lock.
     *
     * @param string $sessionId   The event's own session id, re-checked against the reloaded
     *                            payment's stored session id, because the session endpoint can
     *                            replace it under this same lock between the controller's
     *                            pre-lock read and this reload; a foreign id logs
     *                            `webhook.relation_changed_in_lock` and returns without running
     *                            the transition. Every entry point above is session-scoped and
     *                            passes its own.
     * @param int    $waitSeconds How long to wait for the lock. With none, a busy lock returns
     *                            without doing anything: whoever holds it is applying the same
     *                            payment.
     *
     * @throws ApiException When the lock is still held by another delivery once the wait passes.
     */
    private function apply(
        int $orderId,
        string $eventId,
        callable $transition,
        string $sessionId,
        int $waitSeconds = self::WAIT_SECONDS
    ): void {
        if (!$this->orderLock->acquire($orderId, $waitSeconds)) {
            if (0 === $waitSeconds) {
                return;
            }
            throw ApiException::orderLockBusy();
        }
        try {
            $order = $this->reload($orderId);
            if (null === $order) {
                return;
            }
            $payment = $order->getPayment();
            if (null === $payment) {
                return;
            }
            if ('' !== $eventId && Lifecycle::isReplay(PaymentFacts::processedEvents($payment), $eventId)) {
                return;
            }
            if (Lifecycle::FOREIGN === Lifecycle::ownership($sessionId, PaymentFacts::sessionId($payment))) {
                $this->events->event('webhook.relation_changed_in_lock', ['event_id' => $eventId]);
                return;
            }
            if ('' !== $eventId) {
                PaymentFacts::rememberProcessedEvent($payment, $eventId);
            }
            $transition($order);
        } finally {
            $this->orderLock->release($orderId);
        }
    }

    /**
     * The session id a session-scoped payload speaks for: its own `id` field, or empty when the
     * payload carries none.
     *
     * @param array<string,mixed> $session
     */
    private static function sessionIdFrom(array $session): string
    {
        return isset($session['id']) && is_string($session['id']) ? trim($session['id']) : '';
    }

    /**
     * The checkout session id a payment-intent payload speaks for: its own `checkoutSessionId`
     * field, or the nested session's id -- never the payload's own `id`, which is the payment
     * intent's own id, not a session id.
     *
     * @param array<string,mixed> $paymentIntent
     */
    private static function sessionIdFromPaymentIntent(array $paymentIntent): string
    {
        if (isset($paymentIntent['checkoutSessionId']) && is_string($paymentIntent['checkoutSessionId'])) {
            return trim($paymentIntent['checkoutSessionId']);
        }
        if (isset($paymentIntent['checkoutSession']) && is_array($paymentIntent['checkoutSession'])
            && isset($paymentIntent['checkoutSession']['id']) && is_string($paymentIntent['checkoutSession']['id'])
        ) {
            return trim($paymentIntent['checkoutSession']['id']);
        }
        return '';
    }

    /**
     * A fresh order object loaded by id, bypassing any cached instance a repository elsewhere in
     * this request already holds -- the whole point of reloading under the lock is to see
     * whatever the previous holder just saved, which a cached instance would hide.
     */
    public function reload(int $orderId): ?Order
    {
        /** @var Order $order */
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        return $order->getId() ? $order : null;
    }
}
