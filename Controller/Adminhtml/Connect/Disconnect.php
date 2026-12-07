<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use XPayEG\Payment\Service\Connect\Disconnect as DisconnectService;

/**
 * Disconnects this installation from XPay entirely.
 */
class Disconnect extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'XPayEG_Payment::manage';

    private DisconnectService $disconnectService;

    public function __construct(Context $context, DisconnectService $disconnectService)
    {
        parent::__construct($context);
        $this->disconnectService = $disconnectService;
    }

    public function execute()
    {
        $this->disconnectService->disconnect();
        return $this->_redirect('adminhtml/system_config/edit', ['section' => 'payment']);
    }
}
