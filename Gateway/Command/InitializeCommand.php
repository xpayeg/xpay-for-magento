<?php

declare(strict_types=1);

namespace XPayEG\Payment\Gateway\Command;

use Magento\Framework\DataObject;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;

/**
 * Places the order first, with no call to the platform: the shopper has not paid yet, so the
 * order must not look new and must not send its confirmation email until the payment is
 * recorded. Magento's own PayPal Payflow Link method does the same three things from its own
 * initialize command, for the same reason.
 */
class InitializeCommand implements CommandInterface
{
    /**
     * @param array $commandSubject Carries 'payment' (a gateway payment data object) and
     *                               'stateObject' (the state Magento applies to the order once
     *                               this command returns).
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        $payment->getOrder()->setCanSendNewEmailFlag(false);

        /** @var DataObject $stateObject */
        $stateObject = $commandSubject['stateObject'];
        $stateObject->setState(Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus(Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);

        return null;
    }
}
