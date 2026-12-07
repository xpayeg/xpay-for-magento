<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Config;

use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Locale\ResolverInterface;
use XPayEG\Payment\Service\WalletReadiness;
use XPayEG\Payment\XPay\Registry\Hosts;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * The note under Apple Pay's Enabled setting: what is still to do before it can be turned on,
 * with the setup guide, and, when it is already on, that it stays hidden at checkout until the
 * setup is complete. Core hands in the value Enabled shows on the screen, inheritance included,
 * and prints what is returned as it is, so each phrase and the address are escaped here. Only
 * stored facts are read: showing the screen asks nothing of XPay and nothing of the store's own
 * address.
 */
class ApplePaySetupComment implements CommentInterface
{
    private WalletReadiness $walletReadiness;

    private ResolverInterface $localeResolver;

    private Escaper $escaper;

    public function __construct(
        WalletReadiness $walletReadiness,
        ResolverInterface $localeResolver,
        Escaper $escaper
    ) {
        $this->walletReadiness = $walletReadiness;
        $this->localeResolver = $localeResolver;
        $this->escaper = $escaper;
    }

    /**
     * Nothing once both setup steps hold. Otherwise the one-time setup sentence with the guide
     * link, and, when Enabled is Yes on the screen, the sentence that it stays hidden.
     *
     * @param string|null $elementValue The value Enabled shows: '1' for Yes.
     * @return string
     */
    public function getCommentText($elementValue)
    {
        if ($this->walletReadiness->ready(PaymentMethods::APPLE_PAY)) {
            return '';
        }

        $guide = Hosts::applePayGuideUrl($this->localeResolver->getLocale());
        $html = $this->escaper->escapeHtml((string) __('Apple Pay needs a one-time setup before you can turn it on.'))
            . ' <a href="' . $this->escaper->escapeUrl($guide) . '" target="_blank" rel="noopener noreferrer">'
            . $this->escaper->escapeHtml((string) __('Read the setup guide')) . '</a>';

        if ('1' === (string) $elementValue) {
            $html .= '<br/>'
                . $this->escaper->escapeHtml((string) __('Apple Pay is on but hidden at checkout until setup is complete.'));
        }
        return $html;
    }
}
