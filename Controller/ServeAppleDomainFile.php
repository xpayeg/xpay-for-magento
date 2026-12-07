<?php

declare(strict_types=1);

namespace XPayEG\Payment\Controller;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use XPayEG\Payment\Service\AppleDomain;

/**
 * The uploaded domain verification file as plain text, byte for byte. Core adds the no-cache
 * headers and the content-type options header to every response.
 */
class ServeAppleDomainFile implements HttpGetActionInterface
{
    private RawFactory $rawFactory;

    private AppleDomain $appleDomain;

    public function __construct(RawFactory $rawFactory, AppleDomain $appleDomain)
    {
        $this->rawFactory = $rawFactory;
        $this->appleDomain = $appleDomain;
    }

    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->rawFactory->create();
        $result->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
        $result->setContents($this->appleDomain->file());
        return $result;
    }
}
