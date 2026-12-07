<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Checkout;

use Magento\Framework\Locale\ResolverInterface as LocaleResolverInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use XPayEG\Payment\Model\ApiClientFactory;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\CustomerIds;
use XPayEG\Payment\Model\OrderLock;
use XPayEG\Payment\Service\AccountFacts;
use XPayEG\Payment\Service\OrderSync\OrderSync;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\Service\OrderSync\Transitions;
use XPayEG\Payment\Service\WalletReadiness;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\IdempotencyKey;
use XPayEG\Payment\XPay\Money;
use XPayEG\Payment\XPay\Registry\ChargeStatus;
use XPayEG\Payment\XPay\Registry\ErrorCodes;
use XPayEG\Payment\XPay\Registry\PaymentMethods;
use XPayEG\Payment\XPay\Registry\PaymentStatus;
use XPayEG\Payment\XPay\Registry\SessionStatus;

/**
 * One checkout session per order, for a placed Magento order whose total never changes once
 * placed: there is no reprice in place and no superseded-session ledger, and a session the
 * order's stored id no longer names is simply replaced.
 */
class CheckoutService
{
    /**
     * The metadata key a checkout session (or a payment intent snapshotting it) names this
     * order's own entity id under.
     */
    public const METADATA_ORDER_ID = 'magento_order_id';

    /**
     * The platform's `unitAmount` is a 4-byte signed integer column; a bigger amount is refused
     * locally rather than sent and rejected deep inside the platform with a message no shopper
     * could read.
     */
    private const MAX_UNIT_AMOUNT = 2147483647;

    private const WAIT_SECONDS = 5;

    private OrderLock $orderLock;

    private OrderSync $orderSync;

    private Transitions $transitions;

    private ApiClientFactory $apiClientFactory;

    private AccountFacts $accountFacts;

    private CustomerIds $customerIds;

    private LocaleResolverInterface $localeResolver;

    private UrlInterface $urlBuilder;

    private EventSinkInterface $events;

    private WalletReadiness $walletReadiness;

    private OrderResource $orderResource;

    public function __construct(
        OrderLock $orderLock,
        OrderSync $orderSync,
        Transitions $transitions,
        ApiClientFactory $apiClientFactory,
        AccountFacts $accountFacts,
        CustomerIds $customerIds,
        LocaleResolverInterface $localeResolver,
        UrlInterface $urlBuilder,
        EventSinkInterface $events,
        WalletReadiness $walletReadiness,
        OrderResource $orderResource
    ) {
        $this->orderLock = $orderLock;
        $this->orderSync = $orderSync;
        $this->transitions = $transitions;
        $this->apiClientFactory = $apiClientFactory;
        $this->accountFacts = $accountFacts;
        $this->customerIds = $customerIds;
        $this->localeResolver = $localeResolver;
        $this->urlBuilder = $urlBuilder;
        $this->events = $events;
        $this->walletReadiness = $walletReadiness;
        $this->orderResource = $orderResource;
    }

    /**
     * Whether an order's payment method is one of this module's own: the guard shared by the
     * Session and Outcome endpoints, which never act on any other gateway's order.
     */
    public function isXpayOrder(?Order $order): bool
    {
        if (null === $order || !$order->getId()) {
            return false;
        }
        $payment = $order->getPayment();
        $method = null !== $payment ? (string) $payment->getMethod() : '';
        foreach (PaymentMethods::ALL as $wireType) {
            if (PaymentMethods::methodCode($wireType) === $method) {
                return true;
            }
        }
        return false;
    }

