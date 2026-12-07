<?php

declare(strict_types=1);

namespace XPayEG\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use XPayEG\Payment\Service\AccountFacts;

/**
 * Runs once the Payment Methods section has been saved and committed, so the address the check
 * fetches is answered from the rows just written. The account is read again first, so the check
 * judges what the account offers now. It stays thin on purpose: the work is in {@see AccountFacts}.
 */
class RefreshAccountAfterConfigSave implements ObserverInterface
{
    private AccountFacts $accountFacts;

    public function __construct(AccountFacts $accountFacts)
    {
        $this->accountFacts = $accountFacts;
    }

    public function execute(Observer $observer): void
    {
        $this->accountFacts->refreshAfterSectionSave();
    }
}
