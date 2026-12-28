<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Dependency-free locale loading and string lookup.
 */
class Translator
{
    public const COOKIE = 'bb_locale';

    private const LOCALES = [
        'en' => ['label' => 'English'],
        'pl' => ['label' => 'Polski'],
    ];

    private static string $locale = 'en';
    private static string $fallback = 'en';
    private static array $strings = [];
    private static array $fallbackStrings = [];

    public static function Init(string $locale, ?string $fallback = null): void
    {
        self::$fallback = $fallback !== null && self::Exists($fallback) ? $fallback : 'en';
        self::$locale = self::Exists($locale) ? $locale : self::$fallback;
        self::$strings = [];
        self::$fallbackStrings = [];
    }

    public static function Locale(): string
    {
        return self::$locale;
    }

    /**
     * @return array<string, string> Locale code => native label.
     */
    public static function AvailableLocales(): array
    {
        $locales = [];

        foreach (self::LOCALES as $code => $metadata)
        {
            if (is_file(self::Path($code)))
                $locales[$code] = $metadata['label'];
        }

        return $locales;
    }

    public static function Exists(string $locale): bool
    {
        return isset(self::LOCALES[$locale]) && is_file(self::Path($locale));
    }

    /**
     * Return a supported locale code, or the fallback locale.
     */
    public static function Normalize(?string $locale): string
    {
        $locale = is_string($locale) ? trim($locale) : '';

        return self::Exists($locale) ? $locale : self::$fallback;
    }

    /**
     * Resolve the request locale: member preference, language switcher cookie,
     * browser languages, then the site default.
     */
    public static function Resolve(string $memberLocale, string $cookieLocale, string $acceptLanguage, string $siteLocale): string
    {
        foreach ([trim($memberLocale), trim($cookieLocale)] as $choice)
        {
            if (self::Exists($choice))
                return $choice;
        }

        return self::FromAcceptLanguage($acceptLanguage) ?? self::Normalize($siteLocale);
    }

    /**
     * Pick the best supported locale from an Accept-Language header. Regional
     * tags match their base language, so "pl-PL" selects "pl".
     */
    public static function FromAcceptLanguage(string $header): ?string
    {
        $best = null;
        $bestQuality = 0.0;

        foreach (explode(',', substr($header, 0, 512)) as $entry)
        {
            if (!preg_match('/^\s*([a-z]{2,3})(?:-[a-z0-9]+)*\s*(?:;\s*q\s*=\s*([01](?:\.\d{0,3})?))?\s*$/i', $entry, $match))
                continue;

            $locale = strtolower($match[1]);
            $quality = isset($match[2]) ? min(1.0, (float) $match[2]) : 1.0;

            if ($quality > $bestQuality && self::Exists($locale))
            {
                $best = $locale;
                $bestQuality = $quality;
            }
        }

        return $best;
    }

    public static function Label(string $locale): string
    {
        return self::LOCALES[$locale]['label'] ?? strtoupper($locale);
    }

    /**
     * Get a translated string and replace {placeholder} values.
     *
     * @param array<string, string|int|float> $parameters
     */
    public static function Get(string $key, array $parameters = []): string
    {
        $value = self::Find($key, self::CurrentStrings());

        if (!is_string($value))
            $value = self::Find($key, self::FallbackStrings());

        if (!is_string($value))
            $value = $key;

        return self::ReplaceParameters($value, $parameters);
    }

    /**
     * Check whether a key exists in the current or fallback locale.
     */
    public static function Has(string $key): bool
    {
        return self::Find($key, self::CurrentStrings()) !== null
            || self::Find($key, self::FallbackStrings()) !== null;
    }

    /**
     * Get a translated array from the current locale, falling back to the
     * fallback locale. Used for month names and similar lists.
     */
    public static function GetArray(string $key): array
    {
        $value = self::Find($key, self::CurrentStrings());

        if (!is_array($value))
            $value = self::Find($key, self::FallbackStrings());

        return is_array($value) ? $value : [];
    }

