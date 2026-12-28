<?php

declare(strict_types=1);

use App\Classes\Mail\SmtpClient;
use App\Classes\Mail\SmtpException;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;

function check(bool $condition, string $message): void
{
    global $failed;

    if ($condition)
    {
        echo 'ok - ' . $message . PHP_EOL;
        return;
    }

    $failed++;
    fwrite(STDERR, 'FAIL - ' . $message . PHP_EOL);
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bitboard-smtp-' . bin2hex(random_bytes(6));
mkdir($work, 0700);
register_shutdown_function(static function () use ($work): void {
    foreach (glob($work . '/*') ?: [] as $file)
        @unlink($file);

    @rmdir($work);
});

// Self-signed certificate for "localhost", trusted only when passed explicitly.
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
openssl_x509_export($certificate, $certificatePem);
openssl_pkey_export($key, $keyPem);
$pem = $work . '/server.pem';
$ca = $work . '/ca.pem';
file_put_contents($pem, $certificatePem . $keyPem);
file_put_contents($ca, $certificatePem);

/**
 * @return array{reason: string, details: string, log: string}
 */
function deliver(string $mode, string $encryption, array $ssl = [], string $host = 'localhost', string $username = 'user@example.test'): array
{
    global $work, $pem;

    $id = bin2hex(random_bytes(4));
    $portFile = $work . '/' . $id . '.port';
    $log = $work . '/' . $id . '.log';
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/smtp_server.php', $portFile, $log, $mode, $pem],
        [0 => ['pipe', 'r'], 1 => ['file', $work . '/out', 'a'], 2 => ['file', $work . '/out', 'a']],
        $pipes
    );

    for ($i = 0; $i < 100 && !is_file($portFile); $i++)
        usleep(50000);

    $reason = $details = '';

    try
    {
        $client = new SmtpClient($host, (int) file_get_contents($portFile), $encryption, $username, 'Sekret żółty', 'forum.example', $ssl);
        $client->Send(
            'forum@example.test',
            "Zażółć \"gęślą\"\r\nBcc: evil@example.test",
            'member@example.test',
            "Zresetuj hasło\r\nBcc: evil@example.test",
            "Pierwsza linia\n.\nŻółta linia"
        );
    }
    catch (SmtpException $e)
    {
        $reason = $e->Reason();
        $details = $e->getMessage();
    }

    proc_terminate($process);
    proc_close($process);

    return ['reason' => $reason, 'details' => $details, 'log' => (string) @file_get_contents($log)];
}

$trusted = ['cafile' => $ca];
$plainAuth = 'AUTH PLAIN ' . base64_encode("\0user@example.test\0Sekret żółty");

$result = deliver('starttls', 'tls', $trusted);
check($result['reason'] === '', 'starttls: message is delivered ' . $result['details']);
check(str_contains($result['log'], 'S ' . $plainAuth) && !str_contains($result['log'], 'P AUTH'), 'starttls: sign-in happens only after encryption');
check(str_contains($result['log'], 'S MAIL FROM:<forum@example.test>') && str_contains($result['log'], 'S RCPT TO:<member@example.test>'), 'starttls: envelope addresses are sent');

preg_match_all('/^D (.*)$/m', $result['log'], $match);
[$headers, $body] = explode("\n\n", implode("\n", $match[1]), 2) + [1 => ''];
check(base64_decode($body) === "Pierwsza linia\r\n.\r\nŻółta linia", 'message: body survives with a lone dot and Polish characters');
check(preg_match('/^Bcc:/mi', $headers) === 0, 'message: header injection is neutralized');
$decoded = iconv_mime_decode_headers($headers, 0, 'UTF-8');
check(($decoded['Subject'] ?? '') === 'Zresetuj hasło Bcc: evil@example.test', 'message: subject is encoded');
check(($decoded['From'] ?? '') === 'Zażółć "gęślą" Bcc: evil@example.test <forum@example.test>', 'message: sender name is encoded');
check(max(array_map('strlen', explode("\n", $headers))) <= 78, 'message: header lines stay short');
check(str_contains(SmtpClient::BuildMessage('a@example.test', 'My "Forum"', 'b@example.test', 'Hi', ''), 'From: "My \"Forum\"" <a@example.test>'), 'message: plain sender name is quoted');

$result = deliver('ssl', 'ssl', $trusted);
check($result['reason'] === '' && str_contains($result['log'], 'LOGIN Sekret żółty'), 'ssl: message is delivered with AUTH LOGIN ' . $result['details']);

$result = deliver('plain', 'none', [], '127.0.0.1', '');
check($result['reason'] === '' && !str_contains($result['log'], 'AUTH'), 'none: message is delivered without sign-in');

$result = deliver('no-starttls', 'tls', $trusted);
check($result['reason'] === SmtpException::TLS && !str_contains($result['log'], 'AUTH') && !str_contains($result['log'], 'MAIL'), 'starttls: missing STARTTLS never falls back to plain text');

$result = deliver('inject', 'tls', $trusted);
check($result['reason'] === SmtpException::TLS && !str_contains($result['log'], 'AUTH'), 'starttls: data injected before the handshake is refused');

foreach (['starttls' => 'tls', 'ssl' => 'ssl'] as $mode => $encryption)
{
    $result = deliver($mode, $encryption);
    check($result['reason'] === SmtpException::TLS && !str_contains($result['log'], 'AUTH'), $mode . ': untrusted certificate is refused');
    $result = deliver($mode, $encryption, $trusted, '127.0.0.1');
    check($result['reason'] === SmtpException::TLS && !str_contains($result['log'], 'AUTH'), $mode . ': certificate for another host is refused');
}

$result = deliver('bad-auth', 'none');
check($result['reason'] === SmtpException::AUTH && $result['details'] === '535 5.7.8 Bad credentials', 'auth: refused sign-in reports the server answer');
$result = deliver('reject', 'none');
check($result['reason'] === SmtpException::REJECTED && str_contains($result['details'], '550'), 'rejected: refused recipient is reported');
$result = deliver('garbage', 'none');
check($result['reason'] === SmtpException::PROTOCOL, 'protocol: a server that is not SMTP is reported');

try
{
    (new SmtpClient('127.0.0.1', 1, 'none', '', ''))->Send('a@example.test', 'A', 'b@example.test', 'S', 'B');
    check(false, 'connect: closed port is reported');
}
catch (SmtpException $e)
{
    check($e->Reason() === SmtpException::CONNECT, 'connect: closed port is reported');
}

foreach (['smtp.example.com' => true, 'localhost' => true, '192.0.2.1' => true, '::1' => true, 'smtp.example.com:587' => false, 'ssl://smtp.example.com' => false, "a\r\nb" => false, '' => false] as $host => $valid)
    check(SmtpClient::IsValidHost((string) $host) === $valid, 'host: ' . json_encode($host) . ($valid ? ' is valid' : ' is rejected'));

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' SMTP test(s) failed.' . PHP_EOL);
    exit(1);
}

echo 'All SMTP tests passed.' . PHP_EOL;
