<?php

declare(strict_types=1);

namespace Lyn\Mail;

use Closure;
use RuntimeException;

/**
 * Zero-dependency pure-PHP SMTP transport supporting TLS (`ssl://`), `STARTTLS`,
 * `AUTH PLAIN` / `AUTH LOGIN`, and RFC 5321 dot-stuffed MIME delivery.
 */
final class SmtpTransport implements TransportInterface
{
    /** @var ?Closure(): resource */
    private ?Closure $streamFactory;

    /**
     * @param string $encryption `'tls'` (STARTTLS on 587), `'ssl'` (implicit TLS on 465), or `'none'` (25/1025 Mailpit)
     * @param ?callable(): resource $streamFactory Optional custom socket factory (for deterministic unit tests)
     */
    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 587,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly string $encryption = 'tls',
        private readonly string $heloHost = 'lyn.local',
        private readonly float $timeout = 10.0,
        ?callable $streamFactory = null,
    ) {
        $this->streamFactory = $streamFactory !== null ? Closure::fromCallable($streamFactory) : null;
    }

    public function send(Message $message): string
    {
        $mime = $message->toMime($this->heloHost);
        $sock = $this->openSocket();

        try {
            $this->expect($sock, [220]);
            $ehlo = $this->command($sock, 'EHLO ' . $this->heloHost, [250]);

            if ($this->encryption === 'tls' && stripos($ehlo, 'STARTTLS') !== false) {
                $this->command($sock, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP STARTTLS negotiation failed');
                }
                $ehlo = $this->command($sock, 'EHLO ' . $this->heloHost, [250]);
            }

            if ($this->username !== null && $this->username !== '') {
                $pass = $this->password ?? '';
                if (stripos($ehlo, 'PLAIN') !== false) {
                    $token = base64_encode("\0{$this->username}\0{$pass}");
                    $this->command($sock, 'AUTH PLAIN ' . $token, [235]);
                } else {
                    $this->command($sock, 'AUTH LOGIN', [334]);
                    $this->command($sock, base64_encode($this->username), [334]);
                    $this->command($sock, base64_encode($pass), [235]);
                }
            }

            $fromEmail = (string) ($message->from['email'] ?? '');
            $this->command($sock, "MAIL FROM:<{$fromEmail}>", [250]);
            foreach ($message->allRecipients() as $rcpt) {
                $this->command($sock, "RCPT TO:<{$rcpt}>", [250, 251]);
            }

            $this->command($sock, 'DATA', [354]);
            // RFC 5321 dot-stuffing: lines starting with '.' get an extra '.'
            $stuffed = preg_replace('/^\./m', '..', str_replace("\r\n", "\n", $mime['raw']));
            $wireData = str_replace("\n", "\r\n", (string) $stuffed);
            if (!str_ends_with($wireData, "\r\n")) {
                $wireData .= "\r\n";
            }
            $this->write($sock, $wireData . ".\r\n");
            $this->expect($sock, [250]);

            $this->write($sock, "QUIT\r\n");
        } finally {
            @fclose($sock);
        }

        return $mime['messageId'];
    }

    /** @return resource */
    private function openSocket()
    {
        if ($this->streamFactory !== null) {
            return ($this->streamFactory)();
        }
        $scheme = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("{$scheme}://{$this->host}:{$this->port}", $errno, $errstr, $this->timeout);
        if (!is_resource($sock)) {
            throw new RuntimeException("SMTP connection to {$this->host}:{$this->port} failed: {$errstr} ({$errno})");
        }
        stream_set_timeout($sock, (int) $this->timeout);
        return $sock;
    }

    /**
     * @param resource $sock
     * @param list<int> $expectedCodes
     */
    private function command($sock, string $cmd, array $expectedCodes): string
    {
        $this->write($sock, $cmd . "\r\n");
        return $this->expect($sock, $expectedCodes);
    }

    /** @param resource $sock */
    private function write($sock, string $data): void
    {
        $written = @fwrite($sock, $data);
        if ($written === false || $written < strlen($data)) {
            throw new RuntimeException('SMTP write failed');
        }
    }

    /**
     * @param resource $sock
     * @param list<int> $expectedCodes
     */
    private function expect($sock, array $expectedCodes): string
    {
        $full = '';
        $code = 0;
        while (true) {
            $line = fgets($sock, 2048);
            if ($line === false) {
                throw new RuntimeException('SMTP server closed connection unexpectedly');
            }
            $full .= $line;
            if (strlen($line) >= 4 && ctype_digit(substr($line, 0, 3))) {
                $code = (int) substr($line, 0, 3);
                if ($line[3] === ' ') {
                    break;
                }
            }
        }
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException("SMTP unexpected response ({$code}): " . trim($full));
        }
        return $full;
    }
}