    /**
     * Curated strings exposed to vanilla JavaScript as window.BB_I18N.
     */
    public static function Js(): array
    {
        return [
            'close' => self::Get('common.close'),
            'continue' => self::Get('common.continue'),
            'error' => self::Get('common.error'),
            'success' => self::Get('common.success'),
            'working' => self::Get('common.working'),
            'requestFailed' => self::Get('common.request_failed'),
            'networkError' => self::Get('common.network_error'),
            'invalidResponse' => self::Get('common.invalid_response'),
            'saving' => self::Get('settings.saving'),
            'saved' => self::Get('settings.saved'),
            'saveFailed' => self::Get('settings.save_failed'),
            'deleteFailed' => self::Get('auth.delete_failed'),
            'contentDeleteFailed' => self::Get('edit.delete_failed'),
            'moderationFailed' => self::Get('thread.moderation_failed'),
            'reportActionFailed' => self::Get('reports.update_failed'),
            'uploading' => self::Get('post.uploading'),
            'tooManyAttachments' => self::Get('attachments.too_many'),
            'tooLargeAttachments' => self::Get('attachments.too_large'),
            'invalidAttachmentType' => self::Get('attachments.invalid_type'),
            'selectedSummary' => self::Get('attachments.selected_summary'),
            'insertAttachment' => self::Get('attachments.insert'),
            'insertAttachmentAtCursor' => self::Get('attachments.insert_at_cursor'),
            'removeAttachment' => self::Get('attachments.remove_selected'),
            'uploadingProgress' => self::Get('attachments.uploading_progress'),
            'processingUpload' => self::Get('attachments.processing'),
            'uploadFailed' => self::Get('attachments.upload_failed'),
            'quoteAdded' => self::Get('thread.quote_added'),
            'quotesAdded' => self::Get('thread.quotes_added'),
            'delete' => self::Get('common.delete'),
            'hoverLoading' => self::Get('hover.loading'),
            'deleteContent' => self::Get('edit.delete_content_confirm'),
            'messageRequired' => self::Get('post.message_required'),
            'showPreview' => self::Get('editor.show_preview'),
            'hidePreview' => self::Get('editor.hide_preview'),
            'mentionLoading' => self::Get('editor.mention_loading'),
            'mentionNoResults' => self::Get('editor.mention_no_results'),
            'mentionSuggestions' => self::Get('editor.mention_suggestions'),
            'linkUrl' => self::Get('editor.link_url'),
            'linkText' => self::Get('editor.link_text'),
            'draftSaved' => self::Get('editor.draft_saved'),
            'draftSavedAt' => self::Get('editor.draft_saved_at'),
            'draftRestored' => self::Get('editor.draft_restored'),
            'draftEarlier' => self::Get('editor.draft_earlier'),
            'loadingPreview' => self::Get('editor.loading_preview'),
            'previewFailed' => self::Get('editor.preview_failed'),
            'nothingPreview' => self::Get('editor.nothing_preview'),
            'posting' => self::Get('post.posting'),
            'postFailed' => self::Get('post.post_failed'),
            'postFailedRetry' => self::Get('post.post_failed_retry'),
            'replyPosted' => self::Get('post.reply_posted'),
            'postsSelected' => self::Get('thread.posts_selected_count'),
            'notificationsLoading' => self::Get('header.notifications_loading'),
            'notificationsErrorTitle' => self::Get('header.notifications_error_title'),
            'notificationsError' => self::Get('header.notifications_error'),
            'notificationsRetry' => self::Get('header.notifications_retry'),
            'notificationsNew' => self::Get('header.notifications_new'),
            'notifications' => self::Get('header.notifications'),
            'notificationsUnread' => self::Get('header.notifications_unread'),
            'notificationSounds' => self::Get('header.notification_sounds'),
            'allCaughtUp' => self::Get('header.all_caught_up'),
            'notificationEmpty' => self::Get('header.notification_empty'),
            'tryingUpdate' => self::Get('admin.errors.trying_update'),
            'dataNull' => self::Get('admin.errors.data_null'),
            'parseError' => self::Get('admin.errors.parse_error'),
            'deletePrefixPrompt' => self::Get('admin.errors.delete_prefix_prompt'),
            'nameClassRequired' => self::Get('admin.errors.name_class_required'),
            'invalidPrefixData' => self::Get('admin.errors.invalid_prefix_data'),
            'invalidApiResponse' => self::Get('admin.errors.invalid_api_response'),
        ];
    }

