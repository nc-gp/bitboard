<?php

namespace App\Forum\Pages;

use Exception;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\AvatarUtils;
use App\Classes\PageBase;
use App\Classes\PasswordUtils;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\SettingsController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\AccountController;
use App\Forum\Widgets\NotifyWidget;

use App\Interfaces\PageInterface;

class SettingsPage extends PageBase implements PageInterface
{
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = 'Account settings';
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (!SessionManager::IsLogged() || !isset($_SESSION['bitboard_user']) || !is_object($_SESSION['bitboard_user']))
            UrlManager::Redirect($this->serverPath . 'login');

        if (!empty($this->forumData->actionParameters[1]))
            UrlManager::Redirect($this->serverPath . 'settings');

        $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

        if ($action === 'delete_account')
        {
            $this->HandleDeleteAccount();
            return;
        }

        if (!isset($_POST['email']))
            return;

        if (!SessionManager::ValidateCsrfToken($_POST['csrf_token'] ?? ''))
            $this->Fail(Translator::Get('auth.invalid_request'));

        $userId = (int) $_SESSION['bitboard_user']->id;
        $email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
        $bio = isset($_POST['bio']) && is_string($_POST['bio']) ? trim($_POST['bio']) : '';
        $signature = isset($_POST['signature']) && is_string($_POST['signature']) ? trim($_POST['signature']) : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $passwordConfirm = isset($_POST['password_confirm']) && is_string($_POST['password_confirm']) ? $_POST['password_confirm'] : '';
        $locale = isset($_POST['locale']) && is_string($_POST['locale']) ? trim($_POST['locale']) : '';
        $timezone = isset($_POST['timezone']) && is_string($_POST['timezone']) ? trim($_POST['timezone']) : '';
        $notifyReplies = isset($_POST['notify_replies']) ? 1 : 0;
        $notifyMentions = isset($_POST['notify_mentions']) ? 1 : 0;
        $notifyReactions = isset($_POST['notify_reactions']) ? 1 : 0;

        if ($locale !== '' && !Translator::Exists($locale))
            $this->Fail(Translator::Get('settings.language_invalid'));

        if ($timezone !== '' && !Timezone::IsValid($timezone))
            $this->Fail(Translator::Get('settings.timezone_invalid'));

        if (!EmailUtils::Validate($email) || mb_strlen($email) > 64)
            $this->Fail(Translator::Get('auth.invalid_email'));

        $avatarName = null;
        $oldAvatar = (string) ($_SESSION['bitboard_user']->avatar ?? 'default.webp');
        $removeAvatar = isset($_POST['remove_avatar']);
        $file = $_FILES['avatar'] ?? null;

        $avatarUploads = (bool) ($this->forumData->avatar_uploads ?? true);
        $avatarMaxSize = max(1, (int) ($this->forumData->avatar_max_size ?? 2048));
        $avatarMaxWidth = max(0, (int) ($this->forumData->avatar_max_width ?? 0));
        $avatarMaxHeight = max(0, (int) ($this->forumData->avatar_max_height ?? 0));
        $avatarFormats = (string) ($this->forumData->avatar_formats ?? '');
        $avatarMimeMap = SettingsController::AvatarMimeMap($avatarFormats);

        if (is_array($file) && isset($file['error']) && $file['error'] !== UPLOAD_ERR_NO_FILE)
        {
            if (!$avatarUploads)
                $this->Fail(Translator::Get('settings.avatar_uploads_disabled'));

            if ($file['error'] !== UPLOAD_ERR_OK)
                $this->Fail(Translator::Get('settings.avatar_upload_failed'));

            if (!isset($file['tmp_name']) || !is_string($file['tmp_name']))
                $this->Fail(Translator::Get('settings.avatar_upload_failed'));

            if (!is_uploaded_file($file['tmp_name']))
                $this->Fail(Translator::Get('settings.avatar_upload_failed'));

            if ((int) $file['size'] <= 0 || (int) $file['size'] > $avatarMaxSize * 1024)
                $this->Fail(Translator::Get('settings.avatar_too_large', ['size' => $this->AvatarSizeLabel($avatarMaxSize)]));

            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);

            if (!is_string($mime) || !isset($avatarMimeMap[$mime]))
                $this->Fail(Translator::Get('settings.avatar_format_invalid', ['formats' => SettingsController::AvatarFormatLabel($avatarFormats)]));

