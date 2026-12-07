<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Model\WebhookState;
use XPayEG\Payment\Service\AccountFacts;

/**
 * The rows above the Connection panel that say what is connected: whether it is a test or a
 * live account, the merchant's name and id, whether the account, its payments and its webhook
 * are in order, and how the last webhook event went. The block is one shared instance for all
 * seven, told apart by the field id, so it keeps nothing per row. Nothing prints until a
 * Connect has proved the keys, and every value is read from facts already stored: showing the
 * screen asks nothing of XPay.
 */
class ConnectionStatusField extends Field
{
    public const ACCOUNT_TYPE = 'account_type';
    public const MERCHANT_NAME = 'merchant_name';
    public const MERCHANT_ID = 'merchant_id';
    public const ACCOUNT = 'account';
    public const PAYMENTS = 'payments';
    public const WEBHOOK = 'webhook';
    public const WEBHOOK_HEALTH = 'webhook_health';

    private Config $config;

    private Flags $flags;

    private AccountFacts $accountFacts;

    private WebhookState $webhookState;

    public function __construct(
        Context $context,
        Config $config,
        Flags $flags,
        AccountFacts $accountFacts,
        WebhookState $webhookState,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data, $secureRenderer);
        $this->config = $config;
        $this->flags = $flags;
        $this->accountFacts = $accountFacts;
        $this->webhookState = $webhookState;
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    public function render(AbstractElement $element): string
    {
        if (!$this->config->isKeyValidated()) {
            return '';
        }
        $value = $this->valueOf((string) ($element->getFieldConfig()['id'] ?? ''));
        if (null === $value) {
            return '';
        }
        $element->setValue($value);

        return parent::render($element);
    }

    /**
     * What the row reads, or null when the row has nothing to say and prints nothing.
     */
    private function valueOf(string $fieldId): ?string
    {
        if (self::ACCOUNT_TYPE === $fieldId) {
            return (string) (Config::PLANE_LIVE === $this->config->plane() ? __('Live account') : __('Test account'));
        }
        if (self::MERCHANT_NAME === $fieldId) {
            return $this->storedText(Flags::MERCHANT_NAME);
        }
        if (self::MERCHANT_ID === $fieldId) {
            return $this->storedText(Flags::MERCHANT_ID);
        }
        if (self::ACCOUNT === $fieldId) {
            return (string) __('Connected');
        }
        if (self::PAYMENTS === $fieldId) {
            return (string) ($this->isAwaitingActivation() ? __('Awaiting activation') : __('Enabled'));
        }
        if (self::WEBHOOK === $fieldId) {
            return (string) ($this->config->isWebhookConfigured() ? __('Configured') : __('Not configured'));
        }
        if (self::WEBHOOK_HEALTH === $fieldId && $this->config->isWebhookConfigured()) {
            return (string) $this->webhookState->statusMessage();
        }

        return null;
    }

    private function storedText(string $fact): ?string
    {
        $value = $this->flags->get($fact);

        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * A live account the stored account snapshot says is not yet activated for live payments.
     */
    private function isAwaitingActivation(): bool
    {
        $account = $this->accountFacts->account();

        return Config::PLANE_LIVE === $this->config->plane()
            && null !== $account
            && false === ($account['livePaymentsEnabled'] ?? null);
    }
}
