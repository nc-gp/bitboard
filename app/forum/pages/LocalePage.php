<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Interfaces\PageInterface;

/**
 * Stores the visitor's locale in a long-lived cookie and, for signed-in
 * members, in their account so the choice follows them across devices.
 */
class LocalePage extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);

        $parameters = $data->actionParameters ?? [];
        $locale = isset($parameters[1]) && is_string($parameters[1]) ? trim($parameters[1]) : '';

        if (!Translator::Exists($locale))
        {
            UrlManager::Redirect($this->serverPath);
        }

        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        setcookie(Translator::COOKIE, $locale, [
            'expires' => time() + 31536000,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        if (SessionManager::IsLogged() && isset($_SESSION['bitboard_user']) && is_object($_SESSION['bitboard_user']))
        {
            $this->database->Query(
                'UPDATE bit_accounts SET locale = ? WHERE id = ?',
                $locale,
                (int) $_SESSION['bitboard_user']->id
            );

            $_SESSION['bitboard_user']->locale = $locale;
        }

        Translator::Init($locale, 'en');
        UrlManager::Redirect($this->ReturnUrl());
    }

    /**
     * Return to the same-origin page the visitor came from.
     */
    private function ReturnUrl(): string
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';

        if (is_string($referer) && $referer !== '' && str_starts_with($referer, $this->serverPath))
            return $referer;

        return $this->serverPath;
    }

    public function Do(): void
    {
        // Locale changes redirect during construction.
    }
}

?>
