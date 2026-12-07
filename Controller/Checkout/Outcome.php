<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use XPayEG\Payment\Service\Checkout\CheckoutService;

/**
 * The outcome endpoint: the same guards as {@see Session}, answering a three-valued verdict
 * read from the merchant session -- `paid`, `unpaid` or `unknown` -- and never applying
 * anything to the order itself. Answers 200 with the verdict once the guards pass, so the
 * shopper's browser always has something to act on.
 */
class Outcome implements HttpPostActionInterface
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
        $verdict = $this->checkoutService->isXpayOrder($order)
            ? $this->checkoutService->outcomeFor($order)
            : 'unknown';

        /** @var Json $result */
        $result = $this->resultJsonFactory->create();
        $result->setData(['verdict' => $verdict]);
        return $result;
    }
}