    /**
     * Get a translated string in a specific locale, without changing the
     * request locale. Used for emails to members with their own language.
     *
     * @param array<string, string|int|float> $parameters
     */
    public static function GetFor(string $locale, string $key, array $parameters = []): string
    {
        $locale = self::Exists($locale) ? $locale : self::$fallback;
        $value = self::Find($key, self::Load($locale));

        if (!is_string($value))
            $value = self::Find($key, self::FallbackStrings());

        if (!is_string($value))
            $value = $key;

        return self::ReplaceParameters($value, $parameters);
    }

    /**
     * Choose a plural form. Locale files may use one/few/many/other keys or
     * pipe-separated forms: "one|few|many".
     *
     * @param array<string, string|int|float> $parameters
     */
    public static function Choice(string $key, int $count, array $parameters = []): string
    {
        $value = self::Find($key, self::CurrentStrings());

        if (!is_array($value) && !is_string($value))
            $value = self::Find($key, self::FallbackStrings());

        if (is_array($value))
        {
            $form = self::PluralForm($count);
            $text = $value[$form] ?? $value['other'] ?? $value['one'] ?? ($value[array_key_first($value)] ?? $key);
        }
        elseif (is_string($value))
        {
            $forms = explode('|', $value);

            if (count($forms) === 1)
                $text = $forms[0];
            elseif (count($forms) === 2)
                $text = $count === 1 ? $forms[0] : $forms[1];
            else
                $text = $forms[self::PluralIndex($count, count($forms))] ?? $forms[0];
        }
        else
            $text = $key;

        return self::ReplaceParameters($text, array_merge($parameters, ['count' => $count]));
    }

    private static function Find(string $key, array $strings): mixed
    {
        $value = $strings;

        foreach (explode('.', $key) as $segment)
        {
            if (!is_array($value) || !array_key_exists($segment, $value))
                return null;

            $value = $value[$segment];
        }

        return $value;
    }

    private static function CurrentStrings(): array
    {
        if (empty(self::$strings))
            self::$strings = self::Load(self::$locale);

        return self::$strings;
    }

    private static function FallbackStrings(): array
    {
        if (empty(self::$fallbackStrings))
            self::$fallbackStrings = self::Load(self::$fallback);

        return self::$fallbackStrings;
    }

    private static function Load(string $locale): array
    {
        if (!self::Exists($locale))
            return [];

        $data = require self::Path($locale);

        return is_array($data) ? $data : [];
    }

    private static function Path(string $locale): string
    {
        return dirname(__DIR__) . '/locales/' . $locale . '.php';
    }

    private static function ReplaceParameters(string $text, array $parameters): string
    {
        if (count($parameters) === 0)
            return $text;

        $replacements = [];

        foreach ($parameters as $key => $value)
            $replacements['{' . $key . '}'] = (string) $value;

        return strtr($text, $replacements);
    }

    private static function PluralForm(int $count): string
    {
        if ($count === 1)
            return 'one';

        if (self::$locale === 'pl')
        {
            $mod10 = $count % 10;
            $mod100 = $count % 100;

            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14))
                return 'few';
        }

        return 'other';
    }

    private static function PluralIndex(int $count, int $forms): int
    {
        if ($count === 1)
            return 0;

        if (self::$locale === 'pl' && $forms >= 3)
        {
            $mod10 = $count % 10;
            $mod100 = $count % 100;

            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14))
                return 1;

            return min(2, $forms - 1);
        }

        return min(1, $forms - 1);
    }
}
