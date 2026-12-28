<?php

declare(strict_types=1);

/**
 * Scripted SMTP server for tests. Usage: smtp_server.php <port-file> <log-file> <mode> [pem-file]
 *
 * Modes: plain, starttls, ssl, no-starttls, inject, bad-auth, reject, garbage
 */
[, $portFile, $logFile, $mode] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $argv[4] ?? '']]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false)
    exit(1);

$name = (string) stream_socket_get_name($server, false);
file_put_contents($portFile . '.tmp', substr($name, strrpos($name, ':') + 1));
rename($portFile . '.tmp', $portFile);
$log = static fn (string $line) => file_put_contents($logFile, $line . "\n", FILE_APPEND);

// Exit on its own if the test run is interrupted.
while (($client = @stream_socket_accept($server, 60)) !== false)
{
    stream_set_timeout($client, 10);
    $secure = false;
    $reply = static fn (string $text) => @fwrite($client, $text . "\r\n");

    if ($mode === 'ssl' && !($secure = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true))
    {
        fclose($client);
        continue;
    }

    $reply($mode === 'garbage' ? 'HTTP/1.1 400 Bad Request' : '220 test ESMTP');

    while (($line = @fgets($client)) !== false)
    {
        $line = rtrim($line, "\r\n");
        $log(($secure ? 'S ' : 'P ') . $line);
        $verb = strtoupper(explode(' ', $line)[0]);

        if ($verb === 'EHLO')
        {
            $offerTls = in_array($mode, ['starttls', 'inject'], true) && !$secure;
            $reply("250-test\r\n" . ($offerTls ? "250-STARTTLS\r\n" : '') . '250 AUTH ' . ($mode === 'ssl' ? 'LOGIN' : 'PLAIN LOGIN'));
        }
        elseif ($verb === 'STARTTLS')
        {
            $reply('220 go' . ($mode === 'inject' ? "\r\n250 injected" : ''));
            $secure = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;

            if (!$secure)
                break;
        }
        elseif ($verb === 'AUTH' && $mode === 'bad-auth')
            $reply('535 5.7.8 Bad credentials');
        elseif ($line === 'AUTH LOGIN')
        {
            foreach (['VXNlcm5hbWU6', 'UGFzc3dvcmQ6'] as $prompt)
            {
                $reply('334 ' . $prompt);
                $log('LOGIN ' . base64_decode(rtrim((string) fgets($client))));
            }

            $reply('235 ok');
        }
        elseif ($verb === 'AUTH')
            $reply('235 ok');
        elseif ($verb === 'RCPT' && $mode === 'reject')
            $reply('550 5.1.1 No such mailbox');
        elseif ($verb === 'DATA')
        {
            $reply('354 send');

            while (($data = fgets($client)) !== false && $data !== ".\r\n")
                $log('D ' . rtrim($data, "\r\n"));

            $reply('250 queued');
        }
        elseif ($verb === 'QUIT')
            break;
        else
            $reply('250 ok');
    }

    fclose($client);
}
