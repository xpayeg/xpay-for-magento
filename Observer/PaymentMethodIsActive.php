<?php

declare(strict_types=1);

namespace XPayEG\Payment\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CurrencyInterface;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Service\AccountFacts;
use XPayEG\Payment\Service\WalletReadiness;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * The native place to hide one of the XPay methods for one cart: Magento's own checkout
 * listing builds no availability check for these methods, and always dispatches this event
 * instead, whether or not a cart is present. A method already marked unavailable is left alone;
 * this only ever turns an offered method off, never on. With no currency list cached every
 * enabled method is offered, but only for a currency the platform supports. A wallet is offered
 * only once its setup is complete.
 */
class PaymentMethodIsActive implements ObserverInterface
{
    private Config $config;

    private AccountFacts $accountFacts;

    private WalletReadiness $walletReadiness;

    public function __construct(Config $config, AccountFacts $accountFacts, WalletReadiness $walletReadiness)
    {
        $this->config = $config;
        $this->accountFacts = $accountFacts;
        $this->walletReadiness = $walletReadiness;
    }

    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();

        $methodInstance = $event->getData('method_instance');
        $wireType = $methodInstance instanceof MethodInterface ? $this->wireType($methodInstance->getCode()) : null;
        if (null === $wireType) {
            return;
        }

        $result = $event->getData('result');
        if (!$result instanceof DataObject || !$result->getData('is_available')) {
            return;
        }

        if (!$this->offered($wireType, $event->getData('quote'))) {
            $result->setData('is_available', false);
        }
    }

    /**
     * The wire type one of this module's own method codes stands for, or null for any other
     * store payment method: every other method dispatches this same event too.
     */
    private function wireType(string $methodCode): ?string
    {
        foreach (PaymentMethods::ALL as $type) {
            if (PaymentMethods::methodCode($type) === $methodCode) {
                return $type;
            }
        }
        return null;
    }

    private function offered(string $wireType, mixed $quote): bool
    {
        if (!$this->config->isConnected()) {
            return false;
        }

        // A wallet that is switched on but not set up stays switched on; it is only not shown.
        if (in_array($wireType, PaymentMethods::WALLETS, true) && !$this->walletReadiness->offerable($wireType)) {
            return false;
        }

        if (!$quote instanceof CartInterface) {
            // No cart to read a currency from: the merchant's own enabled methods stay shown.
            return true;
        }

        // The order is charged in the quote's base currency, so that is the currency the account
        // must offer the method in.
        $currency = $quote->getCurrency();
        $currencyCode = $currency instanceof CurrencyInterface ? (string) $currency->getBaseCurrencyCode() : '';

        return $this->accountFacts->offers($wireType, $currencyCode);
    }
}
