<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use XPayEG\Payment\Service\AppleDomain;

/**
 * The upload row of the Apple Pay domain file: one file input that offers text files first, and a
 * label that says Replace once a file is stored. There is no Delete File box and the stored file
 * is never printed.
 */
class AppleDomainFileField extends Field
{
    private AppleDomain $appleDomain;

    public function __construct(Context $context, AppleDomain $appleDomain, array $data = [])
    {
        parent::__construct($context, $data);
        $this->appleDomain = $appleDomain;
    }

    public function render(AbstractElement $element)
    {
        if ('' !== $this->appleDomain->file()) {
            $element->setLabel(__('Replace the uploaded file'));
        }
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        return '<input type="file" id="' . $this->escapeHtmlAttr($element->getHtmlId())
            . '" name="' . $this->escapeHtmlAttr($element->getName())
            . '" class="input-file" accept=".txt,text/plain"/>';
    }
}
