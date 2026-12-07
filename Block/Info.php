<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\ScopeInterface;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\OrderSync\PaymentFacts;
use XPayEG\Payment\XPay\Registry\Hosts;

/**
 * The payment information panel Magento renders wherever a paid order shows its payment method:
 * the admin order view and the customer's own order page. Both get the method's title. The admin
 * view alone, and only for an administrator allowed the module's ACL resource, also gets the
 * identifiers this module recorded on the payment and the number of payment attempts; the payment
 * intent links to the merchant's XPay dashboard once the connected merchant id is known.
 */
class Info extends \Magento\Payment\Block\Info
{
    private const LOCALE_PATH = 'general/locale/code';

    /**
     * @var string
     */
    protected $_template = 'XPayEG_Payment::info/xpayeg.phtml';

    private Flags $flags;

    private ScopeConfigInterface $scopeConfig;

    private AuthorizationInterface $authorization;

    public function __construct(
        Context $context,
        Flags $flags,
        ScopeConfigInterface $scopeConfig,
        AuthorizationInterface $authorization,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->flags = $flags;
        $this->scopeConfig = $scopeConfig;
        $this->authorization = $authorization;
    }

    /**
     * Whether the signed-in administrator may see the recorded ids.
     */
    public function canViewIds(): bool
    {
        return $this->authorization->isAllowed('XPayEG_Payment::manage');
    }

    public function getSessionId(): string
    {
        return $this->additionalInformation(PaymentFacts::SESSION_ID);
    }

    public function getPaymentIntentId(): string
    {
        return $this->additionalInformation(PaymentFacts::PAYMENT_INTENT_ID);
    }

    public function getCustomerId(): string
    {
        return $this->additionalInformation(PaymentFacts::CUSTOMER_ID);
    }

    /**
     * How many payment attempts were made for this order; never below zero.
     */
    public function getAttempts(): int
    {
        $value = $this->getInfo()->getAdditionalInformation(PaymentFacts::SESSION_ATTEMPT);
        return max(is_numeric($value) ? (int) $value : 0, 0);
    }

    /**
     * The merchant's dashboard link for this payment's payment intent, or an empty string when
     * the connected merchant id is not yet known or the payment has no payment intent id. The
     * dashboard's transaction page opens only from a payment intent id. Its language follows the
     * order's store view, never the administrator's own locale.
     */
    public function paymentIntentUrl(): string
    {
        $paymentIntentId = $this->getPaymentIntentId();
        $merchantId = $this->flags->get(Flags::MERCHANT_ID);
        if (!is_string($merchantId) || '' === $merchantId || '' === $paymentIntentId) {
            return '';
        }

        $storeId = $this->getInfo()->getOrder()->getStoreId();
        $locale = (string) $this->scopeConfig->getValue(self::LOCALE_PATH, ScopeInterface::SCOPE_STORE, $storeId);
        $language = 0 === strpos($locale, 'ar_') ? 'ar' : 'en';

        return Hosts::DASHBOARD_BASE . '/' . $language . '/' . rawurlencode($merchantId) . '/transactions/' . rawurlencode($paymentIntentId);
    }

    private function additionalInformation(string $key): string
    {
        $value = $this->getInfo()->getAdditionalInformation($key);
        return is_string($value) ? $value : '';
    }
}
