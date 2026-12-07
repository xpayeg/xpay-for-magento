<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use XPayEG\Payment\Service\AccountFacts;

/**
 * Forces a fresh read of the connected account's own facts.
 */
class RefreshAccount extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'XPayEG_Payment::manage';

    private AccountFacts $accountFacts;

    public function __construct(Context $context, AccountFacts $accountFacts)
    {
        parent::__construct($context);
        $this->accountFacts = $accountFacts;
    }

    public function execute()
    {
        $this->accountFacts->refresh();
        return $this->_redirect('adminhtml/system_config/edit', ['section' => 'payment']);
    }
}