    /**
     * A payable session for this order, creating one only when there is none reusable. Returns
     * `['paid' => true]` when the stored session was already complete and paid (applied through
     * {@see Transitions} on the way through when the order lock is held), otherwise
     * `['paid' => false, 'clientSecret' => string]`.
     *
     * @return array{paid:bool,clientSecret?:string}
     *
     * @throws ApiException When no API client can be built, or the platform refuses.
     */
    public function sessionFor(Order $order): array
    {
        $orderId = (int) $order->getEntityId();

        try {
            $client = $this->apiClientFactory->create();
        } catch (ApiException $e) {
            $this->recordStartFailure($order, $e, true);
            throw $e;
        }

        // Two tabs must not both mint a session, so the lock is asked for; when it stays busy the
        // request goes on without it, because a duplicate create carries the same key and body
        // and the platform replays the first answer.
        $locked = $this->orderLock->acquire($orderId, self::WAIT_SECONDS);
        $fresh = $order;

        try {
            $fresh = $this->orderSync->reload($orderId) ?? $order;
            $payment = $fresh->getPayment();
            $sessionId = null !== $payment ? PaymentFacts::sessionId($payment) : null;

            if (null !== $sessionId) {
                try {
                    $session = $client->getCheckoutSession($sessionId);
                    if (self::isReusable($session)) {
                        // A session the platform answers without a secret goes on as an empty one:
                        // the page then says the payment could not be started.
                        $clientSecret = (string) ($session['clientSecret'] ?? '');
                        if ('' === $clientSecret) {
                            $this->events->error('checkout.session_without_secret', [
                                'order_id' => $orderId,
                                'session_id' => (string) ($session['id'] ?? ''),
                            ]);
                        }
                        return ['paid' => false, 'clientSecret' => $clientSecret];
                    }
                    if (self::isPaidComplete($session)) {
                        // Only with the lock held: a busy lock means another writer is applying
                        // this same payment right now.
                        if ($locked) {
                            $this->transitions->markPaid($fresh, $session, Transitions::VIA_SESSION_CHECK);
                        }
                        return ['paid' => true];
                    }
                    // Anything else is neither reusable nor paid: fall through and create a new
                    // session, as for a stored id the platform no longer knows.
                } catch (ApiException $e) {
                    // Only a session the platform does not know lets a new one replace it. A
                    // transport or authentication failure must surface: the old session may
                    // still be open.
                    if (ErrorCodes::API_RESOURCE_MISSING !== $e->getErrorCode() && 404 !== $e->getHttpStatus()) {
                        throw $e;
                    }
                }
            }

            $session = $this->createSession($fresh, $client);
            return ['paid' => false, 'clientSecret' => (string) $session['clientSecret']];
        } catch (ApiException $e) {
            $this->recordStartFailure($fresh, $e, false);
            throw $e;
        } finally {
            if ($locked) {
                $this->orderLock->release($orderId);
            }
        }
    }

    private function recordStartFailure(Order $target, ApiException $e, bool $couldNotBeReached): void
    {
        // A refusal from XPay is otherwise recorded only as a diagnostic event, which is off by
        // default, so the order carries a private note as well; a transport failure is already
        // logged by the API client.
        $code = $e->getErrorCode();
        if (ErrorCodes::TRANSPORT_ERROR !== $code) {
            $this->events->event('checkout.session_create_failed', [
                'order_id' => (int) $target->getEntityId(),
                'code' => $code,
            ]);
        }
        $note = $couldNotBeReached
            ? __('XPay could not be reached [%1]: %2', $code, $e->getMessage())
            : __('XPay session creation failed [%1]: %2', $code, $e->getMessage());
        $target->addCommentToStatusHistory((string) $note, false, false);
        $this->orderResource->save($target);
    }

