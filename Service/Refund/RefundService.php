<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Refund;

use Magento\Framework\Phrase;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Sales\Model\Order\Payment;
use XPayEG\Payment\Model\ApiClientFactory;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\IdempotencyKey;
use XPayEG\Payment\XPay\Money;
use XPayEG\Payment\XPay\RefundCheck;
use XPayEG\Payment\XPay\Registry\ErrorCodes;
use XPayEG\Payment\XPay\Registry\RefundReason;
use XPayEG\Payment\XPay\Registry\RefundStatus;

/**
 * Submits the credit memo's own Refund button as one XPay refund.
 *
 * The credit memo already exists by the time this runs -- built and validated by Magento's own
 * admin screen -- so this never decides what to refund, only how to state it to the platform and
 * how to read the answer. Everything this records lives on the payment's own ledger, next to the
 * facts payment time already wrote there, so a later refund and a mirrored dashboard one settle
 * against the very same figures.
 *
 * A failure throws inside the credit memo's own transaction, which rolls the order back, so
 * nothing added to the order on a failure path would ever be saved. Each failure is written to
 * the log instead, whatever the Diagnostic logging setting says.
 */
class RefundService
{
    private ApiClientFactory $apiClientFactory;

    private EventSinkInterface $events;

    public function __construct(ApiClientFactory $apiClientFactory, EventSinkInterface $events)
    {
        $this->apiClientFactory = $apiClientFactory;
        $this->events = $events;
    }

    /**
     * @throws CommandException When the platform refuses, disagrees, or cannot be reached.
     */
    public function refund(Payment $payment): void
    {
        $order = $payment->getOrder();
        $creditmemo = $payment->getCreditmemo();
        if (null === $creditmemo) {
            throw new CommandException(__('Refund amount is required.'));
        }

        $intentId = PaymentFacts::paymentIntentId($payment);
        if (null === $intentId) {
            throw new CommandException(
                $this->apiMessage(ApiException::notConfigured('payment intent for this order'))
            );
        }

        $baseCurrency = strtoupper((string) $order->getBaseCurrencyCode());
        $requestedAmount = Money::fromMagentoDecimal($creditmemo->getBaseGrandTotal(), $baseCurrency);

        $recordedCount = count(PaymentFacts::refundLedger($payment));

        // The amount is stated in the base currency, always. XPay reads a refund amount in the
        // payment's price currency, which is the base currency the session was created in, and
        // converts what goes back to the card itself.
        $body = [
            'paymentIntentId' => $intentId,
            'reason' => RefundReason::REQUESTED_BY_CUSTOMER,
            'amount' => $requestedAmount,
        ];
        $key = IdempotencyKey::refund((string) $order->getEntityId(), $recordedCount, $requestedAmount);

        try {
            $refund = $this->apiClientFactory->create()->createRefund($body, $key);
        } catch (ApiException $e) {
            $this->events->error('refund.not_completed', [
                'order_id' => (int) $order->getEntityId(),
                'code' => $e->getErrorCode(),
            ]);
            throw new CommandException($this->apiMessage($e));
        }

        $status = isset($refund['status']) && is_string($refund['status']) ? $refund['status'] : '';
        $refundId = isset($refund['id']) && is_string($refund['id']) ? $refund['id'] : '';

        if (RefundStatus::SUCCEEDED === $status) {
            if (RefundCheck::mismatch($refund, $requestedAmount, $baseCurrency)) {
                $this->events->error('refund.result_mismatch', [
                    'order_id' => (int) $order->getEntityId(),
                    'refund_id' => $refundId,
                    'expected_amount' => $requestedAmount,
                    'expected_currency' => $baseCurrency,
                    'refunded_amount' => Money::parseMinor($refund['amount'] ?? null),
                    'refunded_currency' => $refund['currency'] ?? null,
                ]);
                throw new CommandException(
                    __(
                        'XPay completed this refund with a different amount or currency than requested, '
                        . 'so it was not recorded in Magento. Check the payment in your XPay dashboard '
                        . 'before doing anything else.'
                    )
                );
            }

            PaymentFacts::appendRefundLedgerEntry($payment, $refundId, $requestedAmount);
            if ('' !== $refundId) {
                $payment->setTransactionId($refundId);
            }
            $reason = (string) $creditmemo->getCustomerNote();
            $order->addCommentToStatusHistory(
                (string) __(
                    'XPay refund of %1 submitted (%2). Reason: %3',
                    $order->getBaseCurrency()->formatTxt(Money::fromMinor($requestedAmount, $baseCurrency)),
                    '' !== $refundId ? $refundId : '—',
                    '' !== $reason ? $reason : '—'
                ),
                false,
                false
            );
            $this->events->event('refund.submitted', [
                'order_id' => (int) $order->getEntityId(),
                'intent_id' => $intentId,
                'refund_id' => $refundId,
                'amount' => $requestedAmount,
                'currency' => $baseCurrency,
            ]);
            return;
        }

        $this->events->error('refund.not_completed', [
            'order_id' => (int) $order->getEntityId(),
            'refund_id' => $refundId,
            'status' => $status,
        ]);

        if (in_array($status, RefundStatus::IN_FLIGHT, true)) {
            throw new CommandException(
                __(
                    'XPay accepted this refund and is still processing it. Do not submit it again. '
                    . 'Check the payment in your XPay dashboard and record the refund here once it completes.'
                )
            );
        }

        throw new CommandException(
            __(
                'XPay accepted the request but did not complete the refund. Check the payment in your '
                . 'XPay dashboard before retrying.'
            )
        );
    }

    private function apiMessage(ApiException $e): Phrase
    {
        if (ErrorCodes::TRANSPORT_ERROR === $e->getErrorCode()) {
            return __(
                'Could not reach XPay to confirm this refund. It may still have gone through: check the '
                . 'payment in your XPay dashboard before retrying.'
            );
        }
        if (ErrorCodes::API_RESOURCE_INVALID_STATE === $e->getErrorCode()) {
            return __(
                'XPay cannot refund this payment in its current state. Check the payment in your XPay dashboard.'
            );
        }

        $message = $e->getMessage();
        if ('' !== $e->getDocUrl()) {
            $message .= ' — ' . $e->getDocUrl();
        }
        return new Phrase($message);
    }
}
