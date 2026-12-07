<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\OrderSync;

use Magento\Directory\Model\CurrencyFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\CustomerIds;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Money;
use XPayEG\Payment\XPay\Registry\PaymentStatus;

/**
 * The state transitions a payment event can drive an order through. Every method here assumes
 * its caller already holds this order's lock and has just reloaded it. Nothing here acquires a
 * lock, reloads, or dedupes an event id; each transition saves the order through the order
 * resource model when it is done, so the caller has nothing left to persist.
 */
class Transitions
{
    /** The status this module adds under Magento's own `pending_payment` state. */
    public const STATUS_AWAITING_PAYMENT = 'xpayeg_awaiting_payment';

    /** Where a payment confirmation came from, named in the confirmation note. */
    public const VIA_WEBHOOK = 'webhook';
    public const VIA_THANKYOU = 'thankyou';
    public const VIA_SESSION_CHECK = 'session-check';

    private EventSinkInterface $events;

    private CustomerIds $customerIds;

    private OrderSender $orderSender;

    private CurrencyFactory $currencyFactory;

    private OrderResource $orderResource;

    public function __construct(
        EventSinkInterface $events,
        CustomerIds $customerIds,
        OrderSender $orderSender,
        CurrencyFactory $currencyFactory,
        OrderResource $orderResource
    ) {
        $this->events = $events;
        $this->customerIds = $customerIds;
        $this->orderSender = $orderSender;
        $this->currencyFactory = $currencyFactory;
        $this->orderResource = $orderResource;
    }

    /**
     * A COMPLETE-and-paid (or no-payment-required) session, or the deferred reference's own later
     * success. Idempotent: an order that already carries an invoice has already been paid, once,
     * and nothing here runs a second time for it.
     *
     * @param array<string,mixed> $session
     * @param string              $via     One of the VIA_ constants.
     */
    public function markPaid(Order $order, array $session, string $via): void
    {
        if ($order->hasInvoices()) {
            $this->orderResource->save($order);
            return;
        }

        $paymentStatus = isset($session['paymentStatus']) && is_string($session['paymentStatus'])
            ? $session['paymentStatus']
            : '';
        // A session that states its status and it is neither paid nor free has moved no money,
        // whatever else it says. An absent status passes: the amount check below still guards
        // the figures.
        if ('' !== $paymentStatus
            && PaymentStatus::PAID !== $paymentStatus
            && PaymentStatus::NO_PAYMENT_REQUIRED !== $paymentStatus
        ) {
            $this->events->error('order_sync.unpaid_session_refused', [
                'order_id' => (int) $order->getEntityId(),
                'payment_status' => $paymentStatus,
                'via' => $via,
            ]);
            $this->orderResource->save($order);
            return;
        }

        $payment = $order->getPayment();

        PaymentFacts::recordIds($payment, $session);
        $this->rememberCustomer($order, $payment, $session);

        if (Order::STATE_CANCELED === $order->getState()) {
            $this->parkPaidAfterCancel($order, $payment, $session);
            return;
        }

        $charge = Money::sessionPrice($session);
        if (null !== $charge) {
            // The session was created for the base grand total in the base currency, so that is
            // what it must state.
            $baseCurrency = strtoupper((string) $order->getBaseCurrencyCode());
            $expectedAmount = Money::fromMagentoDecimal((string) $order->getBaseGrandTotal(), $baseCurrency);
            if ($baseCurrency !== $charge['currency'] || $expectedAmount !== $charge['amount']) {
                $this->holdForAmountMismatch($order, $payment, $charge, $expectedAmount, $baseCurrency);
                return;
            }
        }

        // The money has arrived and agrees with the order, so a hold the merchant put on it is
        // released: the capture notification keeps any state other than new or pending.
        if (Order::STATE_HOLDED === $order->getState()) {
            $order->unhold();
        }

        $this->completePayment($order, $payment, $session, $via);
    }

