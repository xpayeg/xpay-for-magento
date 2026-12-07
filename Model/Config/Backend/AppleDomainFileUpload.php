<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use XPayEG\Payment\Service\AppleDomain;

/**
 * Backend model of the Apple Pay domain file field. The file is kept in flag storage by
 * {@see AppleDomain}, so no configuration row is written for the field. A refused file is shown
 * as a message and never thrown: an exception would stop every other setting of the same save.
 */
class AppleDomainFileUpload extends Value
{
    private AppleDomain $appleDomain;

    private MessageManagerInterface $messageManager;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        AppleDomain $appleDomain,
        MessageManagerInterface $messageManager,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->appleDomain = $appleDomain;
        $this->messageManager = $messageManager;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * The posted file arrives as the value: an array of the PHP upload, or nothing.
     */
    public function beforeSave()
    {
        $upload = $this->getValue();
        $error = $this->appleDomain->saveUpload(is_array($upload) ? $upload : []);
        if (null !== $error) {
            $this->messageManager->addErrorMessage($error);
        }
        return parent::beforeSave();
    }

    /**
     * Nothing of this field is saved as configuration.
     */
    public function isSaveAllowed()
    {
        return false;
    }
}
