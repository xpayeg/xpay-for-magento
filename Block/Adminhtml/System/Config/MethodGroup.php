<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Fieldset;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * The header of one XPay payment method's group on the Payment Methods screen: Magento's own
 * group header with the method's brand mark drawn before its name. The mark is an image with a
 * width and a height and no stylesheet, served from the module's images folder.
 */
class MethodGroup extends Fieldset
{
    /**
     * The block is one shared instance for every group of the screen, so the group is read from
     * the element it is rendering and never from the block itself.
     *
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     * @return string
     */
    protected function _getHeaderTitleHtml($element)
    {
        $legend = $element->getLegend();
        $groupId = (string) ($element->getGroup()['id'] ?? '');
        foreach (PaymentMethods::ICONS as $wireType => $icon) {
            if (PaymentMethods::methodCode($wireType) === $groupId) {
                $element->setLegend(sprintf(
                    '<img src="%s" width="%d" height="%d" alt=""/> ',
                    $this->escapeUrl($this->getViewFileUrl('XPayEG_Payment::images/' . $icon['file'])),
                    $icon['width'],
                    $icon['height']
                ) . $legend);
            }
        }
        $html = parent::_getHeaderTitleHtml($element);
        $element->setLegend($legend);
        return $html;
    }
}
