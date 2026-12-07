<?php

declare(strict_types=1);

namespace XPayEG\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use XPayEG\Payment\Service\Webhook\SubscribedEventsCheck;

/**
 * Runs at an administrator's sign-in. It stays thin on purpose: the work is in
 * {@see SubscribedEventsCheck}, so it can be tested without dispatching an event.
 */
class CheckSubscribedEventsAfterUpgrade implements ObserverInterface
{
    private SubscribedEventsCheck $check;

    public function __construct(SubscribedEventsCheck $check)
    {
        $this->check = $check;
    }

    public function execute(Observer $observer): void
    {
        $this->check->run();
    }
}
