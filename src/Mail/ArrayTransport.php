<?php

declare(strict_types=1);

namespace Lyn\Mail;

/**
 * In-memory mail transport for automated tests (`Mailer::fake()`).
 */
final class ArrayTransport implements TransportInterface
{
    /** @var list<Message> */
    public array $messages = [];

    public function send(Message $message): string
    {
        $mime = $message->toMime();
        $this->messages[] = $message;
        return $mime['messageId'];
    }
}