    /**
     * The three-valued verdict the Outcome endpoint answers, read straight from the merchant
     * session -- never applied to the order here; only navigation (to the success page, where
     * the payment check applies a paid session) or a re-enabled button follow from it. An unknown
     * verdict from a session that was read writes one info record.
     */
    public function outcomeFor(Order $order): string
    {
        $payment = $order->getPayment();
        $sessionId = null !== $payment ? PaymentFacts::sessionId($payment) : null;
        if (null === $sessionId) {
            return 'unknown';
        }

        try {
            $session = $this->apiClientFactory->create()->getCheckoutSession(
                $sessionId,
                ApiClient::SHOPPER_READ_TIMEOUT_SECONDS
            );
        } catch (ApiException $e) {
            $this->events->event('checkout.outcome_unreadable', [
                'order_id' => (int) $order->getEntityId(),
                'session_id' => $sessionId,
                'code' => $e->getErrorCode(),
            ]);
            return 'unknown';
        }

        $verdict = self::verdictFor($session);
        if ('unknown' === $verdict) {
            // A good read that still cannot say: record the three facts the verdict turned on, so a
            // session that reads open and unpaid and still answers unknown does not look like a bug.
            $inFlight = self::attemptInFlight($session);
            $this->events->event('checkout.outcome_undecided', [
                'order_id' => (int) $order->getEntityId(),
                'session_id' => $sessionId,
                'payment_status' => isset($session['paymentStatus']) ? (string) $session['paymentStatus'] : '',
                'status' => isset($session['status']) ? (string) $session['status'] : '',
                'in_flight' => null === $inFlight ? 'unreadable' : ($inFlight ? 'yes' : 'no'),
            ]);
        }

        return $verdict;
    }

    /**
     * @param array<string,mixed> $session
     */
    private static function isReusable(array $session): bool
    {
        return SessionStatus::OPEN === ($session['status'] ?? null) && empty($session['isExpired']);
    }

    /**
     * @param array<string,mixed> $session
     */
    private static function isPaidComplete(array $session): bool
    {
        return SessionStatus::COMPLETE === ($session['status'] ?? null)
            && PaymentStatus::PAID === ($session['paymentStatus'] ?? null);
    }

    /**
     * @param array<string,mixed> $session
     */
    private static function verdictFor(array $session): string
    {
        $paymentStatus = $session['paymentStatus'] ?? null;
        if (PaymentStatus::PAID === $paymentStatus) {
            return 'paid';
        }

        $open = SessionStatus::OPEN === ($session['status'] ?? null) && empty($session['isExpired']);
        if (PaymentStatus::UNPAID !== $paymentStatus || !$open) {
            return 'unknown';
        }

        return false === self::attemptInFlight($session) ? 'unpaid' : 'unknown';
    }

