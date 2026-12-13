<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Webhook;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\WebhookState;
use XPayEG\Payment\Service\Checkout\CheckoutService;
use XPayEG\Payment\Service\OrderSync\OrderSync;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\Service\OrderSync\Transitions;
use XPayEG\Payment\Service\Refund\RefundMirror;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Lifecycle;
use XPayEG\Payment\XPay\Registry\ErrorCodes;
use XPayEG\Payment\XPay\Registry\EventNames;
use XPayEG\Payment\XPay\Registry\PaymentStatus;
use XPayEG\Payment\XPay\Signature;

/**
 * The one public route every XPay webhook delivery reaches (`xpayeg/webhook/index`, front name
 * `xpayeg`). A public, unauthenticated, internet-facing endpoint: the signature header is the
 * only trust boundary, and every branch that is not a proven-valid, well-formed, subscribed event
 * answers without ever touching an order.
 */
class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Event types whose `data.object` carries (or itself is, for a payment intent) a checkout
     * session id this order must own before anything in the payload is trusted.
     */
    private const SESSION_SCOPED = [
        EventNames::CHECKOUT_SESSION_COMPLETED,
        EventNames::CHECKOUT_SESSION_EXPIRED,
        EventNames::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
        EventNames::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
        EventNames::PAYMENT_INTENT_FAILED,
    ];

    /**
     * `charge.refunded` locates its order through the capture transaction whose id is the
     * charge's payment intent id, never through the session metadata every other family carries;
     * `refund.failed` is looked up the same way.
     */
    private const REFUND_FAMILY = [
        EventNames::CHARGE_REFUNDED,
        EventNames::REFUND_FAILED,
    ];

    private HttpRequest $request;

    private JsonFactory $resultJsonFactory;

    private Config $config;

    private WebhookState $webhookState;

    private EventSinkInterface $events;

    private OrderSync $orderSync;

    private RefundMirror $refundMirror;

    private TransactionRepositoryInterface $transactionRepository;

    private SearchCriteriaBuilder $searchCriteriaBuilder;

    private CheckoutService $checkoutService;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        Config $config,
        WebhookState $webhookState,
        EventSinkInterface $events,
        OrderSync $orderSync,
        RefundMirror $refundMirror,
        TransactionRepositoryInterface $transactionRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        CheckoutService $checkoutService
    ) {
        $this->request = $request;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->config = $config;
        $this->webhookState = $webhookState;
        $this->events = $events;
        $this->orderSync = $orderSync;
        $this->refundMirror = $refundMirror;
        $this->transactionRepository = $transactionRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->checkoutService = $checkoutService;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function execute(): ResultInterface
    {
        $rawBody = (string) $this->request->getContent();
        $header = $this->request->getHeader('XPay-Signature');
        $header = is_string($header) ? $header : '';
        $secret = $this->config->webhookSecret() ?? '';

        try {
            Signature::verify($rawBody, $header, $secret, time());
        } catch (ApiException $e) {
            return $this->onSignatureFailure($e, $header);
        }

        $event = json_decode($rawBody, true);
        $payload = is_array($event) && isset($event['data']) && is_array($event['data'])
            ? ($event['data']['object'] ?? null)
            : null;
        if (!is_array($event)
            || !isset($event['type']) || !is_string($event['type']) || '' === $event['type']
            || !is_array($payload)
        ) {
            $this->events->error('webhook.rejected', ['code' => ErrorCodes::WEBHOOK_PAYLOAD_MALFORMED]);
            $this->webhookState->recordFailure(ErrorCodes::WEBHOOK_PAYLOAD_MALFORMED);
            return $this->json(400, ['error' => ErrorCodes::WEBHOOK_PAYLOAD_MALFORMED]);
        }

        $this->webhookState->recordSuccess();

        $type = $event['type'];
        $eventId = isset($event['id']) && is_string($event['id']) ? $event['id'] : '';
        $this->events->event('webhook.received', ['event_id' => $eventId, 'event_type' => $type]);

        $foreignVersion = ApiClient::foreignApiVersion($event);
        if (null !== $foreignVersion) {
            // The event is still applied; the log says why a status may not have matched.
            $this->events->error('webhook.api_version_mismatch', [
                'event_id' => $eventId,
                'api_version' => $foreignVersion,
            ]);
        }

        if (!in_array($type, EventNames::SUBSCRIBED, true)) {
            return $this->json(200, ['received' => true]);
        }

        try {
            return $this->applyEvent($type, $eventId, $payload);
        } catch (ApiException $e) {
            if (ErrorCodes::ORDER_LOCK_BUSY === $e->getErrorCode()) {
                // Never a misconfiguration -- the current holder finishes and the redelivery
                // this status provokes is what lets the event apply.
                return $this->json($e->getHttpStatus(), ['error' => $e->getErrorCode()]);
            }
            $this->events->error('webhook.apply_failed', ['event_id' => $eventId, 'code' => $e->getErrorCode()]);
            $this->webhookState->recordFailure(ErrorCodes::WEBHOOK_APPLY_FAILED);
            return $this->json(500, ['error' => 'internal']);
        } catch (\Throwable $e) {
            $this->events->error('webhook.apply_failed', ['event_id' => $eventId, 'error' => get_class($e)]);
            $this->webhookState->recordFailure(ErrorCodes::WEBHOOK_APPLY_FAILED);
            return $this->json(500, ['error' => 'internal']);
        }
    }

    /**
     * Locates the order, drops a session id the order does not own, and applies the event. It
     * runs inside the caller's try, so an exception from the lookup or the ownership check
     * answers 500 and records the failure exactly as one from the transition does.
     *
     * @param array<string,mixed> $payload
     */
    private function applyEvent(string $type, string $eventId, array $payload): ResultInterface
    {
        $order = $this->locateOrder($type, $payload);
        if (null === $order) {
            if ($this->isAbandonedCart($type, $payload)) {
                $this->events->event('webhook.abandoned_cart_expired', ['event_id' => $eventId]);
                return $this->json(200, ['received' => true]);
            }
            $this->events->error('webhook.order_not_found', ['event_id' => $eventId, 'event_type' => $type]);
            return $this->json(404, ['error' => ErrorCodes::WEBHOOK_ORDER_NOT_FOUND]);
        }

        // Cheap rejection before the lock: an id this order does not itself own never earns a
        // lock acquisition, whatever else the payload claims.
        if (in_array($type, self::SESSION_SCOPED, true)) {
            $payment = $order->getPayment();
            $stored = null !== $payment ? PaymentFacts::sessionId($payment) : null;
            if (Lifecycle::FOREIGN === Lifecycle::ownership($this->eventSessionId($type, $payload), $stored)) {
                $this->events->event('webhook.ownership_mismatch', ['event_id' => $eventId]);
                return $this->json(200, ['received' => true, 'applied' => false]);
            }
        }

        $this->dispatch($type, $eventId, (int) $order->getEntityId(), $payload);

        return $this->json(200, ['received' => true]);
    }

    /**
     * The endpoint is public, so a request carrying no signature header at all is not a delivery
     * and proves nothing about this store's configuration: it is logged as a routine event and
     * counts for nothing. Any request that does carry a header is reported at error and counted
     * as a health failure, whatever the verdict on it was; the header decides, never the code.
     */
    private function onSignatureFailure(ApiException $e, string $header): ResultInterface
    {
        $code = $e->getErrorCode();
        if ('' === trim($header)) {
            $this->events->event('webhook.rejected', ['code' => $code, 'signed' => false]);
        } else {
            $this->events->error('webhook.rejected', ['code' => $code, 'signed' => true]);
            $this->webhookState->recordFailure($code);
        }
        return $this->json(ErrorCodes::WEBHOOK_NOT_CONFIGURED === $code ? 500 : 401, ['error' => $code]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function dispatch(string $type, string $eventId, int $orderId, array $payload): void
    {
        switch ($type) {
            case EventNames::CHECKOUT_SESSION_COMPLETED:
                $status = isset($payload['paymentStatus']) && is_string($payload['paymentStatus'])
                    ? $payload['paymentStatus']
                    : '';
                if (PaymentStatus::UNPAID === $status) {
                    $this->orderSync->markAwaitingPayment($orderId, $payload, $eventId);
                } else {
                    $this->orderSync->markPaid($orderId, $payload, Transitions::VIA_WEBHOOK, $eventId);
                }
                break;
            case EventNames::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED:
                $this->orderSync->markPaid($orderId, $payload, Transitions::VIA_WEBHOOK, $eventId);
                break;
            case EventNames::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED:
                $this->orderSync->markAsyncFailed($orderId, $payload, $eventId);
                break;
            case EventNames::CHECKOUT_SESSION_EXPIRED:
                $this->orderSync->markExpired($orderId, $payload, $eventId);
                break;
            case EventNames::PAYMENT_INTENT_FAILED:
                $this->orderSync->noteDeclined($orderId, $payload, $eventId);
                break;
            case EventNames::CHARGE_REFUNDED:
                $this->refundMirror->mirrorChargeRefunds($orderId, $payload);
                break;
            case EventNames::REFUND_FAILED:
                $this->refundMirror->noteFailed($orderId, $payload, $eventId);
                break;
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function locateOrder(string $type, array $payload): ?Order
    {
        if (in_array($type, self::REFUND_FAMILY, true)) {
            return $this->orderByPaymentIntent($payload);
        }

        // A session carries this module's metadata; a failed payment intent carries a copy of
        // it, with the nested session as the fallback.
        $orderId = $this->metadataOrderId($payload);
        if ($orderId <= 0 && isset($payload['checkoutSession']) && is_array($payload['checkoutSession'])) {
            $orderId = $this->metadataOrderId($payload['checkoutSession']);
        }
        if ($orderId <= 0) {
            return null;
        }

        $order = $this->orderSync->reload($orderId);
        return $this->checkoutService->isXpayOrder($order) ? $order : null;
    }

    /**
     * @param array<string,mixed> $object A session or a payment intent.
     */
    private function metadataOrderId(array $object): int
    {
        $metadata = isset($object['metadata']) && is_array($object['metadata']) ? $object['metadata'] : [];
        return isset($metadata[CheckoutService::METADATA_ORDER_ID]) ? (int) $metadata[CheckoutService::METADATA_ORDER_ID] : 0;
    }

    /**
     * The order whose own capture transaction carries this payment intent id as its transaction
     * id -- the only place a refund-family event's own id reaches an order, since neither event
     * carries the session metadata every other family does. An id shared by more than one
     * order's capture is trusted for none of them, and the order found must be one of this
     * module's own carrying that same id on its payment.
     *
     * @param array<string,mixed> $payload
     */
    private function orderByPaymentIntent(array $payload): ?Order
    {
        $intentId = isset($payload['paymentIntentId']) && is_string($payload['paymentIntentId'])
            ? trim($payload['paymentIntentId'])
            : '';
        if ('' === $intentId) {
            return null;
        }

        $criteria = $this->searchCriteriaBuilder
            ->addFilter(TransactionInterface::TXN_ID, $intentId)
            ->addFilter(TransactionInterface::TXN_TYPE, Transaction::TYPE_CAPTURE)
            ->create();

        $orderIds = [];
        foreach ($this->transactionRepository->getList($criteria)->getItems() as $transaction) {
            $orderIds[(int) $transaction->getOrderId()] = true;
        }
        if (count($orderIds) > 1) {
            $this->events->error('webhook.ambiguous_order_lookup', [
                'payment_intent_id' => $intentId,
                'order_ids' => array_keys($orderIds),
            ]);
            return null;
        }
        if (1 !== count($orderIds)) {
            return null;
        }

        $order = $this->orderSync->reload((int) array_key_first($orderIds));
        if (null === $order || !$this->checkoutService->isXpayOrder($order)) {
            return null;
        }

        // Never act on the query alone: the order itself has to be carrying the payment intent
        // this event is about.
        if (PaymentFacts::paymentIntentId($order->getPayment()) !== $intentId) {
            $this->events->error('webhook.intent_lookup_mismatch', [
                'order_id' => (int) $order->getEntityId(),
                'intent_id' => $intentId,
            ]);
            return null;
        }

        return $order;
    }

    /**
     * A session that expired unpaid with no order to apply it to: a shopper who reached the
     * payment fields and did not buy, the ordinary outcome of a checkout, not an alarm.
     *
     * @param array<string,mixed> $payload
     */
    private function isAbandonedCart(string $type, array $payload): bool
    {
        if (EventNames::CHECKOUT_SESSION_EXPIRED !== $type) {
            return false;
        }
        return isset($payload['paymentStatus']) && PaymentStatus::UNPAID === (string) $payload['paymentStatus'];
    }

    /**
     * The session id a session-scoped event speaks for: the session's own id, or -- for a
     * payment intent, which carries no id of its own -- the checkout session id it names.
     *
     * @param array<string,mixed> $payload
     */
    private function eventSessionId(string $type, array $payload): string
    {
        if (EventNames::PAYMENT_INTENT_FAILED === $type) {
            if (isset($payload['checkoutSessionId']) && is_string($payload['checkoutSessionId'])) {
                return trim($payload['checkoutSessionId']);
            }
            if (isset($payload['checkoutSession']) && is_array($payload['checkoutSession'])
                && isset($payload['checkoutSession']['id']) && is_string($payload['checkoutSession']['id'])
            ) {
                return trim($payload['checkoutSession']['id']);
            }
            return '';
        }
        return isset($payload['id']) && is_string($payload['id']) ? trim($payload['id']) : '';
    }

    /**
     * @param array<string,mixed> $body
     */
    private function json(int $status, array $body): Json
    {
        /** @var Json $result */
        $result = $this->resultJsonFactory->create();
        $result->setHttpResponseCode($status);
        $result->setData($body);
        return $result;
    }
}
