<?php

declare(strict_types=1);

namespace Lyn\Mail;

/**
 * Local development mail transport that appends sent emails to a log file (or PHP error_log).
 */
final class LogTransport implements TransportInterface
{
    /**
     * @param bool $summaryOnly Log only the envelope (id, recipients, subject), not the body. Mailer uses this
     *                          when it falls back to the log outside development, so links in the body stay out of it.
     */
    public function __construct(
        private readonly ?string $logFile = null,
        private readonly bool $summaryOnly = false,
    ) {
    }

    public function send(Message $message): string
    {
        $mime = $message->toMime();
        // (the first line is one line: the subject may hold what a visitor typed)
        $entry = '[' . gmdate('c') . '] MAIL ' . $mime['messageId']
            . ' TO=' . implode(',', $message->allRecipients())
            . ' SUBJECT=' . \Lyn\Runtime\ErrorLog::clean($message->subject) . "\n"
            . ($this->summaryOnly
                ? "(not sent: no mailer is configured. Body left out of the log; set APP_ENV=local to log whole messages.)\n---\n"
                : $mime['raw'] . "\n---\n");
        if ($this->logFile !== null && $this->logFile !== '') {
            // Whole messages hold sign-in and reset links: only this user may read the log
            @mkdir(dirname($this->logFile), 0700, true);
            $new = !is_file($this->logFile);
            @file_put_contents($this->logFile, $entry, FILE_APPEND | LOCK_EX);
            if ($new) {
                @chmod($this->logFile, 0600);
            }
        } else {
            error_log($entry);
        }
        return $mime['messageId'];
    }
}