    /**
     * Whether one of this session's payment attempts is still settling, read from its expanded
     * payment intent's charges. Null for "cannot tell" -- an unreadable payload never counts as
     * settled.
     *
     * @param array<string,mixed> $session
     */
    private static function attemptInFlight(array $session): ?bool
    {
        if (!array_key_exists('paymentIntent', $session)) {
            return null;
        }

        $intent = $session['paymentIntent'];
        if (null === $intent) {
            return false;
        }
        if (!is_array($intent) || !isset($intent['charges']) || !is_array($intent['charges'])) {
            return null;
        }

        foreach ($intent['charges'] as $charge) {
            if (!is_array($charge) || !isset($charge['status'])) {
                return null;
            }
            if (ChargeStatus::PENDING === (string) $charge['status']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string,mixed>
     */
    private function createSession(Order $order, ApiClient $client): array
    {
        $payment = $order->getPayment();
        $attempt = (null !== $payment ? PaymentFacts::sessionAttempt($payment) : 0) + 1;
        // The session charges what Magento tells the shopper they will be charged: the base grand
        // total, in the base currency. A session in the display currency would be converted a
        // second time by XPay, at its own rate.
        $currency = strtoupper((string) $order->getBaseCurrencyCode());
        $amount = Money::fromMagentoDecimal((string) $order->getBaseGrandTotal(), $currency);
        if ($amount > self::MAX_UNIT_AMOUNT) {
            throw ApiException::fromApiResponse(
                [
                    'code' => ErrorCodes::AMOUNT_ABOVE_LINE_CEILING,
                    'message' => 'Order total exceeds the largest amount a checkout session line can carry',
                ],
                400
            );
        }

        $wireType = $this->wireTypeFor(null !== $payment ? (string) $payment->getMethod() : '');
        $types = null !== $wireType && $this->walletReadiness->offerable($wireType)
            ? $this->accountFacts->allowedTypes($wireType, $currency)
            : [];
        if ([] === $types) {
            throw ApiException::paymentMethodsUnavailable();
        }

        $incrementId = (string) $order->getIncrementId();
        $body = [
            'uiMode' => 'custom',
            'currency' => $currency,
            'lineItems' => [
                [
                    'quantity' => 1,
                    'priceData' => [
                        'currency' => $currency,
                        'unitAmount' => $amount,
                        'productData' => ['name' => (string) __('Order %1', $incrementId)],
                    ],
                ],
            ],
            'afterCompletion' => [
                'type' => 'redirect',
                'redirect' => ['url' => $this->returnUrl()],
            ],
            'locale' => 0 === strpos($this->localeResolver->getLocale(), 'ar_') ? 'ar' : 'en',
            'metadata' => [
                'integration' => 'magento',
                self::METADATA_ORDER_ID => (string) $order->getEntityId(),
                'increment_id' => $incrementId,
                'site_url' => (string) $order->getStore()->getBaseUrl(),
            ],
        ];
        if (null !== $types) {
            $body['paymentMethodTypes'] = $types;
        }

        $body = $this->applyCustomerFields($body, $order, $client);

        $orderIdForKey = (string) $order->getEntityId();
        try {
            $session = $client->createCheckoutSession($body, IdempotencyKey::session($orderIdForKey, $attempt));
        } catch (ApiException $e) {
            if (isset($body['customerId']) && ErrorCodes::API_RESOURCE_MISSING === $e->getErrorCode()) {
                // A stored customer link the platform no longer knows: clear it so the next
                // checkout re-creates, and retry this attempt once without it, under a key
                // derived from the original one so a transport retry of that same attempt still
                // replays rather than creating a second session.
                $customerId = (int) $order->getCustomerId();
                if ($customerId > 0) {
                    $this->customerIds->forget(
                        $customerId,
                        $client->isLiveMode() ? Config::PLANE_LIVE : Config::PLANE_TEST
                    );
                }
                unset($body['customerId']);
                $body = $this->applyCustomerFields($body, $order, $client, false);
                $session = $client->createCheckoutSession($body, IdempotencyKey::sessionRetry($orderIdForKey, $attempt));
            } elseif (isset($body['paymentMethodTypes']) && 'paymentMethodTypes' === $e->getParam()) {
                // The platform refused the method list this order named: re-read the account and
                // send the same list once more, under a key derived from the original one, only
                // when the fresh reply still lists the method for this currency.
                $this->events->error('checkout.method_list_rejected', [
                    'order_id' => (int) $order->getEntityId(),
                    'types' => implode(',', $body['paymentMethodTypes']),
                    'code' => $e->getErrorCode(),
                ]);
                $chargeable = $this->accountFacts->refreshTypesFor($currency);
                if (!in_array((string) $wireType, $chargeable, true)) {
                    throw ApiException::paymentMethodsUnavailable();
                }
                $session = $client->createCheckoutSession(
                    $body,
                    IdempotencyKey::sessionMethodsRetry($orderIdForKey, $attempt)
                );
            } else {
                throw $e;
            }
        }

        if (empty($session['id']) || empty($session['clientSecret'])) {
            throw ApiException::fromApiResponse(['message' => 'Session response missing id or clientSecret'], 502);
        }

        if (null !== $payment) {
            $payment->setAdditionalInformation(PaymentFacts::SESSION_ID, (string) $session['id']);
            PaymentFacts::setSessionAttempt($payment, $attempt);
        }
        $order->addCommentToStatusHistory(
            (string) __('XPay checkout session %1 created (attempt %2).', (string) $session['id'], $attempt),
            false,
            false
        );
        $this->orderResource->save($order);

        $this->events->event('checkout.session_created', [
            'order_id' => (int) $order->getEntityId(),
            'session_id' => $session['id'],
            'live_mode' => $client->isLiveMode(),
            'attempt' => $attempt,
        ]);

        return $session;
    }

    private function returnUrl(): string
    {
        // {CHECKOUT_SESSION_ID} is for support only and this module never reads it back, so the
        // literal placeholder is appended by hand -- a query-string builder would percent-encode
        // the braces and the platform would never substitute it.
        $base = $this->urlBuilder->getUrl('checkout/onepage/success/');
        $separator = false === strpos($base, '?') ? '?' : '&';
        return $base . $separator . 'xpayeg_session_id={CHECKOUT_SESSION_ID}';
    }

    /**
     * The wire type one of this module's own method codes stands for, or null for any other
     * payment method.
     */
    private function wireTypeFor(string $methodCode): ?string
    {
        foreach (PaymentMethods::ALL as $wireType) {
            if (PaymentMethods::methodCode($wireType) === $methodCode) {
                return $wireType;
            }
        }
        return null;
    }

    /**
     * Customer linking: a logged-in customer with a stored XPay customer id for the current
     * plane sends `customerId` only; one without sends `customerDetails` with `customerCreation`
     * `always`; a guest sends `customerDetails` only.
     *
     * @param array<string,mixed> $body
     *
     * @return array<string,mixed>
     */
    private function applyCustomerFields(array $body, Order $order, ApiClient $client, bool $link = true): array
    {
        $customerId = (int) $order->getCustomerId();
        $plane = $client->isLiveMode() ? Config::PLANE_LIVE : Config::PLANE_TEST;

        if ($customerId > 0 && $link) {
            $stored = $this->customerIds->get($customerId, $plane);
            if (null !== $stored) {
                $body['customerId'] = $stored;
                unset($body['customerDetails'], $body['customerCreation']);
                return $body;
            }
        }

        $billing = $order->getBillingAddress();
        $details = array_filter([
            'name' => null !== $billing ? trim($billing->getFirstname() . ' ' . $billing->getLastname()) : '',
            'email' => (string) $order->getCustomerEmail(),
            'phone' => null !== $billing ? (string) $billing->getTelephone() : '',
        ]);

        if (null !== $billing) {
            $billingAddress = self::addressFields($billing);
            if ([] !== $billingAddress) {
                $details['billingDetails'] = ['address' => $billingAddress];
            }
        }

        $shipping = $order->getShippingAddress();
        if (null !== $shipping) {
            $shippingFields = array_filter([
                'name' => trim($shipping->getFirstname() . ' ' . $shipping->getLastname()),
                'phone' => (string) $shipping->getTelephone(),
            ]);
            $shippingAddress = self::addressFields($shipping);
            if ([] !== $shippingAddress) {
                $shippingFields['address'] = $shippingAddress;
            }
            if ([] !== $shippingFields) {
                $details['shipping'] = $shippingFields;
            }
        }

        $body['customerDetails'] = $details;
        if ($customerId > 0) {
            $body['customerCreation'] = 'always';
        }
        return $body;
    }

    /**
     * @return array<string,string>
     */
    private static function addressFields(OrderAddressInterface $address): array
    {
        $street = $address->getStreet();
        $lines = is_array($street) ? $street : [(string) $street];
        return array_filter([
            'line1' => (string) ($lines[0] ?? ''),
            'line2' => (string) ($lines[1] ?? ''),
            'city' => (string) $address->getCity(),
            'state' => (string) $address->getRegionCode(),
            'postalCode' => (string) $address->getPostcode(),
            'country' => (string) $address->getCountryId(),
        ]);
    }
}
