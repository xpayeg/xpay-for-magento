<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Connect;

use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use XPayEG\Payment\Model\CredentialWriter;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\Webhook\WebhookConfigurator;
use XPayEG\Payment\XPay\EventSinkInterface;

/**
 * Disconnect: retires the webhook endpoint with its own key and clears the credentials and what
 * this module keeps about the connection: the webhook record, secret and health, the account
 * facts and the validation proof. Each method's Enabled setting and the OAuth client
 * registration are deliberately left alone -- the first is the merchant's own choice, and the
 * second names this store, not this connection, so a later Connect should not have to register
 * it again.
 */
class Disconnect
{
    /**
     * The webhook record, secret and health go with the endpoint's retirement; these are the
     * account facts and the validation proof that stay behind otherwise. An unfinished Connect
     * flow and the Reconfigure cooldown are not about the connection being removed, and are left
     * as they are.
     *
     * @var string[]
     */
    private const RUNTIME_FACTS_TO_CLEAR = [
        Flags::ACCOUNT,
        Flags::MERCHANT_ID,
        Flags::MERCHANT_NAME,
        Flags::KEY_VALIDATED,
    ];

    private Flags $flags;

    private CredentialWriter $credentialWriter;

    private WebhookConfigurator $webhookConfigurator;

    private MessageManagerInterface $messageManager;

    private EventSinkInterface $eventSink;

    public function __construct(
        Flags $flags,
        CredentialWriter $credentialWriter,
        WebhookConfigurator $webhookConfigurator,
        MessageManagerInterface $messageManager,
        EventSinkInterface $eventSink
    ) {
        $this->flags = $flags;
        $this->credentialWriter = $credentialWriter;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->messageManager = $messageManager;
        $this->eventSink = $eventSink;
    }

    public function disconnect(): void
    {
        $this->webhookConfigurator->retire();

        $this->credentialWriter->clear();
        foreach (self::RUNTIME_FACTS_TO_CLEAR as $fact) {
            $this->flags->clear($fact);
        }

        $this->eventSink->event('admin.disconnected', []);
        $this->messageManager->addSuccessMessage(__('Disconnected.'));
    }
}
