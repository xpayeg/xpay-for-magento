<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Webhook;

use Magento\Framework\Module\PackageInfo;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;

/**
 * After a module upgrade, compares the stored webhook endpoint's subscribed events with this
 * version's list, once per version, and recreates the endpoint only when they differ. Run from the
 * next administrator sign-in, because reading the module version loads every module's
 * composer.json, too much to do on every admin request.
 */
class SubscribedEventsCheck
{
    private const MODULE_NAME = 'XPayEG_Payment';

    private Flags $flags;

    private Config $config;

    private PackageInfo $packageInfo;

    private WebhookConfigurator $webhookConfigurator;

    private EventSinkInterface $events;

    public function __construct(
        Flags $flags,
        Config $config,
        PackageInfo $packageInfo,
        WebhookConfigurator $webhookConfigurator,
        EventSinkInterface $events
    ) {
        $this->flags = $flags;
        $this->config = $config;
        $this->packageInfo = $packageInfo;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->events = $events;
    }

    /**
     * Never throws a platform failure: a failed list call is logged inside the configurator, a
     * failed create is logged here.
     */
    public function run(): void
    {
        $version = $this->packageInfo->getVersion(self::MODULE_NAME);
        if ($this->flags->get(Flags::SUBSCRIBED_EVENTS_CHECKED_FOR) === $version) {
            return;
        }
        // Stored before any call, so a failing platform is asked once per version, not at every
        // sign-in.
        $this->flags->set(Flags::SUBSCRIBED_EVENTS_CHECKED_FOR, $version);

        $key = $this->config->restrictedKey();
        if (null === $key) {
            return;
        }

        try {
            $this->webhookConfigurator->reconcile($key);
        } catch (ApiException $e) {
            $this->events->event('webhook.reconfigure_failed', ['code' => $e->getErrorCode()]);
        }
    }
}
