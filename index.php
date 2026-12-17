<?php

require_once 'auto_loader.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

use App\BitBoard;
use App\Classes\ErrorPage;
use App\Classes\Log;

$handled = false;

set_exception_handler(function (Throwable $exception) use (&$handled): void {
    $handled = true;
    Log::Exception($exception, 'Uncaught application exception');
    ErrorPage::Render();
});

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity))
        return false;

    Log::Warning($message, ['file' => $file, 'line' => $line]);

    return false;
});

register_shutdown_function(function () use (&$handled): void {
    $error = error_get_last();

    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true))
        return;

    Log::Error($error['message'], [
        'file' => $error['file'],
        'line' => $error['line'],
    ]);

    if (!$handled)
        ErrorPage::Render();
});

$bb = new BitBoard();
$bb->Run();

?>
