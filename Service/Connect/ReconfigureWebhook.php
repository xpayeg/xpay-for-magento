<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Connect;

use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Model\WebhookState;
use XPayEG\Payment\Service\Webhook\WebhookConfigurator;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;

/**
 * The connection screen's own recovery for an endpoint deleted or misconfigured at XPay's side:
 * recreate it from scratch with the currently connected key. Rate-limited to once a minute, with
 * the cooldown stamp written before any work runs, so a second click inside the window is refused
 * whatever the first attempt's outcome turns out to be.
 */
class ReconfigureWebhook
{
    private const COOLDOWN_SECONDS = 60;

    private Config $config;

    private Flags $flags;

    private WebhookConfigurator $webhookConfigurator;

    private WebhookState $webhookState;

    private MessageManagerInterface $messageManager;

    private EventSinkInterface $eventSink;

    public function __construct(
        Config $config,
        Flags $flags,
        WebhookConfigurator $webhookConfigurator,
        WebhookState $webhookState,
        MessageManagerInterface $messageManager,
        EventSinkInterface $eventSink
    ) {
        $this->config = $config;
        $this->flags = $flags;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->webhookState = $webhookState;
        $this->messageManager = $messageManager;
        $this->eventSink = $eventSink;
    }

    public function reconfigure(): void
    {
        $now = time();
        $last = $this->flags->get(Flags::WEBHOOK_RECONFIGURED_AT);
        $lastAt = is_numeric($last) ? (int) $last : 0;
        if (0 !== $lastAt && ($now - $lastAt) < self::COOLDOWN_SECONDS) {
            $this->messageManager->addErrorMessage(__('Just reconfigured. Give it a minute before trying again.'));
            return;
        }
        $this->flags->set(Flags::WEBHOOK_RECONFIGURED_AT, $now);

        $key = $this->config->restrictedKey();
        if (null === $key) {
            $this->messageManager->addErrorMessage(__('XPay: connect an account first.'));
            return;
        }

        try {
            $this->webhookConfigurator->configure($key);
        } catch (ApiException $exception) {
            $this->eventSink->event('connect.reconfigure_failed', ['code' => $exception->getErrorCode()]);
            $this->messageManager->addErrorMessage(
                $this->webhookState->reasonSentence($exception->getErrorCode())
            );
            return;
        }

        $this->eventSink->event('webhook.reconfigured_by_admin', []);
        $this->messageManager->addSuccessMessage(
            __('Webhook reconfigured. The signing secret was stored for you.')
        );
    }
}
