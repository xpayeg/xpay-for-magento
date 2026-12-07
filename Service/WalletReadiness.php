<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service;

use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\Connect\ApiClientBuilder;
use XPayEG\Payment\XPay\Registry\PaymentMethods;
use XPayEG\Payment\XPay\WalletFacts;

/**
 * Whether a wallet may reach the checkout: the XPay dashboard reports its website setup as
 * complete and, for Apple Pay, the last domain check found Apple's file at the store's own host.
 * Reads stored facts only, so an answer never waits on XPay or on the store's own web address.
 */
class WalletReadiness
{
    private AccountFacts $accountFacts;

    private Flags $flags;

    private ApiClientBuilder $apiClientBuilder;

    public function __construct(AccountFacts $accountFacts, Flags $flags, ApiClientBuilder $apiClientBuilder)
    {
        $this->accountFacts = $accountFacts;
        $this->flags = $flags;
        $this->apiClientBuilder = $apiClientBuilder;
    }

    /**
     * The dashboard step: the stored account reply marks the wallet's website setup complete. A
     * reply that lists no wallets, and no stored reply at all, say no.
     */
    public function dashboardReady(string $wireType): bool
    {
        return WalletFacts::dashboardReady($this->accountFacts->account() ?? [], $wireType);
    }

    /**
     * The domain step: the last domain check found Apple's file, and was made for the host of the
     * default store's secure base URL, the domain Apple verifies. The shopper's own request host
     * plays no part.
     */
    public function domainFound(): bool
    {
        return WalletFacts::checkFound(
            $this->flags->get(Flags::APPLE_PAY_DOMAIN_CHECK),
            WalletFacts::hostOf($this->apiClientBuilder->defaultStoreSecureBaseUrl())
        );
    }

    /**
     * Whether a wallet can run on this store: its dashboard step is complete and, for Apple Pay,
     * the domain step is too.
     */
    public function ready(string $wireType): bool
    {
        if (!$this->dashboardReady($wireType)) {
            return false;
        }
        return PaymentMethods::APPLE_PAY !== $wireType || $this->domainFound();
    }

    /**
     * Whether an enabled method may reach the checkout: every method that is not a wallet
     * always, a wallet only once it is ready.
     */
    public function offerable(string $wireType): bool
    {
        return !in_array($wireType, PaymentMethods::WALLETS, true) || $this->ready($wireType);
    }
}
