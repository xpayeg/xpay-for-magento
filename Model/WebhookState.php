<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Framework\Phrase;
use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * The webhook health record the connection panel reads: when monitoring began, the last
 * delivery that applied, the last one that was refused and why. Kept in Magento's own flag
 * storage through {@see Flags}, one record for the whole installation -- this module keeps one
 * credential set connected at a time, so there is only ever one endpoint's history to show.
 *
 * Two timestamps and a reason code answer every question the panel asks, and their order is the
 * verdict: the most recent event succeeded (healthy), nothing yet (waiting since monitoring
 * began), a failure after an earlier success (something broke), or a failure with no success
 * ever (it never worked).
 */
class WebhookState
{
    /** The most recent delivery succeeded. */
    public const HEALTHY = 1;

    /** No delivery has been received since monitoring began. */
    public const WAITING = 2;

    /** A delivery failed after an earlier one had succeeded. */
    public const BROKEN = 3;

    /** A delivery failed and none has ever succeeded. */
    public const NEVER_WORKED = 4;

    private Flags $flags;

    public function __construct(Flags $flags)
    {
        $this->flags = $flags;
    }

    /**
     * When monitoring began, stamped on first read so "no events since" always has a date.
     */
    public function monitoringBeganAt(): int
    {
        $began = $this->timestamp(Flags::WEBHOOK_MONITORING_BEGAN_AT);
        if (0 === $began) {
            $began = time();
            $this->flags->set(Flags::WEBHOOK_MONITORING_BEGAN_AT, $began);
        }
        return $began;
    }

    /**
     * A verified, well-formed delivery was applied (or deliberately ignored).
     */
    public function recordSuccess(): void
    {
        $this->monitoringBeganAt();
        $this->flags->set(Flags::WEBHOOK_LAST_SUCCESS_AT, time());
    }

    /**
     * A delivery was refused or could not be applied.
     *
     * @param string $code One of {@see ErrorCodes}'s webhook codes.
     */
    public function recordFailure(string $code): void
    {
        $this->monitoringBeganAt();
        $this->flags->set(Flags::WEBHOOK_LAST_FAILURE_AT, time());
        $this->flags->set(Flags::WEBHOOK_LAST_FAILURE_CODE, $code);
    }

    public function lastSuccessAt(): int
    {
        return $this->timestamp(Flags::WEBHOOK_LAST_SUCCESS_AT);
    }

    public function lastFailureAt(): int
    {
        return $this->timestamp(Flags::WEBHOOK_LAST_FAILURE_AT);
    }

    public function lastFailureCode(): string
    {
        $value = $this->flags->get(Flags::WEBHOOK_LAST_FAILURE_CODE);
        return is_string($value) ? $value : '';
    }

    /**
     * Forgets the whole record. Called when the endpoint is created or decommissioned: the
     * record must describe the CURRENT endpoint, and a failure that belonged to the old secret
     * would paint the new one red.
     */
    public function clearState(): void
    {
        $this->flags->clear(Flags::WEBHOOK_MONITORING_BEGAN_AT);
        $this->flags->clear(Flags::WEBHOOK_LAST_SUCCESS_AT);
        $this->flags->clear(Flags::WEBHOOK_LAST_FAILURE_AT);
        $this->flags->clear(Flags::WEBHOOK_LAST_FAILURE_CODE);
    }

    /**
     * The four verdicts, by timestamp order.
     */
    public function statusCode(): int
    {
        $success = $this->lastSuccessAt();
        $failure = $this->lastFailureAt();

        if ($success > $failure) {
            return self::HEALTHY;
        }
        if (0 === $success && 0 === $failure) {
            return self::WAITING;
        }
        return $success > 0 ? self::BROKEN : self::NEVER_WORKED;
    }

    /**
     * One merchant-readable sentence for the health row. The waiting verdict stamps the moment
     * monitoring began as it is shown, so a failure that follows reports the date the merchant
     * first saw this line and not the date of the failure itself.
     */
    public function statusMessage(): Phrase
    {
        switch ($this->statusCode()) {
            case self::HEALTHY:
                return __(
                    'The most recent event, received %1, was processed successfully.',
                    $this->formatTimestamp($this->lastSuccessAt())
                );
            case self::WAITING:
                $this->monitoringBeganAt();
                return __('No webhook events received yet.');
            case self::BROKEN:
                return __(
                    'The most recent event, received %1, could not be processed. %2 '
                    . 'The last event to process successfully arrived %3.',
                    $this->formatTimestamp($this->lastFailureAt()),
                    (string) $this->reasonSentence($this->lastFailureCode()),
                    $this->formatTimestamp($this->lastSuccessAt())
                );
            default:
                return __(
                    'The most recent event, received %1, could not be processed. %2 '
                    . 'No event has processed successfully since monitoring began at %3.',
                    $this->formatTimestamp($this->lastFailureAt()),
                    (string) $this->reasonSentence($this->lastFailureCode()),
                    $this->formatTimestamp($this->monitoringBeganAt())
                );
        }
    }

    /**
     * One sentence a merchant can act on, per rejection code.
     */
    public function reasonSentence(string $code): Phrase
    {
        switch ($code) {
            case ErrorCodes::WEBHOOK_NOT_CONFIGURED:
                return __('No signing secret is saved, so deliveries cannot be verified.');
            case ErrorCodes::WEBHOOK_SIGNATURE_INVALID:
                return __(
                    'The signature did not match. The signing secret saved here is probably not '
                    . 'the one XPay is signing with.'
                );
            case ErrorCodes::WEBHOOK_SIGNATURE_MISSING:
                return __(
                    'Deliveries are arriving without a signature header. Check that the endpoint '
                    . 'URL in your XPay dashboard points at this store.'
                );
            case ErrorCodes::WEBHOOK_TIMESTAMP_TOLERANCE:
                return __('The delivery was too old to accept. Check that this server\'s clock is correct.');
            case ErrorCodes::WEBHOOK_PAYLOAD_MALFORMED:
                return __('The delivery was not in the shape this module expects.');
            default:
                return __('The delivery was verified but could not be applied to an order. The log has the detail.');
        }
    }

    private function timestamp(string $fact): int
    {
        $value = $this->flags->get($fact);
        return is_numeric($value) ? (int) $value : 0;
    }

    private function formatTimestamp(int $timestamp): string
    {
        if (0 === $timestamp) {
            return '-';
        }
        return gmdate('Y-m-d H:i:s', $timestamp) . ' UTC';
    }
}
