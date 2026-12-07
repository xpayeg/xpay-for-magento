<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Config;

use Magento\Config\Model\Config\Structure\ElementVisibilityInterface;
use XPayEG\Payment\Service\AccountFacts;
use XPayEG\Payment\Service\WalletReadiness;
use XPayEG\Payment\XPay\AccountCurrencies;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * Hides the group of an XPay payment method that the connected account cannot charge in any
 * currency. While the account is unknown (no snapshot yet, or one that lists no currencies) the
 * card, ValU and Fawry groups stay listed, because a method's group is the only place its
 * Enabled, Title and limits live; a wallet's group is listed only once the account names it. A
 * wallet's Enabled field is shown disabled, with its inheritance box locked, while the wallet's
 * setup is incomplete.
 */
class MethodGroupVisibility implements ElementVisibilityInterface
{
    private AccountFacts $accountFacts;

    private WalletReadiness $walletReadiness;

    private bool $resolved = false;

    /**
     * @var list<string>|null
     */
    private ?array $types = null;

    public function __construct(AccountFacts $accountFacts, WalletReadiness $walletReadiness)
    {
        $this->accountFacts = $accountFacts;
        $this->walletReadiness = $walletReadiness;
    }

    /**
     * Magento's PayPal module substitutes a country section (`payment_us`, `payment_other` and so
     * on) for the payment section, so the section part of the path is not always `payment`.
     *
     * @param string $path The path of the element in the system.xml structure.
     */
    public function isHidden($path)
    {
        if (1 !== preg_match('#^payment(?:_[a-z]+)?/xpayeg_([a-z_]+)(?:/|$)#', (string) $path, $match)) {
            return false;
        }
        if (!in_array($match[1], PaymentMethods::ALL, true)) {
            return false;
        }
        $types = $this->chargeableTypes();
        if (in_array($match[1], PaymentMethods::WALLETS, true)) {
            return null === $types || !in_array($match[1], $types, true);
        }
        return null !== $types && !in_array($match[1], $types, true);
    }

    /**
     * @param string $path The path of the element in the system.xml structure.
     */
    public function isDisabled($path)
    {
        if (1 !== preg_match('#^payment(?:_[a-z]+)?/xpayeg_([a-z_]+)/active$#', (string) $path, $match)) {
            return false;
        }
        return in_array($match[1], PaymentMethods::WALLETS, true) && !$this->walletReadiness->ready($match[1]);
    }

    /**
     * The method types the cached account snapshot names for some currency, or null when the
     * account is unknown. The configuration page asks about every element, so the snapshot is
     * read once per request.
     *
     * @return list<string>|null
     */
    private function chargeableTypes(): ?array
    {
        if ($this->resolved) {
            return $this->types;
        }
        $this->resolved = true;

        $map = AccountCurrencies::mapFromAccount($this->accountFacts->account() ?? []);
        if ([] === $map) {
            return null;
        }

        $types = [];
        foreach ($map as $methods) {
            foreach ($methods as $method) {
                if (!in_array($method, $types, true)) {
                    $types[] = $method;
                }
            }
        }

        $this->types = $types;
        return $this->types;
    }
}