            $imageInfo = @getimagesize($file['tmp_name']);

            if ($imageInfo === false)
                $this->Fail(Translator::Get('settings.avatar_invalid_image'));

            if ($avatarMaxWidth > 0 && $avatarMaxHeight > 0 && ($imageInfo[0] > $avatarMaxWidth || $imageInfo[1] > $avatarMaxHeight))
                $this->Fail(Translator::Get('settings.avatar_dimensions', ['width' => $avatarMaxWidth, 'height' => $avatarMaxHeight]));

            if ($avatarMaxWidth > 0 && $imageInfo[0] > $avatarMaxWidth)
                $this->Fail(Translator::Get('settings.avatar_width', ['width' => $avatarMaxWidth]));

            if ($avatarMaxHeight > 0 && $imageInfo[1] > $avatarMaxHeight)
                $this->Fail(Translator::Get('settings.avatar_height', ['height' => $avatarMaxHeight]));

            $directory = __DIR__ . '/../../../assets/images/avatars';

            if (!is_dir($directory) && !@mkdir($directory, 0775, true))
                $this->Fail(Translator::Get('settings.avatar_store_failed'));

            $avatarName = bin2hex(random_bytes(16)) . '.' . $avatarMimeMap[$mime];

            if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $avatarName))
                $this->Fail(Translator::Get('settings.avatar_store_failed'));
        }
        elseif ($removeAvatar)
        {
            $avatarName = 'default.webp';
        }

        if (mb_strlen($bio) > 1000)
            $this->Fail(Translator::Get('settings.bio_too_long'));

        if (mb_strlen($signature) > 500)
            $this->Fail(Translator::Get('settings.signature_too_long'));

        $existing = $this->database->Query('SELECT id FROM bit_accounts WHERE email = ? AND id <> ? LIMIT 1', $email, $userId)->FetchArray();
        if (!empty($existing))
            $this->Fail(Translator::Get('auth.email_exists_in_use'));

        $oldEmail = (string) ($_SESSION['bitboard_user']->email ?? '');
        $emailChanged = strcasecmp($oldEmail, $email) !== 0;

        if ($password !== '' || $passwordConfirm !== '')
        {
            if ($password !== $passwordConfirm)
                $this->Fail(Translator::Get('auth.password_mismatch'));

            if (!PasswordUtils::IsValid($password))
                $this->Fail(Translator::Get('auth.password_policy'));
        }

        try
        {
            $verificationSql = $emailChanged ? ', email_verified_at = NULL' : '';

            if ($password === '')
            {
                $this->database->Query('UPDATE bit_accounts SET email = ?, bio = ?, signature = ?, locale = ?, timezone = ?, notify_replies = ?, notify_mentions = ?, notify_reactions = ?' . $verificationSql . ' WHERE id = ?',
                    $email, $bio, $signature, $locale, $timezone, $notifyReplies, $notifyMentions, $notifyReactions, $userId);
            }
            else
            {
                $this->database->Query('UPDATE bit_accounts SET email = ?, bio = ?, signature = ?, locale = ?, timezone = ?, notify_replies = ?, notify_mentions = ?, notify_reactions = ?, pass = ?' . $verificationSql . ' WHERE id = ?',
                    $email, $bio, $signature, $locale, $timezone, $notifyReplies, $notifyMentions, $notifyReactions, PasswordUtils::GetHash($password), $userId);
            }

            if ($avatarName !== null)
            {
                $this->database->Query('UPDATE bit_accounts SET avatar = ? WHERE id = ?', $avatarName, $userId);

                if ($oldAvatar !== 'default.webp' && $oldAvatar !== '' && $oldAvatar !== $avatarName)
                {
                    $oldPath = __DIR__ . '/../../../assets/images/avatars/' . basename($oldAvatar);

                    if (is_file($oldPath))
                        @unlink($oldPath);
                }
            }

            $_SESSION['bitboard_user']->Update($this->database);

            if ($emailChanged)
            {
                $account = $this->database->Query('SELECT * FROM bit_accounts WHERE id = ? LIMIT 1', $userId)->FetchArray();
                MailController::InvalidateTokens($this->database, $userId);
                MailController::SendActivation($this->database, $this->forumData, $account);
                SessionManager::Delete();
                SessionManager::Start();
                SessionManager::AddInformation(
                    'login',
                    Translator::Get('auth.email_updated'),
                    true,
                    '53, 255, 53'
                );
                UrlManager::Redirect($this->serverPath . 'login');
            }
        }
        catch (Exception $e)
        {
            error_log('BitBoard account update failed: ' . $e->getMessage());
            $this->Fail(Translator::Get('auth.account_update_failed'));
        }

        SessionManager::AddInformation('account', Translator::Get('auth.account_updated'), true, '53, 255, 53');
        UrlManager::Redirect($this->serverPath . 'settings');
    }

    private function HandleDeleteAccount(): void
    {
        if (!SessionManager::ValidateCsrfToken($_POST['csrf_token'] ?? ''))
            $this->Fail(Translator::Get('auth.invalid_request'));

        $password = isset($_POST['delete_password']) && is_string($_POST['delete_password'])
            ? $_POST['delete_password']
            : '';

        if (!PasswordUtils::Verify($password, (string) ($_SESSION['bitboard_user']->pass ?? '')))
            $this->Fail(Translator::Get('auth.password_incorrect'));

        if (!isset($_POST['confirm_delete']))
            $this->Fail(Translator::Get('auth.confirm_delete'));

        $userId = (int) $_SESSION['bitboard_user']->id;

        if (AccountController::CountWithAdminAccessExcept($this->database, $userId) === 0)
            $this->Fail(Translator::Get('auth.last_admin'));

        try
        {
            $avatar = AccountController::DeleteAndAnonymize($this->database, $userId);

            if ($avatar !== '' && $avatar !== 'default.webp')
            {
                $path = __DIR__ . '/../../../assets/images/avatars/' . basename($avatar);

                if (is_file($path))
                    @unlink($path);
            }

            SessionManager::Delete();
            SessionManager::Start();
            SessionManager::AddInformation(
                'login',
                Translator::Get('auth.account_deleted'),
                true,
                '53, 255, 53'
            );
            UrlManager::Redirect($this->serverPath . 'login');
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard account deletion failed: ' . $e->getMessage());
            $this->Fail(Translator::Get('auth.delete_failed'));
        }
    }

    private function Fail(string $message): void
    {
        SessionManager::AddInformation('account', $message, true);
        UrlManager::Redirect($this->serverPath . 'settings');
    }

    private function CheckError(): void
    {
        if (!isset($_SESSION['bb-info-account']['msg']))
            return;

        $message = $_SESSION['bb-info-account']['msg'];
        $rgb = $_SESSION['bb-info-account']['rgb'] ?? '255, 53, 53';
        $notify = new NotifyWidget($message, $rgb);
        $this->error = $notify->template;
        SessionManager::RemoveInformation('account');
    }

    private function AvatarSizeLabel(int $kilobytes): string
    {
        if ($kilobytes >= 1024 && $kilobytes % 1024 === 0)
            return (string) (int) ($kilobytes / 1024) . ' MB';

        return $kilobytes . ' KB';
    }

    private function BuildAvatarControls(): string
    {
        $uploads = (bool) ($this->forumData->avatar_uploads ?? true);
        $maxSize = max(1, (int) ($this->forumData->avatar_max_size ?? 2048));
        $maxWidth = max(0, (int) ($this->forumData->avatar_max_width ?? 0));
        $maxHeight = max(0, (int) ($this->forumData->avatar_max_height ?? 0));
        $formats = (string) ($this->forumData->avatar_formats ?? '');

        if (!$uploads)
            return (new Template('settings', 'avatar_disabled'))->template;

        $hint = Translator::Get('settings.avatar_formats', [
            'formats' => SettingsController::AvatarFormatLabel($formats),
            'size' => $this->AvatarSizeLabel($maxSize),
        ]);

        if ($maxWidth > 0 && $maxHeight > 0)
            $hint .= Translator::Get('settings.avatar_max_dimensions', ['width' => $maxWidth, 'height' => $maxHeight]);
        elseif ($maxWidth > 0)
            $hint .= Translator::Get('settings.avatar_max_width', ['width' => $maxWidth]);
        elseif ($maxHeight > 0)
            $hint .= Translator::Get('settings.avatar_max_height', ['height' => $maxHeight]);

        $template = new Template('settings', 'avatar_upload');
        $template->AddEscapedEntry('{accept}', implode(',', array_keys(SettingsController::AvatarMimeMap($formats))));
        $template->AddEscapedEntry('{hint}', $hint);
        $template->Replace();

        return $template->template;
    }

    private function BuildAvatarRemove(): string
    {
        $avatar = (string) ($_SESSION['bitboard_user']->avatar ?? 'default.webp');

        if ($avatar === '' || $avatar === 'default.webp')
            return '';

        $template = new Template('settings', 'avatar_remove');
        $template->Replace();

        return $template->template;
    }

    private function BuildLanguageOptions(): string
    {
        $selected = (string) ($_SESSION['bitboard_user']->locale ?? '');
        $siteLocale = Translator::Normalize((string) ($this->forumData->forum_locale ?? 'en'));

        $options = new Template('settings', 'language_option');
        $options->AddEscapedEntry('{value}', '');
        $options->AddEscapedEntry('{label}', Translator::Get('settings.language_site_default', [
            'language' => Translator::Label($siteLocale),
        ]));
        $options->AddEntry('{checked}', $selected === '' ? ' checked' : '');
        $options->Replace();
        $html = $options->template;

        foreach (Translator::AvailableLocales() as $code => $label)
        {
            $option = new Template('settings', 'language_option');
            $option->AddEscapedEntry('{value}', $code);
            $option->AddEscapedEntry('{label}', $label);
            $option->AddEntry('{checked}', $code === $selected ? ' checked' : '');
            $option->Replace();
            $html .= $option->template;
        }

        return $html;
    }

    private function BuildTimezoneOptions(): string
    {
        $selected = (string) ($_SESSION['bitboard_user']->timezone ?? '');
        $siteTimezone = (string) ($this->forumData->forum_timezone ?? 'UTC');

        $option = new Template('settings', 'timezone_option');
        $option->AddEscapedEntry('{value}', '');
        $option->AddEscapedEntry('{label}', Translator::Get('settings.timezone_site_default', [
            'timezone' => $siteTimezone,
        ]));
        $option->AddEntry('{selected}', $selected === '' ? ' selected' : '');
        $option->Replace();
        $html = $option->template;

        foreach (Timezone::Available() as $timezone)
        {
            $option = new Template('settings', 'timezone_option');
            $option->AddEscapedEntry('{value}', $timezone);
            $option->AddEscapedEntry('{label}', $timezone);
            $option->AddEntry('{selected}', $timezone === $selected ? ' selected' : '');
            $option->Replace();
            $html .= $option->template;
        }

        return $html;
    }

    private function CheckedPreference(string $property): string
    {
        return ((int) ($_SESSION['bitboard_user']->{$property} ?? 1)) === 1 ? ' checked' : '';
    }

    public function Do(): void
    {
        $this->CheckError();

        $this->template = new Template('settings', 'settings');
        $this->template->AddEscapedEntry('{username}', $_SESSION['bitboard_user']->username);
        $this->template->AddEscapedEntry('{email}', $_SESSION['bitboard_user']->email);
        $this->template->AddEscapedEntry('{bio}', $_SESSION['bitboard_user']->bio ?? '');
        $this->template->AddEscapedEntry('{signature}', $_SESSION['bitboard_user']->signature ?? '');
        $this->template->AddEntry('{language_options}', $this->BuildLanguageOptions());
        $this->template->AddEntry('{timezone_options}', $this->BuildTimezoneOptions());
        $this->template->AddEntry('{notify_replies_checked}', $this->CheckedPreference('notify_replies'));
        $this->template->AddEntry('{notify_mentions_checked}', $this->CheckedPreference('notify_mentions'));
        $this->template->AddEntry('{notify_reactions_checked}', $this->CheckedPreference('notify_reactions'));
        $this->template->AddEntry('{avatar}', AvatarUtils::GetPath((string) ($_SESSION['bitboard_user']->avatar ?? 'default.webp')));
        $this->template->AddEntry('{avatar_upload_controls}', $this->BuildAvatarControls());
        $this->template->AddEntry('{avatar_remove}', $this->BuildAvatarRemove());
        $this->template->AddEntry('{error}', $this->error);

        parent::RenderPage('settings');
    }
}

?>
