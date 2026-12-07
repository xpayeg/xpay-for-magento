<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use XPayEG\Payment\Service\Checkout\CheckoutService;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\Money;

/**
 * The checkout session endpoint: POST only, subject to Magento's own CSRF check like any other
 * post action. The checkout renderer's own request always carries the XMLHttpRequest header
 * that check accepts in place of a form key, so nothing here needs to exempt itself from it. It
 * acts only on the checkout session's own last real order -- an order id and an amount are never
 * accepted from the request, so a tampered request can never point this endpoint at someone
 * else's order or a different total. An unpaid answer also states the amount the session
 * charges, the order's base grand total in minor units, and its base currency, so the page can
 * show it after a refusal.
 */
class Session implements HttpPostActionInterface
{
    private CheckoutSession $checkoutSession;

    private CheckoutService $checkoutService;

    private JsonFactory $resultJsonFactory;

    public function __construct(
        CheckoutSession $checkoutSession,
        CheckoutService $checkoutService,
        JsonFactory $resultJsonFactory
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->checkoutService = $checkoutService;
        $this->resultJsonFactory = $resultJsonFactory;
    }

    public function execute(): ResultInterface
    {
        $order = $this->checkoutSession->getLastRealOrder();
        if (!$this->checkoutService->isXpayOrder($order)) {
            return $this->json(404, ['reason' => 'not-found']);
        }

        try {
            $result = $this->checkoutService->sessionFor($order);
        } catch (ApiException $e) {
            return $this->json(502, ['reason' => 'unavailable']);
        }

        if ($result['paid'] ?? false) {
            return $this->json(200, ['paid' => true]);
        }

        $currency = strtoupper((string) $order->getBaseCurrencyCode());
        return $this->json(200, [
            'paid' => false,
            'clientSecret' => (string) ($result['clientSecret'] ?? ''),
            'amount' => Money::fromMagentoDecimal((string) $order->getBaseGrandTotal(), $currency),
            'currency' => $currency,
        ]);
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
