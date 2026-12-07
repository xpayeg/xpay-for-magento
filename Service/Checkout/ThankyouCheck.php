<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Checkout;

use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Sales\Model\Order;
use XPayEG\Payment\Model\ApiClientFactory;
use XPayEG\Payment\Service\OrderSync\OrderSync;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\Service\OrderSync\Transitions;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Registry\PaymentStatus;
use XPayEG\Payment\XPay\Registry\SessionStatus;

/**
 * The payment check and the payment-state notice for Magento's success page, in this order: the
 * stored session is read once and a paid one is applied through the order writer, then the
 * shopper is told where the order stands. Core renders the success page once per checkout, so
 * this runs once on return.
 */
class ThankyouCheck
{
    private CheckoutService $checkoutService;

    private ApiClientFactory $apiClientFactory;

    private OrderSync $orderSync;

    private MessageManagerInterface $messageManager;

    private EventSinkInterface $events;

    public function __construct(
        CheckoutService $checkoutService,
        ApiClientFactory $apiClientFactory,
        OrderSync $orderSync,
        MessageManagerInterface $messageManager,
        EventSinkInterface $events
    ) {
        $this->checkoutService = $checkoutService;
        $this->apiClientFactory = $apiClientFactory;
        $this->orderSync = $orderSync;
        $this->messageManager = $messageManager;
        $this->events = $events;
    }

    public function run(?Order $order): void
    {
        if (null === $order || !$this->checkoutService->isXpayOrder($order)) {
            return;
        }
        $this->verify($order);
        $this->notice($order);
    }

    /**
     * Re-reads the stored session with the shopper-facing timeout and applies it when it is
     * complete and paid. An invoiced order is skipped before any API call; a failed read changes
     * nothing; a busy order lock leaves the payment to whoever holds it.
     */
    private function verify(Order $order): void
    {
        if ($order->hasInvoices()) {
            return;
        }
        $payment = $order->getPayment();
        $sessionId = null !== $payment ? PaymentFacts::sessionId($payment) : null;
        if (null === $sessionId) {
            return;
        }

        try {
            $session = $this->apiClientFactory->create()->getCheckoutSession(
                $sessionId,
                ApiClient::SHOPPER_READ_TIMEOUT_SECONDS
            );
        } catch (ApiException $e) {
            $this->events->event('checkout.thankyou_check_failed', [
                'order_id' => (int) $order->getEntityId(),
                'code' => $e->getErrorCode(),
            ]);
            return;
        }

        if (SessionStatus::COMPLETE !== ($session['status'] ?? null)
            || PaymentStatus::PAID !== ($session['paymentStatus'] ?? null)
        ) {
            return;
        }
        $this->orderSync->markPaid((int) $order->getEntityId(), $session, Transitions::VIA_THANKYOU);
    }

    /**
     * Tells the shopper where the order stands, from a fresh read of it: the awaiting-payment
     * sentence for a deferred reference, "still being confirmed" only while the order is still
     * pending payment, and nothing for any other state.
     */
    private function notice(Order $order): void
    {
        $fresh = $this->orderSync->reload((int) $order->getEntityId()) ?? $order;
        if ($fresh->hasInvoices()) {
            return;
        }
        if (Transitions::STATUS_AWAITING_PAYMENT === $fresh->getStatus()) {
            $this->messageManager->addNoticeMessage(__(
                'Your order is reserved and waiting for your payment reference to be paid, for example at a Fawry point or in the Fawry app. '
                . 'We confirm automatically the moment it is paid and email you then. '
                . 'Nothing ships before that confirmation.'
            ));
            return;
        }
        if (Order::STATE_PENDING_PAYMENT !== $fresh->getState()) {
            return;
        }
        $this->messageManager->addNoticeMessage(__(
            'Your payment is still being confirmed. Usually under a minute. '
            . 'We will email you the moment it is confirmed.'
        ));
    }
}
