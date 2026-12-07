<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use XPayEG\Payment\Service\Connect\ReconfigureWebhook as ReconfigureWebhookService;

/**
 * Recreates the webhook endpoint from scratch, rate-limited to once a minute.
 */
class ReconfigureWebhook extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'XPayEG_Payment::manage';

    private ReconfigureWebhookService $reconfigureWebhook;

    public function __construct(Context $context, ReconfigureWebhookService $reconfigureWebhook)
    {
        parent::__construct($context);
        $this->reconfigureWebhook = $reconfigureWebhook;
    }

    public function execute()
    {
        $this->reconfigureWebhook->reconfigure();
        return $this->_redirect('adminhtml/system_config/edit', ['section' => 'payment']);
    }
}
