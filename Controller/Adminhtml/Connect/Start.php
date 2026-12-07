<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Service\Connect\ConnectFlow;

/**
 * Starts a Connect to the test plane. Also the "Switch to a test account" action when a live
 * account is connected: both are the same request, a fresh test-mode Connect.
 */
class Start extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'XPayEG_Payment::manage';

    private ConnectFlow $connectFlow;

    private RedirectFactory $redirectFactory;

    public function __construct(Context $context, ConnectFlow $connectFlow, RedirectFactory $redirectFactory)
    {
        parent::__construct($context);
        $this->connectFlow = $connectFlow;
        $this->redirectFactory = $redirectFactory;
    }

    /**
     * @return ResultInterface|ResponseInterface
     */
    public function execute()
    {
        $adminUserId = (int) $this->_auth->getUser()->getId();
        $url = $this->connectFlow->begin(Config::PLANE_TEST, $adminUserId);
        if (null === $url) {
            return $this->_redirect('adminhtml/system_config/edit', ['section' => 'payment']);
        }
        return $this->redirectFactory->create()->setUrl($url);
    }
}
