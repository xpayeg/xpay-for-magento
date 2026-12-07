<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * The only place amounts are converted between decimal strings and XPay's integer minor units.
 *
 * Every conversion is string arithmetic: a float loses precision before any of this code ever
 * sees it, and a hardcoded two-decimal assumption silently corrupts the currencies that carry
 * three.
 */
class Money
{
    /**
     * Minor-unit exponents for every ISO 4217 currency that does not carry two.
     *
     * Everything else defaults to two.
     */
    private const DECIMALS = [
        // Currencies with no minor unit.
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'ISK' => 0,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'MGA' => 0,
        'PYG' => 0,
        'RWF' => 0,
        'UGX' => 0,
        'UYI' => 0,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,
        // Currencies with three decimals.
        'BHD' => 3,
        'IQD' => 3,
        'JOD' => 3,
        'KWD' => 3,
        'LYD' => 3,
        'OMR' => 3,
        'TND' => 3,
        // Currencies with four decimals.
        'CLF' => 4,
        'UYW' => 4,
    ];

    /**
     * The fallback list, used only when no account currency list is cached.
     */
    private const KNOWN_CURRENCIES = [
        'EGP', 'USD', 'EUR', 'GBP', 'SAR', 'AED', 'QAR', 'KWD', 'JOD', 'OMR', 'BHD', 'AUD', 'CAD', 'CNY',
    ];

    /**
     * The currencies the platform accepts while no account currency list is cached.
     *
     * @return string[]
     */
    public static function knownCurrencies(): array
    {
        return self::KNOWN_CURRENCIES;
    }

    /**
     * The minor-unit exponent for a currency, defaulting to two.
     *
     * @param string $currency ISO code, any case.
     */
    public static function decimals(string $currency): int
    {
        $currency = strtoupper($currency);
        return self::DECIMALS[$currency] ?? 2;
    }

    /**
     * Integer minor units to a decimal string.
     *
     * @param int    $minor    Amount in minor units.
     * @param string $currency ISO code.
     */
    public static function fromMinor(int $minor, string $currency): string
    {
        $decimals = self::decimals($currency);
        $negative = $minor < 0;
        $digits = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, strlen($digits) - $decimals);
        $fraction = $decimals > 0 ? '.' . substr($digits, -1 * $decimals) : '';
        return ($negative ? '-' : '') . $whole . $fraction;
    }

    /**
     * A minor-units amount out of whatever shape the platform sent it in.
     *
     * A real integer, or the same whole number carried as text. Never a boolean, a fraction, or
     * anything else — null then, and the caller treats that as "no usable amount" rather than
     * guessing zero.
     *
     * @param mixed $value
     */
    public static function parseMinor($value): ?int
    {
        if (is_bool($value)) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return floor($value) === $value ? (int) $value : null;
        }
        if (is_string($value)) {
            $text = trim($value);
            if (1 === preg_match('/^[+-]?\d+(?:\.0+)?$/', $text)) {
                return (int) $text;
            }
        }
        return null;
    }

    /**
     * What a checkout session is priced at: amount and currency, or null when it does not say.
     *
     * Every amount on a session is in its price currency, the currency the order was placed in.
     * When the card is charged in another currency, `presentmentDetails` says what it is charged;
     * that figure is never the order's, so it is not read here.
     *
     * Reads `amountSubtotal`, never `amountTotal` -- the platform adds any discount, fee and
     * collected tax into the total, and this module sends one line item carrying the order
     * total and nothing else, so the subtotal is the figure that corresponds to it.
     *
     * Returns null rather than guessing: a missing field must never be able to block a payment,
     * only a present-and-different one.
     *
     * @param array<string,mixed> $session Session payload from the API.
     *
     * @return array{amount:int,currency:string}|null
     */
    public static function sessionPrice(array $session): ?array
    {
        if (
            isset($session['amountSubtotal'], $session['currency'])
            && is_numeric($session['amountSubtotal'])
            && is_string($session['currency'])
            && '' !== $session['currency']
        ) {
            return [
                'amount' => (int) $session['amountSubtotal'],
                'currency' => strtoupper($session['currency']),
            ];
        }

        return null;
    }

    /**
     * A Magento decimal amount to integer minor units, without ever comparing two floats.
     *
     * Magento's own order and quote totals reach PHP as strings from the database and as floats
     * after a calculation. A float is first written with `sprintf('%.4F')`; a string is taken as
     * it is. Any plain decimal number is accepted, and digits beyond the currency's exponent are
     * rounded half up on the first of them alone: later digits do not count.
     *
     * @param string|float $value    The stored or computed total.
     * @param string       $currency ISO code.
     *
     * @throws \InvalidArgumentException When the value is not a plain decimal number.
     */
    public static function fromMagentoDecimal($value, string $currency): int
    {
        if (is_float($value)) {
            $text = sprintf('%.4F', $value);
        } elseif (is_string($value)) {
            $text = trim($value);
        } else {
            throw new \InvalidArgumentException('Amount must be a string or a float');
        }

        if ('' === $text || '-' === $text || 1 !== preg_match('/^-?\d*(\.\d+)?$/', $text)) {
            throw new \InvalidArgumentException('Amount is not a plain decimal number');
        }
        $negative = 0 === strpos($text, '-');
        if ($negative) {
            $text = substr($text, 1);
        }
        $decimals = self::decimals($currency);
        $parts = explode('.', $text, 2);
        $whole = '' === $parts[0] ? '0' : $parts[0];
        $fraction = $parts[1] ?? '';
        // Half up on the digit after the currency's exponent; later digits do not count.
        $fraction = str_pad(substr($fraction, 0, $decimals + 1), $decimals + 1, '0');
        $minor = (int) ($whole . substr($fraction, 0, $decimals));
        if ((int) $fraction[$decimals] >= 5) {
            ++$minor;
        }
        return $negative ? -$minor : $minor;
    }
}
