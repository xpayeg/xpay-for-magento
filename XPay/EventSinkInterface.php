<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * Where this module's Magento-free services send their diagnostic events. Every call site fires
 * one unconditional event; this interface's implementation is what decides what is kept, at
 * what level, and through what redaction. A core service never decides its own retention, so its
 * emits stay observable in a test without a logger attached.
 */
interface EventSinkInterface
{
    /**
     * Routine tracing. An implementation may choose not to keep this tier at all.
     *
     * @param string               $name    Dot-separated event name.
     * @param array<string,mixed>  $context Structured, high-cardinality detail.
     */
    public function event(string $name, array $context = []): void;

    /**
     * Something failed.
     *
     * @param string               $name    Dot-separated event name.
     * @param array<string,mixed>  $context Structured, high-cardinality detail.
     */
    public function error(string $name, array $context = []): void;

    /**
     * Something failed in a way that costs money or blocks payment.
     *
     * @param string               $name    Dot-separated event name.
     * @param array<string,mixed>  $context Structured, high-cardinality detail.
     */
    public function critical(string $name, array $context = []): void;
}
