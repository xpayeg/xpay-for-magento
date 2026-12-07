<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * What the account reply and the stored domain check say about a wallet's website setup, read by
 * every caller through this one class. Pure: no Magento class, no state.
 */
class WalletFacts
{
    /**
     * The wallets an account reply lists, each with whether its website setup is complete. Only a
     * boolean true counts; a reply without the list has no ready wallet.
     *
     * @param array<string,mixed> $account Decoded account reply.
     *
     * @return array<string,bool> Wallet type => website setup complete.
     */
    public static function readyMap(array $account): array
    {
        $wallets = [];
        $rows = $account['wallets'] ?? null;
        if (!is_array($rows)) {
            return $wallets;
        }
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['type']) && is_string($row['type'])) {
                $wallets[$row['type']] = isset($row['websiteReady']) && true === $row['websiteReady'];
            }
        }
        return $wallets;
    }

    /**
     * @param array<string,mixed> $account Decoded account reply.
     */
    public static function dashboardReady(array $account, string $wireType): bool
    {
        return true === (self::readyMap($account)[$wireType] ?? false);
    }

    /**
     * The host of a store address: the domain Apple verifies. No port, no path; empty when the
     * address has no host.
     */
    public static function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? $host : '';
    }

    /**
     * Whether a stored domain check found Apple's file for this host. A check made for another
     * host does not count.
     *
     * @param mixed $check The stored check, as written by the domain check.
     */
    public static function checkFound(mixed $check, string $host): bool
    {
        return is_array($check)
            && !empty($check['found'])
            && isset($check['host'])
            && $host === $check['host'];
    }
}
