<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Connect;

use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Framework\Phrase;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\CredentialWriter;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\AccountFacts;
use XPayEG\Payment\Service\Webhook\WebhookConfigurator;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;

/**
 * Turns a validated Connect exchange into a working connection: the keys, the proof that they
 * work, the account snapshot and the webhook, each reported to the merchant as a page message.
 *
 * The platform has already retired the previous key of the same plane by the time this runs, so
 * a first or same-plane connect writes its keys immediately, before the account is read with
 * them, and keeps them on every later failure: only the proof, and on a failed read the account
 * facts, are cleared. Right after writing them, an endpoint recorded by a different key is
 * deleted with that key; the platform has usually revoked that key already, so the attempt often
 * fails and is only logged. A connect to the OTHER plane still has a working previous key, so its
 * keys wait until the account read and the permission check pass, and only then replace it. A
 * refused read of the new keys (a 401, or a 403 that says the key may not act for the account) is
 * named as an error; any other failed read is the unconfirmed message.
 */
class Provisioner
{
    private Config $config;

    private Flags $flags;

    private CredentialWriter $credentialWriter;

    private WebhookConfigurator $webhookConfigurator;

    private AccountFacts $accountFacts;

    private ApiClientBuilder $apiClientBuilder;

    private MessageManagerInterface $messageManager;

    private EventSinkInterface $eventSink;

    public function __construct(
        Config $config,
        Flags $flags,
        CredentialWriter $credentialWriter,
        WebhookConfigurator $webhookConfigurator,
        AccountFacts $accountFacts,
        ApiClientBuilder $apiClientBuilder,
        MessageManagerInterface $messageManager,
        EventSinkInterface $eventSink
    ) {
        $this->config = $config;
        $this->flags = $flags;
        $this->credentialWriter = $credentialWriter;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->accountFacts = $accountFacts;
        $this->apiClientBuilder = $apiClientBuilder;
        $this->messageManager = $messageManager;
        $this->eventSink = $eventSink;
    }

    /**
     * Provision a Connect exchange whose token response has already passed every gate that does
     * not depend on the delivered key itself (state, issuer, exchange, response shape).
     *
     * @param array{restricted:string,publishable:string} $keys The delivered key pair.
     * @param bool                                          $live Which plane was requested.
     */
    public function provision(array $keys, bool $live): void
    {
        $targetPlane = $live ? Config::PLANE_LIVE : Config::PLANE_TEST;
        $replaces = $this->config->isConnected() && $this->config->plane() !== $targetPlane;

        if (!$replaces) {
            $this->writeKeys($keys);
            $this->flags->clear(Flags::KEY_VALIDATED);
            $this->webhookConfigurator->retireWhenKeyChanged($keys['restricted']);
        }

        try {
            $account = $this->apiClientBuilder->forKey($keys['restricted'])->getAccount();
        } catch (ApiException $exception) {
            $this->eventSink->event('connect.account_fetch_failed', ['code' => $exception->getErrorCode()]);
            if ($replaces) {
                $this->messageManager->addErrorMessage($this->genericFailureMessage());
                return;
            }
            // These keys are unproved, so the stored facts may describe the account the previous
            // keys belonged to: checkout must not offer that account's methods.
            $this->flags->clear(Flags::ACCOUNT);
            $this->flags->clear(Flags::MERCHANT_ID);
            $this->flags->clear(Flags::MERCHANT_NAME);
            $refusal = $this->accountFacts->refusedKeyNotice($exception);
            if (null !== $refusal) {
                $this->messageManager->addErrorMessage($refusal);
                return;
            }
            $this->messageManager->addSuccessMessage(__(
                'XPay: keys saved. XPay could not be reached just now, so the connection is unconfirmed. '
                . 'Connect again in a moment to check it.'
            ));
            return;
        }

        $missing = $this->missingPermissions($account);
        if ([] !== $missing) {
            $this->eventSink->event('connect.permission_missing', ['missing' => implode(',', array_keys($missing))]);
            $this->messageManager->addErrorMessage(__(
                'XPay: this key is missing: %1. Connect again from the settings screen to mint a key '
                . 'with everything the module needs.',
                implode(', ', $missing)
            ));
            return;
        }

        if ($replaces) {
            $this->writeKeys($keys);
            $this->webhookConfigurator->retire();
        }
        $this->flags->set(Flags::KEY_VALIDATED, 1);
        $this->accountFacts->store($account);

        $webhookNotice = $this->webhookConfigurator->maybeConfigure($keys['restricted'], $account);
        if (null !== $webhookNotice) {
            $this->messageManager->addSuccessMessage($webhookNotice);
        }

        if ($live && isset($account['livePaymentsEnabled']) && false === $account['livePaymentsEnabled']) {
            $this->messageManager->addSuccessMessage(__(
                'XPay connected (live mode). Your account is not activated for live payments yet, so '
                . 'payments stay off until XPay activates it. Use Switch to a test account to keep '
                . 'testing in the meantime.'
            ));
        } else {
            $this->messageManager->addSuccessMessage(
                $live ? __('XPay connected (live mode).') : __('XPay connected (test mode).')
            );
        }

        $this->eventSink->event('connect.completed', ['live_mode' => $live]);
    }

    /**
     * @param array{restricted:string,publishable:string} $keys
     */
    private function writeKeys(array $keys): void
    {
        $this->credentialWriter->save([
            Config::XML_PATH_RESTRICTED_KEY => $keys['restricted'],
            Config::XML_PATH_PUBLISHABLE_KEY => $keys['publishable'],
        ]);
    }

    /**
     * The two permissions this module cannot work without: every payment opens a checkout
     * session and every refund is a refund request. Missing ones are named by the label a
     * merchant sees on the key's permission list, so the right boxes get ticked.
     *
     * @param array<string,mixed> $account
     *
     * @return array<string,string> Missing permission (wire name) to its label.
     */
    private function missingPermissions(array $account): array
    {
        $granted = $account['apiKey']['permissions'] ?? [];
        $granted = is_array($granted) ? $granted : [];

        $required = [
            'CHECKOUT_SESSIONS_WRITE' => __('Checkout Sessions (write)'),
            'REFUNDS_WRITE' => __('Refunds (write)'),
        ];

        $missing = [];
        foreach ($required as $permission => $label) {
            if (!in_array($permission, $granted, true)) {
                $missing[$permission] = (string) $label;
            }
        }
        return $missing;
    }

    private function genericFailureMessage(): Phrase
    {
        return __(
            'XPay: the connection could not be completed. Nothing changed. Try again in a moment. '
            . 'If it keeps failing, the XPay log files in var/log carry the details.'
        );
    }
}
