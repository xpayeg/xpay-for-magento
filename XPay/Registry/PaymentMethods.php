<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Registry;

/**
 * Registry for the payment method types this module offers: card, ValU, Fawry and Apple Pay,
 * the exact lowercase wire strings the XPay API uses for each. Every one of them becomes its own
 * Magento payment method, named `xpayeg_<type>`.
 */
class PaymentMethods
{
    public const CARD = 'card';
    public const VALU = 'valu';
    public const FAWRY = 'fawry';
    public const APPLE_PAY = 'apple_pay';

    /**
     * @var string[]
     */
    public const ALL = [self::CARD, self::VALU, self::FAWRY, self::APPLE_PAY];

    /**
     * The wallet methods. A wallet needs setup on the merchant's side before it can be offered,
     * and its payment approval is collected before the order exists, so it is told apart from the
     * methods whose fields the shopper types.
     *
     * @var string[]
     */
    public const WALLETS = [self::APPLE_PAY];

    /**
     * The brand mark of each method: its file under the module's images folder and the size it
     * is drawn at, in pixels, as the width and height of the image tag. The sizes are the
     * largest each mark fits in 56 by 24 keeping its proportions.
     *
     * @var array<string,array{file:string,width:int,height:int}>
     */
    public const ICONS = [
        self::CARD => ['file' => 'card-networks.svg', 'width' => 56, 'height' => 11],
        self::VALU => ['file' => 'valu.svg', 'width' => 42, 'height' => 24],
        self::FAWRY => ['file' => 'fawry.svg', 'width' => 24, 'height' => 24],
        self::APPLE_PAY => ['file' => 'apple-pay.svg', 'width' => 37, 'height' => 24],
    ];

    /**
     * The Magento payment method code for a wire type.
     *
     * One XPay method becomes one Magento payment method, so each gets its own title, sort
     * order and total limits.
     *
     * @param string $type Wire type, one of the constants above.
     */
    public static function methodCode(string $type): string
    {
        return 'xpayeg_' . $type;
    }
}
