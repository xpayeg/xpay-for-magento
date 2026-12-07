<?php

declare(strict_types=1);

namespace XPayEG\Payment\Setup\Patch\Data;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\StatusFactory;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use XPayEG\Payment\Service\OrderSync\Transitions;

/**
 * Adds the order status a deferred XPay payment (a reference the shopper pays out of band, such
 * as a Fawry code) parks an order under, and assigns it to Magento's own `pending_payment` state
 * -- never a new state of this module's own, so every core screen, filter and cron that already
 * understands `pending_payment` keeps working on this status without change.
 */
class AddAwaitingPaymentOrderStatus implements DataPatchInterface
{
    private StatusFactory $statusFactory;

    public function __construct(StatusFactory $statusFactory)
    {
        $this->statusFactory = $statusFactory;
    }

    public function apply(): self
    {
        $status = $this->statusFactory->create();
        $status->setData([
            'status' => Transitions::STATUS_AWAITING_PAYMENT,
            'label' => 'Awaiting XPay payment',
        ]);
        $status->save();
        $status->assignState(Order::STATE_PENDING_PAYMENT, false, true);

        return $this;
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
