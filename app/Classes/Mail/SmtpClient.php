<?php

declare(strict_types=1);

namespace App\Classes\Mail;

/**
 * Minimal SMTP client: STARTTLS or implicit TLS, AUTH PLAIN/LOGIN, one message per connection.
 */
final class SmtpClient
{
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];
    public const DEFAULT_PORT = 587;

    private const CONNECT_TIMEOUT = 10;
    private const TOTAL_TIMEOUT = 30;
    private const MAX_REPLY_LINES = 100;

    private string $host;
    private int $port;
    private string $encryption;
    private string $username;
    private string $password;
    private string $clientName;
    private array $sslOptions;
    private float $deadline = 0.0;

    /** @var resource|null */
    private $stream = null;

    /**
     * @param array<string, mixed> $sslOptions Extra PHP SSL context options, such as a private CA file.
     */
    public function __construct(
        string $host,
        int $port,
        string $encryption,
        string $username,
        #[\SensitiveParameter]
        string $password,
        string $clientName = 'localhost',
        array $sslOptions = []
    )
    {
        $this->host = $host;
        $this->port = $port;
        $this->encryption = $encryption;
        $this->username = $username;
        $this->password = $password;
        $this->clientName = self::ClientName($clientName);
        $this->sslOptions = $sslOptions;
    }

    public static function IsValidHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false)
            return true;

        return strlen($host) <= 253 && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Send one plain-text message. Addresses must already be validated.
     *
     * @throws SmtpException When the server cannot be used or refuses the message.
     */
    public function Send(string $fromEmail, string $fromName, string $to, string $subject, string $body): void
    {
        if (preg_match('/[\x00-\x20\x7F]/', $fromEmail . $to) === 1)
            throw new SmtpException(SmtpException::REJECTED, 'Invalid address');

        $message = self::BuildMessage($fromEmail, $fromName, $to, $subject, $body);
        $this->deadline = microtime(true) + self::TOTAL_TIMEOUT;

        try
        {
            $this->Connect();

            if ($this->encryption === 'ssl')
                $this->EnableTls();

            $this->Expect($this->ReadReply(), [220], SmtpException::PROTOCOL);
            $features = $this->Hello();

            if ($this->encryption === 'tls')
            {
                // Never continue in plain text when the server does not offer STARTTLS.
                if (!array_key_exists('STARTTLS', $features))
                    throw new SmtpException(SmtpException::TLS, 'The server does not offer STARTTLS');

                $this->Command('STARTTLS', [220], SmtpException::TLS);

                // Replies injected before the handshake must not be trusted after it.
                if ((stream_get_meta_data($this->stream)['unread_bytes'] ?? 0) > 0)
                    throw new SmtpException(SmtpException::TLS, 'Unexpected data before the TLS handshake');

                $this->EnableTls();
                $features = $this->Hello();
            }

            if ($this->username !== '')
                $this->Authenticate($features);

            $this->Command('MAIL FROM:<' . $fromEmail . '>', [250], SmtpException::REJECTED);
            $this->Command('RCPT TO:<' . $to . '>', [250, 251], SmtpException::REJECTED);
            $this->Command('DATA', [354], SmtpException::REJECTED);
            $this->Write($message . "\r\n.\r\n");
            $this->Expect($this->ReadReply(), [250], SmtpException::REJECTED);
            @fwrite($this->stream, "QUIT\r\n");
        }
        finally
        {
            if (is_resource($this->stream))
                @fclose($this->stream);

            $this->stream = null;
        }
    }

    public static function BuildMessage(string $fromEmail, string $fromName, string $to, string $subject, string $body): string
    {
        $domain = substr((string) strrchr($fromEmail, '@'), 1);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . self::EncodeName($fromName) . ' <' . $fromEmail . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::EncodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'Auto-Submitted: auto-generated',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        // Base64 keeps lines short and can never contain the "." end-of-message marker.
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body) ?? $body;

        return implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n"));
    }

    private static function EncodeName(string $name): string
    {
        $encoded = self::EncodeHeader($name);

        return $encoded === self::CleanHeader($name) ? '"' . addcslashes($encoded, '"\\') . '"' : $encoded;
    }

    private static function EncodeHeader(string $value): string
    {
        $value = self::CleanHeader($value);

        if (preg_match('/^[\x20-\x7E]*$/', $value) === 1 && !str_contains($value, '=?') && strlen($value) <= 200)
            return $value;

        // Encoded words are limited to 75 characters and must not split a UTF-8 character.
        $words = array_map(
            static fn (string $part): string => '=?UTF-8?B?' . base64_encode($part) . '?=',
            mb_str_split($value, 10, 'UTF-8')
        );

        return implode("\r\n ", $words);
    }

    private static function CleanHeader(string $value): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    }

    private static function ClientName(string $name): string
    {
        $name = trim($name, '[]');

        if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
            return '[' . $name . ']';

        if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
            return '[IPv6:' . $name . ']';

        return self::IsValidHost($name) ? $name : 'localhost';
    }

    private function Connect(): void
    {
        $host = str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
        $context = stream_context_create(['ssl' => $this->sslOptions + [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->host,
            'SNI_enabled' => true,
        ]]);

        $stream = @stream_socket_client(
            'tcp://' . $host . ':' . $this->port,
            $errno,
            $error,
            self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($stream === false)
            throw new SmtpException(SmtpException::CONNECT, (string) $error);

        $this->stream = $stream;
    }

    private function EnableTls(): void
    {
        if (!extension_loaded('openssl'))
            throw new SmtpException(SmtpException::TLS, 'The PHP openssl extension is missing');

        $this->ApplyTimeout();
        error_clear_last();
        $methods = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

        if (@stream_socket_enable_crypto($this->stream, true, $methods) !== true)
        {
            $error = (string) (error_get_last()['message'] ?? '');
            throw new SmtpException(SmtpException::TLS, str_replace('stream_socket_enable_crypto(): ', '', $error));
        }
    }

    /**
     * @return array<string, string> Server features keyed by uppercase name.
     */
    private function Hello(): array
    {
        $reply = $this->Command('EHLO ' . $this->clientName, [250], SmtpException::PROTOCOL);
        $features = [];

        foreach (array_slice($reply['lines'], 1) as $line)
        {
            $parts = explode(' ', strtoupper(trim($line)), 2);
            $features[$parts[0]] = $parts[1] ?? '';
        }

        return $features;
    }

    private function Authenticate(array $features): void
    {
        $methods = explode(' ', $features['AUTH'] ?? '');

        if (in_array('PLAIN', $methods, true))
        {
            $this->Command(
                'AUTH PLAIN ' . base64_encode("\0" . $this->username . "\0" . $this->password),
                [235],
                SmtpException::AUTH
            );
            return;
        }

        if (!in_array('LOGIN', $methods, true))
            throw new SmtpException(SmtpException::AUTH, 'The server does not offer password sign-in');

        $this->Command('AUTH LOGIN', [334], SmtpException::AUTH);
        $this->Command(base64_encode($this->username), [334], SmtpException::AUTH);
        $this->Command(base64_encode($this->password), [235], SmtpException::AUTH);
    }

    /**
     * @param int[] $expected
     * @return array{code: int, lines: string[]}
     */
    private function Command(#[\SensitiveParameter] string $command, array $expected, string $reason): array
    {
        $this->Write($command . "\r\n");
        $reply = $this->ReadReply();
        $this->Expect($reply, $expected, $reason);

        return $reply;
    }

    private function Expect(array $reply, array $expected, string $reason): void
    {
        if (!in_array($reply['code'], $expected, true))
            throw new SmtpException($reason, self::Describe($reply));
    }

    private static function Describe(array $reply): string
    {
        $text = mb_scrub($reply['code'] . ' ' . implode(' ', $reply['lines']), 'UTF-8');

        return mb_substr(self::CleanHeader($text), 0, 300);
    }

    private function Write(#[\SensitiveParameter] string $data): void
    {
        while ($data !== '')
        {
            $this->ApplyTimeout();
            $written = @fwrite($this->stream, $data);

            if ($written === false || $written === 0)
                throw new SmtpException(SmtpException::CONNECT, 'The connection was interrupted');

            $data = substr($data, $written);
        }
    }

    /**
     * @return array{code: int, lines: string[]}
     */
    private function ReadReply(): array
    {
        $lines = [];

        while (count($lines) < self::MAX_REPLY_LINES)
        {
            $this->ApplyTimeout();
            $line = @fgets($this->stream, 2048);

            if ($line === false)
            {
                $timedOut = is_resource($this->stream) && stream_get_meta_data($this->stream)['timed_out'];
                throw new SmtpException(
                    SmtpException::CONNECT,
                    $timedOut ? 'The server did not answer in time' : 'The server closed the connection'
                );
            }

            if (preg_match('/^(\d{3})([ -]?)(.*)$/s', rtrim($line, "\r\n"), $match) !== 1)
                throw new SmtpException(SmtpException::PROTOCOL, 'The server did not answer like an SMTP server');

            $lines[] = $match[3];

            if ($match[2] !== '-')
                return ['code' => (int) $match[1], 'lines' => $lines];
        }

        throw new SmtpException(SmtpException::PROTOCOL, 'The server reply is too long');
    }

    private function ApplyTimeout(): void
    {
        $remaining = (int) ceil($this->deadline - microtime(true));

        if ($remaining <= 0)
            throw new SmtpException(SmtpException::CONNECT, 'The server did not answer in time');

        stream_set_timeout($this->stream, $remaining);
    }
}
