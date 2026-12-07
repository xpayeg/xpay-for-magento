<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Framework\FlagManager;

/**
 * Runtime state this module never puts in configuration: the account snapshot, webhook health,
 * the Connect flow's own bookkeeping, and the Apple Pay domain file with the result of its last
 * check. Each fact is its own flag in Magento's flag storage, under an `xpayeg_` prefix, written
 * whole -- a save always replaces one flag's entire value, so two writers can never merge into
 * one and leave a value neither of them actually wrote.
 */
class Flags
{
    private const PREFIX = 'xpayeg_';

    public const ACCOUNT = 'account';
    public const MERCHANT_ID = 'merchant_id';
    public const MERCHANT_NAME = 'merchant_name';
    public const WEBHOOK_ENDPOINT = 'webhook_endpoint';
    public const WEBHOOK_MONITORING_BEGAN_AT = 'webhook_monitoring_began_at';
    public const WEBHOOK_LAST_SUCCESS_AT = 'webhook_last_success_at';
    public const WEBHOOK_LAST_FAILURE_AT = 'webhook_last_failure_at';
    public const WEBHOOK_LAST_FAILURE_CODE = 'webhook_last_failure_code';
    public const WEBHOOK_RECONFIGURED_AT = 'webhook_reconfigured_at';
    public const OAUTH_CLIENT_ID = 'oauth_client_id';
    public const OAUTH_CLIENT_REGISTERED_AT = 'oauth_client_registered_at';
    public const OAUTH_CLIENT_CONSENTED = 'oauth_client_consented';
    public const CONNECT_FLOW = 'connect_flow';

    /**
     * Set when a Connect's account read passed the permission check for the stored keys. Only
     * the connection panel reads it: checkout, the return page and refunds test the key itself.
     */
    public const KEY_VALIDATED = 'key_validated';

    /**
     * The module version the stored webhook endpoint's subscribed events were last compared
     * with, so the comparison runs once per version.
     */
    public const SUBSCRIBED_EVENTS_CHECKED_FOR = 'subscribed_events_checked_for';

    /**
     * The last Apple Pay domain check: the host it was made for, whether Apple's file was found
     * and when. Written whole, and it counts only for that host.
     */
    public const APPLE_PAY_DOMAIN_CHECK = 'apple_pay_domain_check';

    /**
     * The domain verification file the merchant uploaded for Apple Pay, one string, byte for byte.
     */
    public const APPLE_PAY_DOMAIN_FILE = 'apple_pay_domain_file';

    private FlagManager $flagManager;

    public function __construct(FlagManager $flagManager)
    {
        $this->flagManager = $flagManager;
    }

    /**
     * @param string $fact One of this class's own constants.
     *
     * @return string|int|float|bool|array|null
     */
    public function get(string $fact)
    {
        return $this->flagManager->getFlagData(self::PREFIX . $fact);
    }

    /**
     * @param string                                   $fact  One of this class's own constants.
     * @param string|int|float|bool|array<mixed>|null  $value Replaces whatever was there whole.
     */
    public function set(string $fact, $value): void
    {
        $this->flagManager->saveFlag(self::PREFIX . $fact, $value);
    }

    /**
     * @param string $fact One of this class's own constants.
     */
    public function clear(string $fact): void
    {
        $this->flagManager->deleteFlag(self::PREFIX . $fact);
    }
}
