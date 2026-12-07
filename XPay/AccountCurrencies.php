<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

use XPayEG\Payment\XPay\Registry\PaymentMethods;

/**
 * What an account reply says about the currencies it can charge and the method types each one
 * carries, read by every caller through this one parser. Pure: no Magento class, no state.
 *
 * While no currency list is cached every enabled method stays shown, because each XPay method is
 * a payment method of its own and none stands in for the others. A wallet is the exception: it is
 * never offered on an unknown list, because it needs the account's word first.
 */
class AccountCurrencies
{
    /**
     * @param array<string,mixed> $account Decoded account reply.
     *
     * @return array<string,string[]> Uppercase currency code => method types. [] means unknown.
     */
    public static function mapFromAccount(array $account): array
    {
        $rows = $account['supportedCurrencies'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            $code = is_array($row) ? self::codeOf($row) : null;
            if (null === $code || self::decimalsDisagree($row)) {
                continue;
            }
            $types = [];
            if (isset($row['paymentMethodTypes']) && is_array($row['paymentMethodTypes'])) {
                $types = array_values(array_unique(array_filter($row['paymentMethodTypes'], 'is_string')));
            }
            $map[strtoupper($code)] = $types;
        }
        return $map;
    }

    /**
     * The account's currencies whose decimals the account states differently from this module's
     * own table, as uppercase codes. Every amount this module sends is converted by that table, so
     * such a currency would be charged ten or a hundred times off; the map leaves them out.
     *
     * @param array<string,mixed> $account Decoded account reply.
     *
     * @return string[]
     */
    public static function refusedCurrencies(array $account): array
    {
        $rows = $account['supportedCurrencies'] ?? null;
        $refused = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && self::codeOf($row) !== null && self::decimalsDisagree($row)) {
                    $refused[] = strtoupper((string) $row['code']);
                }
            }
        }
        return array_values(array_unique($refused));
    }

    /**
     * Whether a currency row states decimals that differ from this module's own table. A row that
     * states no decimals is taken as agreeing.
     *
     * @param array<string,mixed> $row One supportedCurrencies row with a string code.
     */
    private static function decimalsDisagree(array $row): bool
    {
        return isset($row['decimals'], $row['code'])
            && is_numeric($row['decimals'])
            && is_string($row['code'])
            && Money::decimals($row['code']) !== (int) $row['decimals'];
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function codeOf(array $row): ?string
    {
        $code = $row['code'] ?? null;
        return is_string($code) && '' !== $code ? $code : null;
    }

    /**
     * The map's currencies, or the platform's fixed currency list when no map is cached.
     *
     * @param array<string,string[]> $map      Currency code => method types, [] when unknown.
     * @param string                 $currency ISO code, any case.
     */
    public static function storeCurrencySupported(array $map, string $currency): bool
    {
        $supported = [] !== $map ? array_keys($map) : Money::knownCurrencies();
        return in_array(strtoupper($currency), $supported, true);
    }

    /**
     * Null when no map is cached ("unknown"), else the currency's types ([] if the map lacks it).
     *
     * @param array<string,string[]> $map      Currency code => method types, [] when unknown.
     * @param string                 $currency ISO code, any case.
     *
     * @return string[]|null
     */
    public static function typesForCurrency(array $map, string $currency): ?array
    {
        if ([] === $map) {
            return null;
        }
        return $map[strtoupper($currency)] ?? [];
    }

    /**
     * The types a session may name for one method: null with no map cached, [$wireType] when the
     * currency lists it, [] when it does not. A wallet has no unknown state: with no map cached
     * its list is empty.
     *
     * @param array<string,string[]> $map      Currency code => method types, [] when unknown.
     * @param string                 $wireType The method's wire type.
     * @param string                 $currency ISO code, any case.
     *
     * @return string[]|null
     */
    public static function allowedTypes(array $map, string $wireType, string $currency): ?array
    {
        $chargeable = self::typesForCurrency($map, $currency);
        if (null === $chargeable) {
            return in_array($wireType, PaymentMethods::WALLETS, true) ? [] : null;
        }
        return in_array($wireType, $chargeable, true) ? [$wireType] : [];
    }

    /**
     * Whether one method is offered for a quote currency: the currency must be one the account
     * (or, with no map cached, the platform's fixed list) supports, and with a map the currency's
     * row must list the method. With no map cached every enabled method stays shown. A wallet is
     * offered only where a cached row lists it.
     *
     * @param array<string,string[]> $map      Currency code => method types, [] when unknown.
     * @param string                 $wireType The method's wire type.
     * @param string                 $currency ISO code, any case.
     */
    public static function offers(array $map, string $wireType, string $currency): bool
    {
        if (!self::storeCurrencySupported($map, $currency)) {
            return false;
        }
        $allowed = self::allowedTypes($map, $wireType, $currency);
        return null === $allowed || [] !== $allowed;
    }
}