    /**
     * A deferred payment reference (a Fawry code) was issued: the shopper finished checkout but
     * no money has moved yet. Only from `pending_payment`, and only once.
     *
     * @param array<string,mixed> $session
     */
    public function markAwaitingPayment(Order $order, array $session): void
    {
        if (Order::STATE_PENDING_PAYMENT !== $order->getState()) {
            $this->events->event('order_sync.awaiting_payment_refused', [
                'order_id' => (int) $order->getEntityId(),
                'status' => (string) $order->getStatus(),
            ]);
            $this->orderResource->save($order);
            return;
        }

        $payment = $order->getPayment();
        if (PaymentFacts::hasMarker($payment, PaymentFacts::AWAITING_PAYMENT)) {
            $this->orderResource->save($order);
            return;
        }

        PaymentFacts::setMarker($payment, PaymentFacts::AWAITING_PAYMENT);
        $order->addCommentToStatusHistory(OrderNotes::awaitingPayment(), self::STATUS_AWAITING_PAYMENT, false);
        $this->events->event('order_sync.awaiting_payment', ['order_id' => (int) $order->getEntityId()]);
        $this->orderResource->save($order);
    }

    /**
     * The deferred reference died unpaid. Cancelled, not left payable: nothing in this module
     * gives a shopper a way to pay a dead order again, so a live reference is the only path that
     * still leads to money, and this order no longer has one.
     *
     * @param array<string,mixed> $session
     */
    public function markAsyncFailed(Order $order, array $session): void
    {
        if (Order::STATE_PENDING_PAYMENT !== $order->getState()) {
            $this->orderResource->save($order);
            return;
        }

        $order->cancel();
        $intent = isset($session['paymentIntent']) && is_array($session['paymentIntent']) ? $session['paymentIntent'] : [];
        $order->addCommentToStatusHistory(OrderNotes::asyncFailed($intent), false, false);
        $this->events->event('order_sync.async_payment_failed', ['order_id' => (int) $order->getEntityId()]);
        $this->orderResource->save($order);
    }

    /**
     * The checkout session expired without payment. Refused when a payment intent is already
     * recorded (money moved for this order on some other session, and cancelling now would bury
     * it) or when the awaiting-payment marker is set (a live deferred reference belongs to the
     * async events, not this one) or when the order already left `pending_payment`.
     *
     * @param array<string,mixed> $session
     */
    public function markExpired(Order $order, array $session = []): void
    {
        $payment = $order->getPayment();
        if (null !== PaymentFacts::paymentIntentId($payment)
            || PaymentFacts::hasMarker($payment, PaymentFacts::AWAITING_PAYMENT)
            || Order::STATE_PENDING_PAYMENT !== $order->getState()
        ) {
            $this->orderResource->save($order);
            return;
        }

        $order->cancel();
        $order->addCommentToStatusHistory(OrderNotes::expired($session), false, false);
        $this->events->event('order_sync.session_expired', ['order_id' => (int) $order->getEntityId()]);
        $this->orderResource->save($order);
    }

    /**
     * A single declined attempt: a note and a log line, never a state change -- the shopper may
     * still succeed on a later attempt, and nothing on a paid order, where a straggler decline is
     * noise.
     *
     * @param array<string,mixed> $paymentIntent
     */
    public function noteDeclined(Order $order, array $paymentIntent): void
    {
        if ($order->hasInvoices()) {
            $this->orderResource->save($order);
            return;
        }

        $order->addCommentToStatusHistory(OrderNotes::declined($paymentIntent), false, false);
        $this->events->event('order_sync.payment_failed', [
            'order_id' => (int) $order->getEntityId(),
            'code' => OrderNotes::declineCode($paymentIntent),
        ]);
        $this->orderResource->save($order);
    }

    /**
     * @param array<string,mixed> $session
     */
    private function parkPaidAfterCancel(Order $order, Payment $payment, array $session): void
    {
        if (!PaymentFacts::hasMarker($payment, PaymentFacts::PAID_AFTER_CANCEL)) {
            PaymentFacts::setMarker($payment, PaymentFacts::PAID_AFTER_CANCEL);
            $this->events->error('order_sync.paid_after_cancel', [
                'order_id' => (int) $order->getEntityId(),
                'payment_intent_id' => (string) PaymentFacts::paymentIntentId($payment),
            ]);
            $charge = Money::sessionPrice($session);
            $amount = null === $charge ? null : $this->formatAmount($charge['amount'], $charge['currency']);
            $order->addCommentToStatusHistory(OrderNotes::paidAfterCancel($amount), false, false);
            $this->recordCaptureTransaction($payment);
        }
        $this->orderResource->save($order);
    }

