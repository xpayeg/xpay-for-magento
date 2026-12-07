<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * Pure payment-lifecycle rules: whose session an id names, and which events were already applied.
 *
 * No I/O, no lock — the order writer runs these under its own lock and only ever asks "what does
 * this mean".
 */
class Lifecycle
{
    public const CURRENT = 'current';
    public const FOREIGN = 'foreign';

    /**
     * Ownership against the order's own stored session id.
     *
     * An order carries exactly one session (there is no reprice and no supersede), so an id
     * either matches the one this order stored, or it is foreign — existence elsewhere is never
     * ownership.
     *
     * @param string      $sessionId The session id a webhook or browser call named.
     * @param string|null $storedId  The session id this order actually stored, if any.
     */
    public static function ownership(string $sessionId, ?string $storedId): string
    {
        if (null !== $storedId && hash_equals($storedId, $sessionId)) {
            return self::CURRENT;
        }
        return self::FOREIGN;
    }

    /**
     * Append an event id to the processed list, deduping and keeping only the newest entries.
     *
     * @param string[] $processed Event ids already recorded, oldest first.
     * @param string   $eventId   The event id to append.
     * @param int      $cap       How many entries to keep.
     *
     * @return string[]
     */
    public static function rememberEvent(array $processed, string $eventId, int $cap = 20): array
    {
        $deduped = array_values(array_filter($processed, static fn (string $seen): bool => $seen !== $eventId));
        $deduped[] = $eventId;
        return array_slice($deduped, -$cap);
    }

    /**
     * Whether an event id has already been processed.
     *
     * @param string[] $processed Event ids already recorded.
     * @param string   $eventId   The event id to check.
     */
    public static function isReplay(array $processed, string $eventId): bool
    {
        return in_array($eventId, $processed, true);
    }
}
