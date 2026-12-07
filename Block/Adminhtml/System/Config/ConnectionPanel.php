<?php

declare(strict_types=1);

namespace XPayEG\Payment\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Page\FaviconInterface;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Service\Webhook\WebhookConfigurator;
use XPayEG\Payment\XPay\Connect\ConnectDecisions;
use XPayEG\Payment\XPay\Registry\Hosts;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * The XPay configuration screen's connection panel: the dashboard link, the get-started card
 * until a Connect has proved the keys, and after that the connection diagram, the heading of
 * the plane that is connected and the actions that change the connection. What is connected is
 * printed by the status rows above it. No key ever reaches this template -- everything it shows
 * comes from Magento's own flag storage and the decrypted scope config, never from a submitted
 * form field; every button posts to its own admin controller, which does the real work and
 * returns here.
 */
class ConnectionPanel extends Field
{
    /**
     * The file and drawn width of each method's mark on the get-started card, all 16 high.
     */
    private const METHOD_MARKS = [
        PaymentMethods::CARD => ['file' => 'card-networks.svg', 'width' => 80],
        PaymentMethods::VALU => ['file' => 'valu.svg', 'width' => 28],
        PaymentMethods::FAWRY => ['file' => 'fawry.svg', 'width' => 16],
    ];

    private const MARK_HEIGHT = 16;

    /**
     * @var string
     */
    protected $_template = 'XPayEG_Payment::system/config/connection_panel.phtml';

    private Config $config;

    private WebhookConfigurator $webhookConfigurator;

    private FaviconInterface $favicon;

    public function __construct(
        Context $context,
        Config $config,
        WebhookConfigurator $webhookConfigurator,
        FaviconInterface $favicon,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->config = $config;
        $this->webhookConfigurator = $webhookConfigurator;
        $this->favicon = $favicon;
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        return $this->_toHtml();
    }

    /**
     * Whether the stored keys have been proved by a Connect; until then the panel is the
     * get-started card, whatever is stored.
     */
    public function isConnected(): bool
    {
        return $this->config->isKeyValidated();
    }

    public function isLive(): bool
    {
        return Config::PLANE_LIVE === $this->config->plane();
    }

    /**
     * Whether an endpoint is recorded or a signing secret is stored.
     */
    public function isWebhookConfigured(): bool
    {
        return $this->config->isWebhookConfigured();
    }

    public function webhookUrl(): string
    {
        return $this->webhookConfigurator->endpointUrl();
    }

    public function isHttpsReady(): bool
    {
        return ConnectDecisions::isHttpsReady($this->getUrl('xpayeg/connect/callback', ['_nosecret' => true]));
    }

    public function dashboardUrl(): string
    {
        return Hosts::DASHBOARD_BASE;
    }

    public function xpayIconUrl(): string
    {
        return $this->getViewFileUrl('XPayEG_Payment::images/xpay-icon.svg');
    }

    public function xpayMarkUrl(): string
    {
        return $this->getViewFileUrl('XPayEG_Payment::images/xpay-mark.svg');
    }

    /**
     * The store side of the connection diagram: the store's own favicon, or a store glyph when
     * it has none.
     */
    public function storeIconUrl(): string
    {
        $favicon = $this->favicon->getFaviconFile();
        if (is_string($favicon) && '' !== $favicon) {
            return $favicon;
        }
        return $this->getViewFileUrl('XPayEG_Payment::images/store.svg');
    }

    /**
     * The marks of the methods the get-started card shows, in the module's own order, each named
     * by the title the merchant has set for that method.
     *
     * @return list<array{url:string,width:int,height:int,alt:string}>
     */
    public function methodMarks(): array
    {
        $marks = [];
        foreach (array_keys(self::METHOD_MARKS) as $type) {
            $marks[] = [
                'url' => $this->getViewFileUrl('XPayEG_Payment::images/' . self::METHOD_MARKS[$type]['file']),
                'width' => self::METHOD_MARKS[$type]['width'],
                'height' => self::MARK_HEIGHT,
                'alt' => (string) $this->_scopeConfig->getValue('payment/' . PaymentMethods::methodCode($type) . '/title'),
            ];
        }
        return $marks;
    }

    public function startUrl(): string
    {
        return $this->getUrl('xpayeg/connect/start');
    }

    public function goLiveUrl(): string
    {
        return $this->getUrl('xpayeg/connect/golive');
    }

    public function disconnectUrl(): string
    {
        return $this->getUrl('xpayeg/connect/disconnect');
    }

    public function refreshAccountUrl(): string
    {
        return $this->getUrl('xpayeg/connect/refreshaccount');
    }

    public function reconfigureWebhookUrl(): string
    {
        return $this->getUrl('xpayeg/connect/reconfigurewebhook');
    }
}
