<?php

declare(strict_types=1);

namespace Lyn\Mail;

/**
 * Local development mail transport that appends sent emails to a log file (or PHP error_log).
 */
final class LogTransport implements TransportInterface
{
    public function __construct(
        private readonly ?string $logFile = null,
    ) {
    }

    public function send(Message $message): string
    {
        $mime = $message->toMime();
        $entry = '[' . gmdate('c') . '] MAIL ' . $mime['messageId']
            . ' TO=' . implode(',', $message->allRecipients())
            . ' SUBJECT=' . $message->subject . "\n"
            . $mime['raw'] . "\n---\n";
        if ($this->logFile !== null && $this->logFile !== '') {
            @mkdir(dirname($this->logFile), 0775, true);
            @file_put_contents($this->logFile, $entry, FILE_APPEND | LOCK_EX);
        } else {
            error_log($entry);
        }
        return $mime['messageId'];
    }
}
