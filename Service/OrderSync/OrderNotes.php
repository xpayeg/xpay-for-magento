<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\OrderSync;

/**
 * Builds the merchant-facing sentences {@see Transitions} attaches to an order's status
 * history. Pure string building: no order, no payment, no side effect, so a transition can be
 * pinned by asserting on the returned text alone.
 */
class OrderNotes
{
    /**
     * The history line for a deferred payment reference (a Fawry code) that was issued: no money
     * has moved yet and the order must not ship.
     */
    public static function awaitingPayment(): string
    {
        return (string) __(
            'XPay: the shopper completed checkout with a payment reference to pay later, for example '
            . 'a Fawry code. No money has been received yet. XPay confirms automatically when the '
            . 'reference is paid or fails, and this order will update on its own. Do not ship before '
            . 'that confirmation.'
        );
    }

    /**
     * Both figures of an amount mismatch, already formatted in their own currencies, so a
     * merchant can resolve it without opening a log.
     */
    public static function mismatch(string $charged, string $orderTotal): string
    {
        return (string) __(
            'XPay charged %1 but this order totals %2. Review the payment in your XPay dashboard, '
            . 'adjust the order if needed, then complete or refund it manually.',
            $charged,
            $orderTotal
        );
    }

    /**
     * What the merchant reads on an order that was paid after it was cancelled. The order stays
     * cancelled, so the second sentence tells the merchant where the refund is made.
     *
     * @param string|null $charged The amount XPay took, formatted, or null when the session
     *                             states none.
     */
    public static function paidAfterCancel(?string $charged): string
    {
        $sentence = null === $charged
            ? (string) __('XPay took a payment for this order after it had already been cancelled.')
            : (string) __('XPay took %1 for this order after it had already been cancelled.', $charged);

        return $sentence . ' ' . (string) __(
            'The order stays cancelled so nothing ships. Refund the payment from your XPay dashboard.'
        );
    }

    /**
     * The history line that says a payment was confirmed, where the confirmation came from and
     * which payment intent it was; a dash when there is no intent.
     */
    public static function confirmed(string $via, ?string $intentId): string
    {
        if (Transitions::VIA_WEBHOOK === $via) {
            $label = __('webhook');
        } elseif (Transitions::VIA_SESSION_CHECK === $via) {
            $label = __('payment session check');
        } else {
            $label = __('thank-you page check');
        }
        return (string) __(
            'XPay payment confirmed via %1. Payment intent: %2',
            (string) $label,
            null !== $intentId && '' !== $intentId ? $intentId : '—'
        );
    }

    /**
     * The history line for a deferred reference that died unpaid, with the processor's reason
     * when the payment intent carries one.
     *
     * @param array<string,mixed> $paymentIntent
     */
    public static function asyncFailed(array $paymentIntent): string
    {
        $error = self::lastPaymentError($paymentIntent);
        $message = self::errorField($error, 'merchantMessage');
        $message = '' !== $message ? $message : self::errorField($error, 'message');

        $note = (string) __(
            'XPay: the payment reference for this order was not paid. No money was received. '
            . 'The order has been cancelled.'
        );
        if ('' !== $message) {
            $note .= ' ' . (string) __('Reason: %1', rtrim($message, '.') . '.');
        }
        return $note;
    }

    /**
     * The history line for a checkout session that expired without payment, followed by the
     * decline summary when the session's payment intent carries one.
     *
     * @param array<string,mixed> $session
     */
    public static function expired(array $session): string
    {
        return trim(
            (string) __('XPay checkout session expired without payment. The order has been cancelled.')
            . ' ' . self::declineSummary($session)
        );
    }

    /**
     * The history line for one declined attempt.
     *
     * @param array<string,mixed> $paymentIntent
     */
    public static function declined(array $paymentIntent): string
    {
        $error = self::lastPaymentError($paymentIntent);
        $code = self::errorField($error, 'declineCode');
        $code = '' !== $code ? $code : self::errorField($error, 'code');
        $message = self::errorField($error, 'merchantMessage');
        $message = '' !== $message ? $message : self::errorField($error, 'message');

        return (string) __(
            'XPay payment attempt declined [%1]: %2 The shopper can retry; the order is unchanged.',
            '' !== $code ? $code : 'unknown',
            '' !== $message ? rtrim($message, '.') . '.' : '—'
        );
    }

    /**
     * The decline code a payment intent carries, from whichever field name the payload used
     * first; '' when it carries none.
     *
     * @param array<string,mixed> $paymentIntent
     */
    public static function declineCode(array $paymentIntent): string
    {
        $error = self::lastPaymentError($paymentIntent);
        $code = self::errorField($error, 'declineCode');
        return '' !== $code ? $code : self::errorField($error, 'code');
    }

    /**
     * The post-mortem on an abandoned checkout: how many attempts failed, and the last decline,
     * when the expired session's own payload carries that history; '' when it never carried one
     * (the shopper walked away before submitting).
     *
     * @param array<string,mixed> $session
     */
    private static function declineSummary(array $session): string
    {
        if (!isset($session['paymentIntent']) || !is_array($session['paymentIntent'])) {
            return '';
        }
        $intent = $session['paymentIntent'];

        $failed = 0;
        if (isset($intent['charges']) && is_array($intent['charges'])) {
            foreach ($intent['charges'] as $charge) {
                if (is_array($charge) && isset($charge['status']) && 'FAILED' === $charge['status']) {
                    ++$failed;
                }
            }
        }
        if (0 === $failed) {
            return '';
        }

        $summary = 1 === $failed
            ? (string) __('The shopper made %1 payment attempt that was declined.', $failed)
            : (string) __('The shopper made %1 payment attempts that were declined.', $failed);

        $error = self::lastPaymentError($intent);
        $code = self::errorField($error, 'declineCode');
        $code = '' !== $code ? $code : self::errorField($error, 'code');
        if ('' !== $code) {
            $message = self::errorField($error, 'merchantMessage');
            $message = '' !== $message ? $message : self::errorField($error, 'message');
            $summary .= ' ' . (string) __('Last decline: %1 (%2)', $code, '' !== $message ? $message : '—');
        }
        return $summary;
    }

    /**
     * @param array<string,mixed> $paymentIntent
     *
     * @return array<string,mixed>
     */
    private static function lastPaymentError(array $paymentIntent): array
    {
        return isset($paymentIntent['lastPaymentError']) && is_array($paymentIntent['lastPaymentError'])
            ? $paymentIntent['lastPaymentError']
            : [];
    }

    /**
     * @param array<string,mixed> $error
     */
    private static function errorField(array $error, string $key): string
    {
        return isset($error[$key]) && is_string($error[$key]) ? trim($error[$key]) : '';
    }
}
