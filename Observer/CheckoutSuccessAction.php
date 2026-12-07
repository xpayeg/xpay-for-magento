<?php

declare(strict_types=1);

namespace XPayEG\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use XPayEG\Payment\Service\Checkout\ThankyouCheck;

/**
 * Runs when Magento's own success page is about to render. It stays thin on purpose: the work is
 * in {@see ThankyouCheck}, so the page can be tested without dispatching an event.
 */
class CheckoutSuccessAction implements ObserverInterface
{
    private ThankyouCheck $thankyouCheck;

    public function __construct(ThankyouCheck $thankyouCheck)
    {
        $this->thankyouCheck = $thankyouCheck;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        $this->thankyouCheck->run($order instanceof Order ? $order : null);
    }
}
