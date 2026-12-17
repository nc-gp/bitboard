<?php

namespace Api\Classes;

class ApiResponse
{
    public static function Generate($code, array $data): void
    {
        http_response_code($code);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        echo json_encode(array(
            'code' => $code,
            'data' => $data
        ));
        die();
    }
}

?>