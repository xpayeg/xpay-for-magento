<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay\Http;

/**
 * No HTTP response arrived at all: a timeout, a DNS failure, a TLS failure, or a connection
 * reset. A {@see HttpTransportInterface} implementation throws exactly this — never its own
 * framework-specific exception — so the layer above never has to know which HTTP client is
 * underneath it.
 */
class TransportFailure extends \Exception
{
}