    /**
     * @param array{amount:int,currency:string} $charge
     */
    private function holdForAmountMismatch(Order $order, Payment $payment, array $charge, int $expectedAmount, string $expectedCurrency): void
    {
        // An order already on hold (the merchant's own hold, or an earlier delivery) gets neither a
        // second log record nor a second note. Once the merchant releases it, a payment that still
        // disagrees holds it again. The capture transaction is recorded on every pass: it finds
        // the row it already made.
        if (Order::STATE_HOLDED !== $order->getState()) {
            $this->events->event('order_sync.amount_mismatch', [
                'order_id' => (int) $order->getEntityId(),
                'charged_amount' => $charge['amount'],
                'charged_currency' => $charge['currency'],
                'expected_amount' => $expectedAmount,
                'expected_currency' => $expectedCurrency,
            ]);
            $order->hold();
            $order->addCommentToStatusHistory(
                OrderNotes::mismatch(
                    $this->formatAmount($charge['amount'], $charge['currency']),
                    $this->formatAmount($expectedAmount, $expectedCurrency)
                ),
                false,
                false
            );
        }
        $this->recordCaptureTransaction($payment);
        $this->orderResource->save($order);
    }

    /**
     * @param array<string,mixed> $session
     */
    private function completePayment(Order $order, Payment $payment, array $session, string $via): void
    {
        $transactionId = PaymentFacts::paymentIntentId($payment);
        if (null === $transactionId || '' === $transactionId) {
            $transactionId = isset($session['id']) && is_string($session['id']) ? $session['id'] : '';
        }
        if ('' !== $transactionId) {
            $payment->setTransactionId($transactionId);
        }
        $payment->registerCaptureNotification($order->getBaseTotalDue(), true);

        $order->addCommentToStatusHistory(
            OrderNotes::confirmed($via, PaymentFacts::paymentIntentId($payment)),
            false,
            false
        );
        $this->events->event('order_sync.paid', [
            'order_id' => (int) $order->getEntityId(),
            'payment_intent_id' => $transactionId,
            'via' => $via,
        ]);

        $this->orderResource->save($order);
        $this->orderSender->send($order);
    }

    /**
     * An amount in plain text, in its own currency: the symbol or code the store's locale prints
     * and the locale's decimals.
     */
    private function formatAmount(int $minor, string $currency): string
    {
        return (string) $this->currencyFactory->create()->load($currency)->formatTxt(Money::fromMinor($minor, $currency));
    }

    /**
     * Records the capture transaction under the payment intent id on an order the payment does
     * not complete, so a refund event naming that intent finds the order. The transaction is
     * saved with the order the caller already saves.
     */
    private function recordCaptureTransaction(Payment $payment): void
    {
        $intentId = PaymentFacts::paymentIntentId($payment);
        if (null === $intentId) {
            return;
        }
        $payment->setTransactionId($intentId);
        $payment->addTransaction(Transaction::TYPE_CAPTURE, null, true);
    }

    /**
     * @param array<string,mixed> $session
     */
    private function rememberCustomer(Order $order, Payment $payment, array $session): void
    {
        $customerId = PaymentFacts::customerIdFromSession($session);
        if (null === $customerId) {
            return;
        }
        PaymentFacts::setCustomerId($payment, $customerId);

        $magentoCustomerId = (int) $order->getCustomerId();
        if ($magentoCustomerId <= 0 || !isset($session['livemode'])) {
            return;
        }
        $plane = $session['livemode'] ? Config::PLANE_LIVE : Config::PLANE_TEST;
        $this->customerIds->remember($magentoCustomerId, $plane, $customerId);
    }
}
