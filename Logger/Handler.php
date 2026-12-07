<?php

declare(strict_types=1);

namespace XPayEG\Payment\Logger;

use Monolog\Handler\RotatingFileHandler;

/**
 * Streams every record {@see EventSink} decided to keep to the module's own log, one dated file a
 * day (`var/log/xpayeg-YYYY-MM-DD.log`), separate from Magento's system log so a merchant's support
 * ticket never has to be untangled from everything else Magento writes. Only the newest 30 files
 * are kept. Which records reach this handler, and the redaction, are decided upstream in EventSink.
 */
class Handler extends RotatingFileHandler
{
    public const RETAINED_FILES = 30;

    /**
     * @param string|null $filename Where the family of files lives; only a test passes one.
     */
    public function __construct(?string $filename = null)
    {
        parent::__construct($filename ?? BP . '/var/log/xpayeg.log', self::RETAINED_FILES);
    }
}
