<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service;

use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Framework\Phrase;
use XPayEG\Payment\Model\ApiClientFactory;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\AppleDomain;
use XPayEG\Payment\Service\Webhook\WebhookConfigurator;
use XPayEG\Payment\XPay\AccountCurrencies;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Money;
use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * The connected account's snapshot, cached in flag storage with its own check time: read once at
 * Connect, refreshed best-effort afterwards rather than on every request that might need it. A
 * fetch that fails leaves the previous snapshot in place -- an account fact this module briefly
 * cannot confirm is a better failure than one that suddenly does not exist.
 */
class AccountFacts
{
    private const CACHE_SECONDS = 2 * 60 * 60;

    private Config $config;

    private Flags $flags;

    private ApiClientFactory $apiClientFactory;

    private EventSinkInterface $eventSink;

    private MessageManagerInterface $messageManager;

    private WebhookConfigurator $webhookConfigurator;

    private AppleDomain $appleDomain;

    public function __construct(
        Config $config,
        Flags $flags,
        ApiClientFactory $apiClientFactory,
        EventSinkInterface $eventSink,
        MessageManagerInterface $messageManager,
        WebhookConfigurator $webhookConfigurator,
        AppleDomain $appleDomain
    ) {
        $this->config = $config;
        $this->flags = $flags;
        $this->apiClientFactory = $apiClientFactory;
        $this->eventSink = $eventSink;
        $this->messageManager = $messageManager;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->appleDomain = $appleDomain;
    }

    /**
     * Persist an account snapshot already fetched elsewhere (Connect's own read), restarting the
     * cache's shelf life from now. The reply is kept as received, so a fact it leaves out is
     * absent from the snapshot; the one exception is the currency list of a reply that carries
     * none, which keeps the list of the previous reply from the same account in the same mode.
     *
     * @param array<string,mixed> $account Decoded GET /account response.
     */
    public function store(array $account): void
    {
        foreach (AccountCurrencies::refusedCurrencies($account) as $code) {
            $this->eventSink->error('account.decimals_mismatch', ['currency' => $code, 'module' => Money::decimals($code)]);
        }

        $previous = $this->account();
        $sameAccount = null !== $previous
            && ($previous['id'] ?? null) === ($account['id'] ?? null)
            && ($previous['livemode'] ?? null) === ($account['livemode'] ?? null);

        // A reply with no usable currencies keeps the last good list, as long as it is the same
        // account in the same mode. A reply from another account or mode without a name must not
        // leave the previous account's name behind.
        if ($sameAccount && [] === AccountCurrencies::mapFromAccount($account)
            && [] !== AccountCurrencies::mapFromAccount($previous)) {
            $account['supportedCurrencies'] = $previous['supportedCurrencies'];
        }

        $this->flags->set(Flags::ACCOUNT, ['account' => $account, 'checked_at' => time()]);

        $merchantId = $account['id'] ?? null;
        if (is_string($merchantId) && '' !== $merchantId) {
            $this->flags->set(Flags::MERCHANT_ID, $merchantId);
        }
        $merchantName = $account['displayName'] ?? null;
        if (is_string($merchantName) && '' !== $merchantName) {
            $this->flags->set(Flags::MERCHANT_NAME, $merchantName);
        } elseif (!$sameAccount) {
            $this->flags->clear(Flags::MERCHANT_NAME);
        }
    }

    /**
     * The last stored account snapshot, or null when nothing has been fetched yet.
     *
     * @return array<string,mixed>|null
     */
    public function account(): ?array
    {
        $record = $this->flags->get(Flags::ACCOUNT);
        $account = is_array($record) ? ($record['account'] ?? null) : null;
        return is_array($account) ? $account : null;
    }

    /**
     * The types a session may name for one method in a currency: null while no currency list is
     * cached, the method's own type when the currency lists it, empty when it does not.
     *
     * @return string[]|null
     */
    public function allowedTypes(string $wireType, string $currency): ?array
    {
        return AccountCurrencies::allowedTypes(
            AccountCurrencies::mapFromAccount($this->account() ?? []),
            $wireType,
            $currency
        );
    }

    /**
     * Whether one method is offered for a currency by the cached account snapshot.
     */
    public function offers(string $wireType, string $currency): bool
    {
        return AccountCurrencies::offers(
            AccountCurrencies::mapFromAccount($this->account() ?? []),
            $wireType,
            $currency
        );
    }

    /**
     * Re-read the account for a session create the platform refused, store it, and return the
     * method types the fresh reply lists for the currency. A failed read throws.
     *
     * @return string[]
     * @throws ApiException
     */
    public function refreshTypesFor(string $currency): array
    {
        $account = $this->apiClientFactory->create()->getAccount(ApiClient::SHOPPER_READ_TIMEOUT_SECONDS);
        $this->store($account);
        return AccountCurrencies::typesForCurrency(AccountCurrencies::mapFromAccount($account), $currency) ?? [];
    }

