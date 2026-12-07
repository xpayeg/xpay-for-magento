<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * Deterministic idempotency keys for XPay writes.
 *
 * Every key names a logical operation rather than a random value, so a transport retry of the
 * same operation composes the same key and replays instead of re-executing. The platform binds
 * a key to the exact body it first saw, so {@see \XPayEG\Payment\XPay\ApiClient} passes every
 * key built here through {@see bindToBody()} once, when it sends the request.
 */
class IdempotencyKey
{
    private const PREFIX = 'xpayeg';

    /**
     * One key per order and attempt.
     *
     * The attempt is the order's stored counter plus one, so a transport retry of one attempt
     * composes the same key and replays, while a deliberate replacement session gets a new key.
     *
     * @param string $orderId The store's order id.
     * @param int    $attempt The attempt this session create is.
     */
    public static function session(string $orderId, int $attempt): string
    {
        return self::PREFIX . '_' . $orderId . '_a' . $attempt;
    }

    /**
     * The one deliberate re-send of a session attempt with a changed body.
     *
     * A stale customer link dropped: the same key with a different body would be refused as a
     * fingerprint mismatch.
     *
     * @param string $orderId The store's order id.
     * @param int    $attempt The attempt being re-sent.
     */
    public static function sessionRetry(string $orderId, int $attempt): string
    {
        return self::session($orderId, $attempt) . 'r';
    }

    /**
     * The re-send of a session create after a rejected method list: the same key with a changed
     * body would be refused as a fingerprint mismatch.
     *
     * @param string $orderId The store's order id.
     * @param int    $attempt The attempt being re-sent.
     */
    public static function sessionMethodsRetry(string $orderId, int $attempt): string
    {
        return self::session($orderId, $attempt) . 'm';
    }

    /**
     * One key per order, count of refunds recorded, and amount.
     *
     * A retry of the same refund after a lost response names the same recorded count and the
     * same amount, so it replays; a refund that follows one already recorded gets a fresh key
     * because the count moved.
     *
     * @param string $orderId       The store's order id.
     * @param int    $recordedCount Refunds this module has recorded on the order's own ledger.
     * @param int    $amountMinor   Refund amount in minor units.
     */
    public static function refund(string $orderId, int $recordedCount, int $amountMinor): string
    {
        return self::PREFIX . 'ref_' . $orderId . '_n' . $recordedCount . '_' . $amountMinor;
    }

    /**
     * Keyed on the second the create call is made.
     *
     * Every attempt means a fresh endpoint, because the previous one is deleted right after, while
     * a transport retry of the same attempt falls in the same second and replays instead of
     * creating a second endpoint.
     *
     * @param string $opId The second of the create call, as text.
     */
    public static function webhook(string $opId): string
    {
        return self::PREFIX . 'wh_' . $opId;
    }

    /**
     * Suffix a key with a digest of the request body it was minted for.
     *
     * The platform binds a key to the exact request body it first saw and refuses a mismatch:
     * body-binding keeps a transport retry of the same operation replayable while letting a
     * legitimately changed body (a shopper editing an amount) compose a different key. Object
     * keys are sorted recursively before encoding, with no extra whitespace, so the same body
     * hashes the same way no matter what order its caller happened to build it in. The key
     * itself is kept within the platform's 255-character ceiling.
     *
     * @param string              $key  Logical operation key, from one of the builders above.
     * @param array<string,mixed> $body The exact request body this key is bound to.
     */
    public static function bindToBody(string $key, array $body): string
    {
        $canonical = self::canonicalJson(self::sortRecursively($body));
        $digest = substr(hash('md5', $canonical), 0, 12);
        return substr($key, 0, 200) . '_' . $digest;
    }

    /**
     * A value with every array's keys sorted recursively, lists left in their own order.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private static function sortRecursively($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        $sorted = [];
        foreach ($value as $k => $v) {
            $sorted[$k] = self::sortRecursively($v);
        }
        if (!$isList) {
            ksort($sorted);
        }
        return $sorted;
    }

    /**
     * A value encoded as JSON with no extra whitespace, deterministically.
     *
     * @param mixed $value
     */
    private static function canonicalJson($value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return false === $encoded ? '' : $encoded;
    }
}
