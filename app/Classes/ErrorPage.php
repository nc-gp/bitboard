<?php

declare(strict_types=1);

namespace App\Classes;

use Throwable;

/**
 * Last-resort 500 page that does not require a database connection.
 */
class ErrorPage
{
    public static function Render(): void
    {
        if (!headers_sent())
        {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }

        try
        {
            $template = new Template('./themes/default/templates/500/', 'fatal', true);
            $template->Render(true);
        }
        catch (Throwable $e)
        {
            echo 'Internal Server Error';
        }
    }
}

?>
