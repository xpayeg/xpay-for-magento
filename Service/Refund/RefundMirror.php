<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Refund;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Phrase;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use Magento\Sales\Model\Order\Validation\CanRefund;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use XPayEG\Payment\Model\OrderLock;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Lifecycle;
use XPayEG\Payment\XPay\Money;
use XPayEG\Payment\XPay\Registry\RefundStatus;

/**
 * Reflects a refund the platform settled outside this store's own Refund button -- issued from
 * the XPay dashboard, or this store's own refund whose confirmation never arrived -- into an
 * offline credit memo. Moves no money and calls the platform for nothing: the money already
 * moved, and this only makes the order's own record agree with it.
 *
 * Every entry point takes this order's lock, reloads it fresh and dedupes against the same
 * refund ledger {@see \XPayEG\Payment\Service\Refund\RefundService} appends to, so a redelivered
 * event, or this store's own refund reported back by the platform, never mirrors twice.
 */
class RefundMirror
{
    /** Seconds to wait for another delivery already holding this order's lock. */
    private const WAIT_SECONDS = 5;

    private OrderLock $orderLock;

    private OrderFactory $orderFactory;

    private CreditmemoFactory $creditmemoFactory;

    private CreditmemoManagementInterface $creditmemoManagement;

    private EventSinkInterface $events;

    private ResourceConnection $resourceConnection;

    private OrderResource $orderResource;

    private PriceCurrencyInterface $priceCurrency;

    private CreditmemoSender $creditmemoSender;

    private CanRefund $canRefund;

    public function __construct(
        OrderLock $orderLock,
        OrderFactory $orderFactory,
        CreditmemoFactory $creditmemoFactory,
        CreditmemoManagementInterface $creditmemoManagement,
        EventSinkInterface $events,
        ResourceConnection $resourceConnection,
        OrderResource $orderResource,
        PriceCurrencyInterface $priceCurrency,
        CreditmemoSender $creditmemoSender,
        CanRefund $canRefund
    ) {
        $this->orderLock = $orderLock;
        $this->orderFactory = $orderFactory;
        $this->creditmemoFactory = $creditmemoFactory;
        $this->creditmemoManagement = $creditmemoManagement;
        $this->events = $events;
        $this->resourceConnection = $resourceConnection;
        $this->orderResource = $orderResource;
        $this->priceCurrency = $priceCurrency;
        $this->creditmemoSender = $creditmemoSender;
        $this->canRefund = $canRefund;
    }

    /**
     * `charge.refunded`: every settled refund on the charge, oldest first, that carries an id and
     * is not already on this order's ledger. Each new credit memo is emailed to the shopper once
     * the batch is saved and the order lock is released.
     *
     * @param array<string,mixed> $charge
     */
    public function mirrorChargeRefunds(int $orderId, array $charge): void
    {
        foreach ($this->mirrorUnderLock($orderId, $charge) as $creditmemo) {
            $this->creditmemoSender->send($creditmemo);
        }
    }

    /**
     * @param array<string,mixed> $charge
     *
     * @return Creditmemo[] The credit memos created.
     */
    private function mirrorUnderLock(int $orderId, array $charge): array
    {
        if (!$this->orderLock->acquire($orderId, self::WAIT_SECONDS)) {
            throw ApiException::orderLockBusy();
        }
        try {
            $order = $this->reload($orderId);
            $payment = null !== $order ? $order->getPayment() : null;
            if (null === $order || null === $payment) {
                return [];
            }

            $pending = self::unrecordedRefunds($charge, PaymentFacts::refundIds($payment));
            if ([] === $pending) {
                return [];
            }

            $baseCurrency = strtoupper((string) $order->getBaseCurrencyCode());
            $creditmemos = [];

            // Each credit memo commits its own save, but the ledger reaches disk only with the order
            // save below. One outer transaction (nested ones join it) keeps the credit memos and the
            // ledger together, so a failed batch leaves nothing a redelivery would duplicate.
            $connection = $this->resourceConnection->getConnection('sales');
            $connection->beginTransaction();
            try {
                foreach ($pending as $entry) {
                    $refundId = $entry['id'];
                    $refund = $entry['refund'];
                    $baseAmount = self::amountInBaseCurrency($refund, $baseCurrency);

                    if (null === $baseAmount) {
                        $order->addCommentToStatusHistory(
                            (string) __(
                                'XPay refunded this order from the dashboard (%1), in a currency this order '
                                . 'is not in. Check the amount in your XPay dashboard and record the refund '
                                . 'here manually.',
                                $refundId
                            ),
                            false,
                            false
                        );
                    } else {
                        $baseDecimal = (float) Money::fromMinor($baseAmount, $baseCurrency);
                        $refusal = $this->refusal($order, $baseDecimal);
                        if (null !== $refusal) {
                            $order->addCommentToStatusHistory(
                                (string) __(
                                    'XPay refunded this order from the dashboard (%1), but the refund could '
                                    . 'not be recorded here: %2. Record it manually.',
                                    $refundId,
                                    $refusal
                                ),
                                false,
                                false
                            );
                        } else {
                            $creditmemo = $this->createOfflineCreditmemo($order, $baseDecimal, $refundId);
                            $creditmemos[] = $creditmemo;
                            $order->addCommentToStatusHistory(
                                (string) __(
                                    'XPay refund of %1 issued from your XPay dashboard was recorded here (%2).',
                                    $order->getBaseCurrency()->formatTxt($baseDecimal),
                                    $refundId
                                ),
                                false,
                                false
                            );
                        }
                    }

                    PaymentFacts::appendRefundLedgerEntry($payment, $refundId, $baseAmount);
                }

                $this->orderResource->save($order);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }

            $this->events->event('refund.mirrored', ['order_id' => $orderId, 'count' => count($pending)]);
            return $creditmemos;
        } finally {
            $this->orderLock->release($orderId);
        }
    }

