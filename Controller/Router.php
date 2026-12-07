<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use XPayEG\Payment\Service\AppleDomain;
use XPayEG\Payment\XPay\AppleDomainFile;

/**
 * Answers the two addresses Apple verifies a website at, when a domain verification file has been
 * uploaded. A route cannot: a front name holds no dot. With nothing uploaded it matches nothing,
 * so the request goes on to the other routers as if this one were not installed.
 */
class Router implements RouterInterface
{
    private ActionFactory $actionFactory;

    private AppleDomain $appleDomain;

    public function __construct(ActionFactory $actionFactory, AppleDomain $appleDomain)
    {
        $this->actionFactory = $actionFactory;
        $this->appleDomain = $appleDomain;
    }

    /**
     * @param RequestInterface|\Magento\Framework\App\Request\Http $request
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        if (!AppleDomainFile::isPath((string) $request->getPathInfo())) {
            return null;
        }
        if ('' === $this->appleDomain->file()) {
            return null;
        }
        return $this->actionFactory->create(ServeAppleDomainFile::class);
    }
}
