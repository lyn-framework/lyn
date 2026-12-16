<?php

declare(strict_types=1);

namespace Lyn\Mail;

use Closure;
use InvalidArgumentException;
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
     * @param string $encryption `'tls'` (STARTTLS on 587; fails if the server doesn't offer it), `'ssl'` (implicit TLS on 465),
     *                           or `'none'` (plaintext, for a local catcher such as Mailpit on 1025)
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
        // An unknown value such as 'starttls' used to fall through to plaintext; fail at configuration instead.
        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            throw new InvalidArgumentException("SMTP encryption must be 'tls', 'ssl' or 'none', got '{$encryption}'");
        }
        $this->streamFactory = $streamFactory !== null ? Closure::fromCallable($streamFactory) : null;
    }

    public function send(Message $message): string
    {
        $mime = $message->toMime($this->heloHost);
        $sock = $this->openSocket();

        try {
            $this->expect($sock, [220]);
            $ehlo = $this->command($sock, 'EHLO ' . $this->heloHost, [250]);
            // With 'ssl' the socket was opened as ssl:// (or handed over by the stream factory), so it is already encrypted.
            $encrypted = $this->encryption === 'ssl';

            if ($this->encryption === 'tls') {
                // A man in the middle can strip STARTTLS from the EHLO reply. Carrying on in plaintext would
                // hand them the password and the message, so 'tls' means TLS or nothing.
                if (!array_key_exists('STARTTLS', self::extensions($ehlo))) {
                    throw new RuntimeException(
                        "SMTP server {$this->host}:{$this->port} does not offer STARTTLS, so the mail was not sent over a plaintext connection. "
                        . "Use encryption: 'ssl' for implicit TLS (port 465), or 'none' only for a local mail catcher such as Mailpit."
                    );
                }
                $this->command($sock, 'STARTTLS', [220]);
                // Bytes already waiting after the 220 reply were sent before encryption began. Reading them later
                // as answers from inside TLS would let a man in the middle inject replies, so stop here.
                if ((int) (stream_get_meta_data($sock)['unread_bytes'] ?? 0) > 0) {
                    throw new RuntimeException('SMTP server sent unexpected data after the STARTTLS reply; refusing to continue');
                }
                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP STARTTLS negotiation failed');
                }
                $encrypted = true;
                $ehlo = $this->command($sock, 'EHLO ' . $this->heloHost, [250]);
            }

            if ($this->username !== null && $this->username !== '') {
                if (!$encrypted && $this->encryption !== 'none') {
                    throw new RuntimeException('SMTP refused to send credentials over an unencrypted connection');
                }
                $pass = $this->password ?? '';
                if (in_array('PLAIN', self::extensions($ehlo)['AUTH'] ?? [], true)) {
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
            $wireData = self::dataSection($mime['raw']);
            $this->write($sock, $wireData . ".\r\n");
            $this->expect($sock, [250]);

            $this->write($sock, "QUIT\r\n");
        } finally {
            @fclose($sock);
        }

        return $mime['messageId'];
    }

    /**
     * Reads the extension keywords from an EHLO reply, upper-cased, each with its parameters
     * (`['STARTTLS' => [], 'AUTH' => ['PLAIN', 'LOGIN']]`). The first line is the server's greeting and is
     * skipped, so a host name like `starttls.example.com` is not taken for the STARTTLS extension.
     *
     * @return array<string, list<string>>
     */
    private static function extensions(string $ehlo): array
    {
        $out = [];
        $lines = preg_split('/\r?\n/', trim($ehlo)) ?: [];
        foreach (array_slice($lines, 1) as $line) {
            // Some older servers write `AUTH=PLAIN LOGIN`; read it the same as `AUTH PLAIN LOGIN`.
            $text = preg_replace('/^AUTH=/', 'AUTH ', strtoupper(trim(substr($line, 4)))) ?? '';
            $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== []) {
                $out[$words[0]] = array_merge($out[$words[0]] ?? [], array_slice($words, 1));
            }
        }
        return $out;
    }

    /**
     * The message as sent after DATA, without the final '.': every line ending made CRLF, then RFC 5321
     * dot-stuffing (a line starting with '.' gets another). Lyn's MIME is all CRLF with encoded bodies, but a bare CR
     * or LF that some server reads as a line end could otherwise hide a '.' line that ends the message early and
     * starts another (SMTP smuggling).
     */
    public static function dataSection(string $raw): string
    {
        $data = (string) preg_replace('/^\./m', '..', (string) preg_replace('/\r\n|\r|\n/', "\n", $raw));
        $data = str_replace("\n", "\r\n", $data);
        return str_ends_with($data, "\r\n") ? $data : $data . "\r\n";
    }

    /**
     * TLS settings for SSL and STARTTLS: the server's certificate is checked against the system's CAs and the host
     * name, whatever php.ini says, so a man in the middle can't present one of its own.
     *
     * @return array<string, mixed>
     */
    public static function tlsOptions(string $host): array
    {
        return [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ];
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
        $sock = @stream_socket_client("{$scheme}://{$this->host}:{$this->port}", $errno, $errstr, $this->timeout,
            STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => self::tlsOptions($this->host)]));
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
