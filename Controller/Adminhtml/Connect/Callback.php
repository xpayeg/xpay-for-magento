<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use XPayEG\Payment\Service\Connect\ConnectFlow;

/**
 * The OAuth callback: XPay redirects the admin's browser here after consent. This action carries
 * no secret key -- the redirect URI Connect registered was built without one -- so it is the one
 * admin action exempted from that check; login and this module's own ACL resource still apply,
 * and the flow's own single-use state token is what actually proves this redirect is genuine.
 */
class Callback extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'XPayEG_Payment::manage';

    /**
     * @var string[]
     */
    protected $_publicActions = ['callback'];

    private ConnectFlow $connectFlow;

    public function __construct(Context $context, ConnectFlow $connectFlow)
    {
        parent::__construct($context);
        $this->connectFlow = $connectFlow;
    }

    public function execute()
    {
        $adminUserId = (int) $this->_auth->getUser()->getId();
        $this->connectFlow->complete($this->getRequest()->getParams(), $adminUserId);
        return $this->_redirect('adminhtml/system_config/edit', ['section' => 'payment']);
    }
}