    /**
     * Force a fresh read and show the merchant the outcome: this is the account status card's own
     * "Refresh account details" action. A missing webhook endpoint, or one recorded by another
     * key, is created quietly when the key may manage webhooks.
     */
    public function refresh(): void
    {
        if (null !== $this->readAndCheck()) {
            $this->messageManager->addErrorMessage(
                __('Could not reach the store. Reload the page and try again.')
            );
            return;
        }
        $this->messageManager->addSuccessMessage(__('Account details refreshed.'));
    }

    /**
     * The notice for an account read that XPay refused, or null for any other failure: a 401 says
     * the key was refused, and a 403 that says the key may not act for the account says it looks
     * like a publishable key.
     */
    public function refusedKeyNotice(ApiException $exception): ?Phrase
    {
        $status = $exception->getHttpStatus();
        if (401 === $status) {
            return __(
                'XPay: the stored secret key was refused. It may have been revoked in your XPay dashboard. '
                . 'Connect again to store a fresh key.'
            );
        }
        if (403 === $status && ErrorCodes::API_PERMISSION_DENIED === $exception->getErrorCode()) {
            return __(
                'XPay: the stored key cannot act for your account. It looks like a publishable key, which '
                . 'belongs in the browser, not on the server. Connect again to store the right keys.'
            );
        }

        return null;
    }

    /**
     * Read the account again once the Payment Methods section is saved, and check Apple's file
     * when the account offers Apple Pay. Silent and best-effort, as the re-read of keys that were
     * already proved: no notice on success or on failure, and the stored snapshot stays on
     * failure. Keys not yet proved (a Connect whose account read failed) are the one case that
     * speaks: a read that XPay refuses is named, as at Connect, and any other failed read says the
     * connection is unconfirmed. There is nothing to read while the module is not connected, and the
     * section is saved before the first Connect too.
     */
    public function refreshAfterSectionSave(): void
    {
        if (!$this->config->isConnected()) {
            return;
        }
        $failure = $this->readAndCheck();
        if (null === $failure || $this->config->isKeyValidated()) {
            return;
        }
        $notice = $this->refusedKeyNotice($failure);
        if (null !== $notice) {
            $this->messageManager->addErrorMessage($notice);
            return;
        }
        $this->messageManager->addSuccessMessage(
            __(
                'XPay: settings saved. XPay could not be reached just now, so the connection is unconfirmed. '
                . 'Reload this page in a moment to check it.'
            )
        );
    }

    /**
     * The failure when the account could not be read, null once it was read. The read is stored, the
     * webhook endpoint is healed when the key may manage webhooks, and Apple's file is checked when
     * the stored account offers Apple Pay.
     */
    private function readAndCheck(): ?ApiException
    {
        try {
            $account = $this->apiClientFactory->create()->getAccount();
        } catch (ApiException $exception) {
            $this->eventSink->event('account.refresh_failed', ['code' => $exception->getErrorCode()]);
            return $exception;
        }
        $this->store($account);
        $key = $this->config->restrictedKey();
        if (null !== $key) {
            // The notice this heal returns is for a connect that just proved its keys; nothing
            // was re-validated here, so it is dropped.
            $this->webhookConfigurator->maybeConfigure($key, $account);
        }
        $this->appleDomain->checkWhenOffered($this->account());
        $this->eventSink->event('account.refreshed', []);
        return null;
    }

    /**
     * Re-read the account once the cached facts are older than their shelf life. Quiet and
     * best-effort: on failure the cache keeps its last good values, and the check time is stamped
     * before the call so a down API costs one bounded-timeout attempt, not one per caller.
     */
    public function refreshIfStale(): void
    {
        if (!$this->config->isConnected()) {
            return;
        }
        $record = $this->flags->get(Flags::ACCOUNT);
        $checkedAt = is_array($record) && isset($record['checked_at']) ? (int) $record['checked_at'] : 0;
        if ((time() - $checkedAt) < self::CACHE_SECONDS) {
            return;
        }

        $account = is_array($record) && isset($record['account']) && is_array($record['account'])
            ? $record['account']
            : [];
        $this->flags->set(Flags::ACCOUNT, ['account' => $account, 'checked_at' => time()]);

        try {
            $fresh = $this->apiClientFactory->create()->getAccount(ApiClient::SHOPPER_READ_TIMEOUT_SECONDS);
        } catch (ApiException $exception) {
            $this->eventSink->event('account.refresh_failed', ['code' => $exception->getErrorCode()]);
            return;
        }

        $this->store($fresh);
        $this->eventSink->event('account.refreshed', []);
    }
}
