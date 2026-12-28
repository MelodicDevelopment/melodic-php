<?php

declare(strict_types=1);

namespace Melodic\Log;

/**
 * Writes to PHP's own error log (error_log()). The ExceptionHandler uses it
 * when no LoggerInterface is bound, so server errors are never lost silently.
 * Bind a NullLogger to turn that off.
 */
class ErrorLogLogger extends FileLogger
{
    public function __construct(LogLevel $minLevel = LogLevel::ERROR)
    {
        parent::__construct('', $minLevel);
    }

    protected function write(string $entry): void
    {
        error_log(rtrim($entry));
    }
}