    /**
     * The settled refunds of a charge that still need recording, oldest first. The charge states
     * its refunds newest first; reversing walks them in the order the money actually moved, so a
     * partial refund followed by the one that completes it lands on the ledger in that order. A
     * refund with no id, or whose id is already on the ledger (or earlier in this same list), is
     * left out.
     *
     * @param array<string,mixed> $charge
     * @param string[]            $ledgerIds
     *
     * @return array<int,array{id:string,refund:array<string,mixed>}>
     */
    private static function unrecordedRefunds(array $charge, array $ledgerIds): array
    {
        $refunds = isset($charge['refunds']) && is_array($charge['refunds']) ? $charge['refunds'] : [];
        $pending = [];
        foreach (array_reverse($refunds) as $refund) {
            if (!is_array($refund) || RefundStatus::SUCCEEDED !== ($refund['status'] ?? null)) {
                continue;
            }
            $refundId = isset($refund['id']) && is_string($refund['id']) ? trim($refund['id']) : '';
            if ('' === $refundId || in_array($refundId, $ledgerIds, true)) {
                continue;
            }
            $ledgerIds[] = $refundId;
            $pending[] = ['id' => $refundId, 'refund' => $refund];
        }
        return $pending;
    }

    /**
     * Why Magento would not take a credit memo for this amount, or null when it would. Two checks,
     * both Magento's own: the order check its order refund interface runs (the order's state, and
     * whether anything paid is left to refund), and the money limit the credit memo service
     * enforces before it opens its transaction. The service does not look at the order's state
     * itself, so the first check is what keeps a credit memo off a cancelled or held order; asking
     * both before creating anything lets a refusal become a note instead of an exception that
     * would roll the whole batch back.
     *
     * Magento's sentences may end in a full stop and the note's own text adds one after them, so
     * a final full stop is left off.
     */
    private function refusal(Order $order, float $baseDecimal): ?string
    {
        $messages = $this->canRefund->validate($order);
        if ([] !== $messages) {
            return rtrim((string) reset($messages), '.');
        }

        $baseWanted = $this->hundredths($order->getBaseTotalRefunded() + $baseDecimal);
        if ($baseWanted > $this->hundredths($order->getBaseTotalPaid())) {
            return rtrim((string) new Phrase(
                'The most money available to refund is %1.',
                [$order->getBaseCurrency()->formatTxt($order->getBaseTotalPaid() - $order->getBaseTotalRefunded())]
            ), '.');
        }
        return null;
    }

    /**
     * An amount in hundredths, rounded the way the credit memo service rounds before it compares.
     *
     * @param float|string $amount
     */
    private function hundredths($amount): int
    {
        return (int) round($this->priceCurrency->round($amount) * 100);
    }

