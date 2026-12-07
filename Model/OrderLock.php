<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Framework\Lock\LockManagerInterface;

/**
 * A per-order named lock, so two deliveries touching the same order can never interleave their
 * reads and writes. Backed by whatever lock provider this installation is configured for; this
 * class only names the lock and asks for it.
 */
class OrderLock
{
    private const LOCK_NAME_PREFIX = 'xpayeg_order_';

    private LockManagerInterface $lockManager;

    public function __construct(LockManagerInterface $lockManager)
    {
        $this->lockManager = $lockManager;
    }

    /**
     * Waits up to $waitSeconds for the named lock on one order. True once held; false once the
     * wait has passed with the lock still held elsewhere.
     */
    public function acquire(int $orderId, int $waitSeconds): bool
    {
        return $this->lockManager->lock(self::lockName($orderId), $waitSeconds);
    }

    /**
     * Releases the named lock on one order. Safe to call even when this process never actually
     * held it.
     */
    public function release(int $orderId): void
    {
        $this->lockManager->unlock(self::lockName($orderId));
    }

    private static function lockName(int $orderId): string
    {
        return self::LOCK_NAME_PREFIX . $orderId;
    }
}
