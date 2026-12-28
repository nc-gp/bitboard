<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Exception;

use App\Classes\LinkPolicy;
use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\AvatarUtils;
use App\Classes\Mods\ModManager;
use App\Classes\PageBase;
use App\Classes\PasswordUtils;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\LoginProviders;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\SettingsController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\TwoFactorController;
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
        if (!SessionManager::IsLogged() || SessionManager::User() === null)
        {
            if (Request::IsAjax())
                Response::Json([
                    'ok' => false,
                    'message' => Translator::Get('auth.session_expired'),
                    'redirect' => $this->serverPath . 'login',
                ], 401);

            UrlManager::Redirect($this->serverPath . 'login');
        }

        if (!empty($this->forumData->actionParameters[1]))
            UrlManager::Redirect($this->serverPath . 'settings');

        $action = Request::Post('action');

        if ($action === 'delete_account')
        {
            $this->HandleDeleteAccount();
            return;
        }

        if (!Request::HasPost('email'))
            return;

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Fail(Translator::Get('auth.invalid_request'), 403);

        $userId = SessionManager::UserId();
        $email = Request::Post('email');
        $bio = Request::Post('bio');
        $signature = Request::Post('signature');
        $password = Request::RawPost('password');
        $passwordConfirm = Request::RawPost('password_confirm');
        $currentPassword = Request::RawPost('current_password');
        $locale = Request::Post('locale');
        $timezone = Request::Post('timezone');
        $notifyReplies = Request::HasPost('notify_replies') ? 1 : 0;
        $notifyMentions = Request::HasPost('notify_mentions') ? 1 : 0;
        $notifyReactions = Request::HasPost('notify_reactions') ? 1 : 0;

        if ($locale !== '' && !Translator::Exists($locale))
            $this->Fail(Translator::Get('settings.language_invalid'));

        if ($timezone !== '' && !Timezone::IsValid($timezone))
            $this->Fail(Translator::Get('settings.timezone_invalid'));

        if (!EmailUtils::Validate($email) || mb_strlen($email) > 64)
            $this->Fail(Translator::Get('auth.invalid_email'));

        $existing = $this->database->Query('SELECT id FROM bit_accounts WHERE email = ? AND id <> ? LIMIT 1', $email, $userId)->FetchArray();
        if (!empty($existing))
            $this->Fail(Translator::Get('auth.email_exists_in_use'));

        $oldEmail = (string) (SessionManager::UserValue('email', '') ?? '');
        $emailChanged = strcasecmp($oldEmail, $email) !== 0;

        if ($emailChanged)
        {
            $blocked = AddressBanController::EmailBlock($this->database, $email);

            if ($blocked !== null)
                $this->Fail($blocked);
        }

        if (!LinkPolicy::IsAllowed())
        {
            foreach (['bio' => $bio, 'signature' => $signature] as $field => $text)
            {
                $known = LinkPolicy::InText((string) (SessionManager::UserValue($field, '') ?? ''));

                if (array_diff(LinkPolicy::InText($text), $known) !== [])
                    $this->Fail(Translator::Get('settings.links_denied'));
            }
        }

        if ($password !== '' || $passwordConfirm !== '')
        {
            if ($password !== $passwordConfirm)
                $this->Fail(Translator::Get('auth.password_mismatch'));

            if (!PasswordUtils::IsValid($password))
                $this->Fail(Translator::Get('auth.password_policy'));
        }

        if ($emailChanged || $password !== '')
        {
            if ($currentPassword === '')
                $this->Fail(Translator::Get('settings.current_password_required'));

            if (!PasswordUtils::Verify($currentPassword, (string) SessionManager::UserValue('pass', '')))
                $this->Fail(Translator::Get('auth.password_incorrect'));
        }

        $avatarName = null;
        $oldAvatar = (string) (SessionManager::UserValue('avatar') ?? 'default.webp');
        $removeAvatar = Request::HasPost('remove_avatar');
        $file = Request::File('avatar');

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

        $oldLocale = (string) (SessionManager::UserValue('locale', '') ?? '');
        $localeChanged = $locale !== $oldLocale;

        try
        {
            $reactivate = $emailChanged && ($this->forumData->registration_email_activation ?? true);
            $verificationSql = $reactivate ? ', email_verified_at = NULL' : '';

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

            if ($password !== '' || $emailChanged)
                MailController::InvalidateTokens($this->database, $userId);

            SessionManager::User()?->Update($this->database, $password !== '');

            if ($reactivate)
            {
                $account = $this->database->Query('SELECT * FROM bit_accounts WHERE id = ? LIMIT 1', $userId)->FetchArray();
                MailController::SendActivation($this->database, $this->forumData, $account);
                SessionManager::Delete();
                SessionManager::Start();
                SessionManager::AddInformation(
                    'login',
                    Translator::Get('auth.email_updated'),
                    true,
                    '53, 255, 53'
                );

                if (Request::IsAjax())
                    Response::Json([
                        'ok' => true,
                        'message' => Translator::Get('auth.email_updated'),
                        'redirect' => $this->serverPath . 'login',
                    ]);

                UrlManager::Redirect($this->serverPath . 'login');
            }
        }
        catch (Exception $e)
        {
            error_log('BitBoard account update failed: ' . $e->getMessage());
            $this->Fail(Translator::Get('auth.account_update_failed'));
        }

        // Returning to automatic also drops the language switcher choice.
        if ($localeChanged && $locale === '')
        {
            setcookie(Translator::COOKIE, '', [
                'expires' => time() - 3600,
                'path' => '/',
                'domain' => '',
                'secure' => Request::IsSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        $newAvatar = $avatarName !== null ? $avatarName : $oldAvatar;
        $messageLocale = Translator::Resolve(
            $locale,
            '',
            Request::Header('Accept-Language'),
            (string) ($this->forumData->forum_locale ?? 'en')
        );
        $successMessage = $localeChanged
            ? Translator::GetFor($messageLocale, 'auth.account_updated')
            : Translator::Get('auth.account_updated');

        if (Request::IsAjax())
        {
            if ($localeChanged)
                SessionManager::AddInformation('account', $successMessage, true, '53, 255, 53');

            Response::Json([
                'ok' => true,
                'message' => $successMessage,
                'avatar_url' => AvatarUtils::GetPath($newAvatar),
                'avatar_changed' => $avatarName !== null,
                'avatar_custom' => $newAvatar !== '' && $newAvatar !== 'default.webp',
                'reload' => $localeChanged,
            ]);
        }

        SessionManager::AddInformation('account', $successMessage, true, '53, 255, 53');
        UrlManager::Redirect($this->serverPath . 'settings');
    }

    private function HandleDeleteAccount(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Fail(Translator::Get('auth.invalid_request'), 403);

        $password = Request::RawPost('delete_password');

        if (!PasswordUtils::Verify($password, (string) SessionManager::UserValue('pass', '')))
            $this->Fail(Translator::Get('auth.password_incorrect'));

        if (!Request::HasPost('confirm_delete'))
            $this->Fail(Translator::Get('auth.confirm_delete'));

        $userId = SessionManager::UserId();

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

            ModManager::Dispatch('user.deleted', [
                'user_id' => $userId,
                'username' => (string) SessionManager::UserValue('username', ''),
            ]);

            SessionManager::Delete();
            SessionManager::Start();
            SessionManager::AddInformation(
                'login',
                Translator::Get('auth.account_deleted'),
                true,
                '53, 255, 53'
            );

            if (Request::IsAjax())
                Response::Json([
                    'ok' => true,
                    'message' => Translator::Get('auth.account_deleted'),
                    'redirect' => $this->serverPath . 'login',
                ]);

            UrlManager::Redirect($this->serverPath . 'login');
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard account deletion failed: ' . $e->getMessage());
            $this->Fail(Translator::Get('auth.delete_failed'));
        }
    }

    private function Fail(string $message, int $status = 422): void
    {
        if (Request::IsAjax())
            Response::Json(['ok' => false, 'message' => $message], $status);

        SessionManager::AddInformation('account', $message, true);
        UrlManager::Redirect($this->serverPath . 'settings');
    }

    private function CheckError(): void
    {
        $info = SessionManager::GetInformation('account');

        if ($info === null || !isset($info['msg']))
            return;

        $message = $info['msg'];
        $rgb = $info['rgb'] ?? '255, 53, 53';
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
        $avatar = (string) (SessionManager::UserValue('avatar') ?? 'default.webp');
        $isDefault = $avatar === '' || $avatar === 'default.webp';

        $template = new Template('settings', 'avatar_remove');
        $template->AddEntry('{hidden}', $isDefault ? ' hidden' : '');
        $template->Replace();

        return $template->template;
    }

    private function BuildLanguageOptions(): string
    {
        $selected = (string) SessionManager::UserValue('locale', '');

        $options = new Template('settings', 'language_option');
        $options->AddEscapedEntry('{value}', '');
        $options->AddEscapedEntry('{label}', Translator::Get('settings.language_automatic'));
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
        $selected = (string) SessionManager::UserValue('timezone', '');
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

    private function BuildTwoFactor(): string
    {
        $enabled = (int) SessionManager::UserValue('two_factor_enabled', 0) === 1;

        $card = new Template('settings', 'two_factor');
        $card->AddEntry('{icon}', $enabled ? 'ti-shield-check' : 'ti-shield-off');
        $card->AddEscapedEntry('{status}', Translator::Get($enabled ? 'two_factor.on' : 'two_factor.off'));
        $card->AddEscapedEntry('{detail}', $enabled
            ? Translator::Get('two_factor.codes_left', [
                'count' => TwoFactorController::RemainingCodes($this->database, SessionManager::UserId()),
                'total' => TwoFactorController::BACKUP_CODES,
            ])
            : Translator::Get('two_factor.off_detail'));
        $card->AddEscapedEntry('{action}', Translator::Get($enabled ? 'two_factor.manage' : 'two_factor.set_up'));
        $card->Replace();

        return $card->template;
    }

    private function CheckedPreference(string $property): string
    {
        return ((int) SessionManager::UserValue($property, 1)) === 1 ? ' checked' : '';
    }

    public function Do(): void
    {
        $this->CheckError();

        $this->template = new Template('settings', 'settings');
        $this->template->AddEscapedEntry('{username}', SessionManager::UserValue('username', ''));
        $this->template->AddEscapedEntry('{email}', SessionManager::UserValue('email', ''));
        $this->template->AddEscapedEntry('{bio}', SessionManager::UserValue('bio', '') ?? '');
        $this->template->AddEscapedEntry('{signature}', SessionManager::UserValue('signature', '') ?? '');
        $this->template->AddEntry('{language_options}', $this->BuildLanguageOptions());
        $this->template->AddEntry('{timezone_options}', $this->BuildTimezoneOptions());
        $this->template->AddEntry('{notify_replies_checked}', $this->CheckedPreference('notify_replies'));
        $this->template->AddEntry('{notify_mentions_checked}', $this->CheckedPreference('notify_mentions'));
        $this->template->AddEntry('{notify_reactions_checked}', $this->CheckedPreference('notify_reactions'));
        $this->template->AddEntry('{avatar}', AvatarUtils::GetPath((string) (SessionManager::UserValue('avatar') ?? 'default.webp')));
        $this->template->AddEntry('{avatar_upload_controls}', $this->BuildAvatarControls());
        $this->template->AddEntry('{avatar_remove}', $this->BuildAvatarRemove());
        $this->template->AddEntry('{connected_accounts}', LoginProviders::RenderSettings($this->database, SessionManager::UserId(), SessionManager::CsrfToken()));
        $this->template->AddEntry('{two_factor}', $this->BuildTwoFactor());
        $this->template->AddEntry('{error}', $this->error);

        parent::RenderPage('settings');
    }
}

?>