    /**
     * `refund.failed`: money never reached the customer, so there is nothing to reconcile in the
     * order's own totals -- a comment and a log line record it for a human. Dedupes by event id
     * through the same primitives `OrderSync::apply()` uses, so a redelivery adds neither.
     *
     * @param array<string,mixed> $refund
     */
    public function noteFailed(int $orderId, array $refund, string $eventId = ''): void
    {
        if (!$this->orderLock->acquire($orderId, self::WAIT_SECONDS)) {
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

            $refundId = isset($refund['id']) && is_string($refund['id']) ? trim($refund['id']) : '';
            $reason = isset($refund['failureReason']) && is_string($refund['failureReason'])
                ? $refund['failureReason']
                : '';

            $order->addCommentToStatusHistory(
                (string) __(
                    'XPay refund %1 failed (%2). No money was returned to the customer. Check the refund in '
                    . 'your XPay dashboard.',
                    '' !== $refundId ? $refundId : '—',
                    '' !== $reason ? $reason : 'unknown'
                ),
                false,
                false
            );
            if ('' !== $eventId) {
                PaymentFacts::rememberProcessedEvent($payment, $eventId);
            }
            $this->orderResource->save($order);

            $this->events->event('refund.failed_event', [
                'order_id' => $orderId,
                'refund_id' => $refundId,
                'reason' => $reason,
            ]);
        } finally {
            $this->orderLock->release($orderId);
        }
    }

    /**
     * An offline credit memo for exactly one refund's base-currency amount: no item quantities,
     * returning nothing to stock, refunded with no gateway call because the money already moved,
     * carrying the refund id as its own transaction and a comment naming the refund. When it
     * leaves nothing to refund the order is closed, the same two calls Magento's own state
     * handler makes for an order with nothing left to ship.
     *
     * The credit memo's base amount is the refund's own, and its order-currency amount is the
     * refund's share of what the order paid, from the order's own paid totals: the order's stored
     * conversion rate keeps only four decimals, too coarse to turn a full refund back into the
     * amount paid, and a fully refunded order that is a few cents short stays refundable. The
     * refund that takes the last of the base amount takes exactly what is left of the amount paid.
     */
    private function createOfflineCreditmemo(Order $order, float $baseDecimal, string $refundId): Creditmemo
    {
        $qtys = [];
        foreach ($order->getAllItems() as $item) {
            $qtys[$item->getItemId()] = 0;
        }

        $creditmemo = $this->creditmemoFactory->createByOrder($order, [
            'qtys' => $qtys,
            'shipping_amount' => 0,
            'adjustment_positive' => $baseDecimal,
        ]);
        // Magento derives the order-currency side from the base figure through the order's
        // four-decimal rate. With no items and no shipping the grand total is the adjustment, so
        // both carry the refund's share of the amount paid.
        $orderDecimal = $this->orderShare($order, $baseDecimal);
        $creditmemo->setData('adjustment_positive', $orderDecimal);
        $creditmemo->setData('adjustment', $orderDecimal);
        $creditmemo->setGrandTotal($orderDecimal);
        $creditmemo->addComment((string) __('XPay dashboard refund %1', $refundId), false, false);

        $order->getPayment()->setTransactionId($refundId);

        $this->creditmemoManagement->refund($creditmemo, true);

        if (!$order->canCreditmemo()) {
            $order->setState(Order::STATE_CLOSED)
                ->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_CLOSED));
        }

        return $creditmemo;
    }

    /**
     * The part of the order's paid amount, in the order's currency, that a base-currency amount
     * stands for. The refund that takes the last of the base amount paid takes the last of the
     * amount paid too: rounding each part refund's own share can add up to a cent more or less
     * than was paid, and either leaves the order's own totals disagreeing with its base ones.
     */
    private function orderShare(Order $order, float $baseDecimal): float
    {
        $baseTotalPaid = (float) $order->getBaseTotalPaid();
        if ($baseTotalPaid <= 0.0) {
            return $baseDecimal;
        }

        $currency = strtoupper((string) $order->getBaseCurrencyCode());
        $left = Money::fromMagentoDecimal($baseTotalPaid, $currency)
            - Money::fromMagentoDecimal((float) $order->getBaseTotalRefunded(), $currency);
        if (Money::fromMagentoDecimal($baseDecimal, $currency) === $left) {
            return round((float) $order->getTotalPaid() - (float) $order->getTotalRefunded(), 2);
        }

        return round($baseDecimal * (float) $order->getTotalPaid() / $baseTotalPaid, 2);
    }

    /**
     * The refund's own amount, in the order's base currency, or null when it cannot be stated
     * without guessing: the refund's top-level amount, when its top-level currency is the base
     * currency.
     *
     * @param array<string,mixed> $refund
     */
    private static function amountInBaseCurrency(array $refund, string $baseCurrency): ?int
    {
        $currency = isset($refund['currency']) && is_string($refund['currency'])
            ? strtoupper($refund['currency'])
            : '';
        if ($baseCurrency !== $currency) {
            return null;
        }
        return Money::parseMinor($refund['amount'] ?? null);
    }

    private function reload(int $orderId): ?Order
    {
        /** @var Order $order */
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        return $order->getId() ? $order : null;
    }
}
