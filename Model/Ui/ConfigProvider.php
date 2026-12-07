<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Locale\ResolverInterface as LocaleResolverInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Payment\Helper\Data as PaymentHelper;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Service\AccountFacts;
use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * Server values the checkout's payment step needs, one block per available XPay method under
 * `window.checkoutConfig.payment.<code>`: the publishable key, the SDK URL, the Theme as the
 * element's colour mode, the method's wire type, the wallet types, its description and brand mark,
 * the locale, the endpoint URLs and the shopper-facing strings. Nothing secret ever reaches the
 * browser -- the restricted key never leaves the server.
 */
class ConfigProvider implements ConfigProviderInterface
{
    private PaymentHelper $paymentHelper;

    private CheckoutSession $checkoutSession;

    private Config $config;

    private UrlInterface $urlBuilder;

    private LocaleResolverInterface $localeResolver;

    private AccountFacts $accountFacts;

    private AssetRepository $assetRepository;

    public function __construct(
        PaymentHelper $paymentHelper,
        CheckoutSession $checkoutSession,
        Config $config,
        UrlInterface $urlBuilder,
        LocaleResolverInterface $localeResolver,
        AccountFacts $accountFacts,
        AssetRepository $assetRepository
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->checkoutSession = $checkoutSession;
        $this->config = $config;
        $this->urlBuilder = $urlBuilder;
        $this->localeResolver = $localeResolver;
        $this->accountFacts = $accountFacts;
        $this->assetRepository = $assetRepository;
    }

    /**
     * @return array<string,mixed>
     */
    public function getConfig(): array
    {
        // Before the availability check below, which answers from the cached account snapshot.
        $this->accountFacts->refreshIfStale();

        $quote = $this->checkoutSession->getQuote();
        $payment = [];

        foreach (PaymentMethods::ALL as $wireType) {
            $code = PaymentMethods::methodCode($wireType);
            $method = $this->paymentHelper->getMethodInstance($code);
            if (!$method->isAvailable($quote)) {
                continue;
            }
            $payment[$code] = $this->methodConfig($wireType);
        }

        return [] === $payment ? [] : ['payment' => $payment];
    }

    /**
     * @return array<string,mixed>
     */
    private function methodConfig(string $wireType): array
    {
        return [
            'publishableKey' => $this->config->publishableKey() ?? '',
            'sdkUrl' => $this->config->sdkUrl(),
            'colorMode' => $this->config->colorMode(),
            'paymentMethodTypes' => [$wireType],
            // The whole wallet list in every block: the fields tell a wallet's approval from a
            // card's by it.
            'walletTypes' => PaymentMethods::WALLETS,
            'description' => $this->description($wireType),
            'icon' => $this->icon($wireType),
            'payNow' => (string) __('Pay now'),
            'locale' => 0 === strpos($this->localeResolver->getLocale(), 'ar_') ? 'ar' : 'en',
            'sessionUrl' => $this->urlBuilder->getUrl('xpayeg/checkout/session'),
            'outcomeUrl' => $this->urlBuilder->getUrl('xpayeg/checkout/outcome'),
            'i18n' => $this->strings(),
        ];
    }

    private function description(string $wireType): string
    {
        return (string) match ($wireType) {
            PaymentMethods::CARD => __('Pay with your Visa, Mastercard or Meeza card.'),
            PaymentMethods::VALU => __('Split your payment into installments with ValU.'),
            PaymentMethods::FAWRY => __('Get a reference code and pay at any Fawry point or in the app.'),
            PaymentMethods::APPLE_PAY => __('Pay securely with Apple Pay.'),
        };
    }

    /**
     * @return array{url:string,width:int,height:int}
     */
    private function icon(string $wireType): array
    {
        $icon = PaymentMethods::ICONS[$wireType];
        return [
            'url' => $this->assetRepository->getUrl('XPayEG_Payment::images/' . $icon['file']),
            'width' => $icon['width'],
            'height' => $icon['height'],
        ];
    }

    /**
     * @return array<string,string>
     */
    private function strings(): array
    {
        return [
            'unavailable' => (string) __('Payment is unavailable right now. Please try again in a moment.'),
            'totalChanged' => (string) __('Your order total changed. Check the new total and try again.'),
            'notCompleted' => (string) __('Payment was not completed. Your order is saved, and you can try again.'),
            'confirmSlow' => (string) __(
                'This payment is taking longer than expected. Do not pay again. Check your order status '
                . 'or your XPay app before retrying, and contact us if you are unsure.'
            ),
            'notReady' => (string) __('The payment fields are still loading. Please try again in a moment.'),
            'incomplete' => (string) __('Please finish filling in the payment details before placing your order.'),
            'notStarted' => (string) __(
                'The payment could not be started. Please try again. Your card has not been charged.'
            ),
        ];
    }
}
