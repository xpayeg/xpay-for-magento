<?php

declare(strict_types=1);

namespace XPayEG\Payment\Gateway\Command;

use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use XPayEG\Payment\Service\Refund\RefundService;

/**
 * The credit memo's own Refund button. Every rule of what gets sent and what the answer means
 * belongs to {@see RefundService}; this only unwraps the gateway subject the command pool hands
 * it, because the credit memo being refunded and its order-currency total already live on the
 * payment itself once Magento reaches this command.
 */
class RefundCommand implements CommandInterface
{
    private RefundService $refundService;

    public function __construct(RefundService $refundService)
    {
        $this->refundService = $refundService;
    }

    /**
     * @param array $commandSubject Carries 'payment' (a gateway payment data object whose own
     *                               payment already carries the credit memo being refunded) and
     *                               'amount' (the order's base-currency figure); this reads the
     *                               credit memo's own order-currency total instead, so 'amount'
     *                               goes unused here.
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        $this->refundService->refund($payment);
        return null;
    }
}
