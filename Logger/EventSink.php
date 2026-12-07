<?php

declare(strict_types=1);

namespace XPayEG\Payment\Logger;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Redactor;

/**
 * Where every Magento-free service's diagnostic events land: a Monolog logger writing to the
 * module's own log file, through the core redactor at the one choke point, before anything
 * reaches disk. `error` is always written; `info` only when the merchant turned Diagnostic
 * logging on, so a store that never touched that setting still has a record when something
 * fails. No call site writes `critical`. The three level methods are public and the class is not
 * final, so a plugin on them sees every call, including the routine ones made while Diagnostic
 * logging is off: that is how a developer taps the module's events. One request id, minted once,
 * is stamped on every record this instance writes -- Magento shares one instance of this class
 * for the whole request, so that is also the lifetime of the id.
 */
class EventSink implements EventSinkInterface
{
    private LoggerInterface $logger;

    private Config $config;

    private ?string $requestId = null;

    public function __construct(LoggerInterface $logger, Config $config)
    {
        $this->logger = $logger;
        $this->config = $config;
    }

    public function event(string $name, array $context = []): void
    {
        if (!$this->config->diagnosticsEnabled()) {
            return;
        }
        $this->write(LogLevel::INFO, $name, $context);
    }

    public function error(string $name, array $context = []): void
    {
        $this->write(LogLevel::ERROR, $name, $context);
    }

    public function critical(string $name, array $context = []): void
    {
        $this->write(LogLevel::CRITICAL, $name, $context);
    }

    /**
     * @param array<string,mixed> $context
     */
    private function write(string $level, string $name, array $context): void
    {
        $redacted = Redactor::redact($context);
        $redacted = is_array($redacted) ? $redacted : [];
        $redacted['request_id'] = $this->requestId();

        $this->logger->log($level, $name, $redacted);
    }

    private function requestId(): string
    {
        if (null === $this->requestId) {
            $this->requestId = bin2hex(random_bytes(6));
        }
        return $this->requestId;
    }
}
