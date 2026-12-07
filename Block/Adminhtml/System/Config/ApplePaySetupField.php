<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use XPayEG\Payment\Service\AppleDomain;
use XPayEG\Payment\Service\WalletReadiness;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * The two status rows under Apple Pay's Title: whether the XPay dashboard step is done, and
 * whether the domain verification file was found, with the address the module serves it at.
 * The block is one shared instance for both, told apart by the field id, so it keeps nothing
 * per row. Every value is read from facts already stored: showing the screen asks nothing of
 * XPay and nothing of the store's own address.
 */
class ApplePaySetupField extends Field
{
    public const DASHBOARD_STATUS = 'dashboard_status';
    public const DOMAIN_STATUS = 'domain_status';

    private WalletReadiness $walletReadiness;

    private AppleDomain $appleDomain;

    public function __construct(
        Context $context,
        WalletReadiness $walletReadiness,
        AppleDomain $appleDomain,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data, $secureRenderer);
        $this->walletReadiness = $walletReadiness;
        $this->appleDomain = $appleDomain;
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    public function render(AbstractElement $element): string
    {
        $fieldId = (string) ($element->getFieldConfig()['id'] ?? '');

        if (self::DASHBOARD_STATUS === $fieldId) {
            $ready = $this->walletReadiness->dashboardReady(PaymentMethods::APPLE_PAY);
            $element->setValue((string) ($ready ? __('Complete') : __('Not complete')));
        } elseif (self::DOMAIN_STATUS === $fieldId) {
            $element->setValue((string) ($this->walletReadiness->domainFound() ? __('Found') : __('Not found')));
            $element->setComment(
                $this->escapeHtml((string) __('Upload the domain verification file from your Apple Developer account. The module serves it at:'))
                . ' <code>' . $this->escapeHtml($this->appleDomain->url()) . '</code>'
            );
        }

        return parent::render($element);
    }
}
