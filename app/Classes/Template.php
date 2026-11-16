<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Mods\ModManager;
use Error;

class Template
{
    public $template;
    private $fullPath;
    private string $name;
    private array $variables = [];
    private array $replaces = [];
    private static ?string $themeOverride = null;
    private static string $adminUrl = '';

    /**
     * Force templates to load from a specific theme for the current request.
     * Admin pages use this so a custom forum theme cannot break the panel.
     */
    public static function SetTheme(?string $theme): void
    {
        self::$themeOverride = $theme;
    }

    /**
     * Set the base URL for the configured admin panel segment.
     */
    public static function SetAdminUrl(string $url): void
    {
        self::$adminUrl = rtrim($url, '/');
    }

    /**
     * Get the template theme for the current request.
     */
    public static function GetTheme(): string
    {
        if (self::$themeOverride !== null)
            return self::$themeOverride;

        return defined('BB_THEME') ? BB_THEME : 'default';
    }

    /**
     * Constructor to initialize the Template object with a template file path.
     *
     * @param string $theme         Current active theme name.
     * @param string $category_path Templates category.
     * @param string $name          Template file name without .html.
     */
    public function __construct(string $category_path, string $name, bool $custom = false)
    {
        $this->name = $name;

        if(!$custom)
        {
            $theme = self::GetTheme();
            $templatePath = 'themes/' . $theme . '/templates/' . $category_path . '/' . $this->name . '.html';
            $this->fullPath = './' . $templatePath;

            // Partial themes can inherit templates they do not override yet.
            if (!is_file($this->fullPath) && $theme !== 'default')
                $this->fullPath = './themes/default/templates/' . $category_path . '/' . $this->name . '.html';
        }
        else
            $this->fullPath = $category_path . $this->name . '.html';

        $this->Load();
    }

    /**
     * Load the template content from the specified file.
     *
     * @throws Error if the template file does not exist.
     */
    private function Load()
    {
        if (!is_file($this->fullPath))
            throw new Error("Template file does not exist: " . $this->fullPath);

        $content = @file_get_contents($this->fullPath);
        if ($content === false)
            throw new Error("Unable to read template file: " . $this->fullPath);

        // Resolve the global base URL before any page content is injected.
        // Pagination uses its own route-specific placeholder instead.
        $content = str_replace('{server_url}', UrlManager::GetPath(), $content);
        $content = str_replace('{theme_url}', UrlManager::GetPath() . 'themes/' . rawurlencode(self::GetTheme()) . '/', $content);

        if (self::$adminUrl !== '')
            $content = str_replace('{admin_url}', self::$adminUrl, $content);

        // Locale-aware placeholders. Translations are resolved once per
        // template load and escaped because locale files are trusted but may
        // still contain characters that are unsafe in HTML or attributes.
        $content = str_replace('{locale}', self::Escape(Translator::Locale()), $content);
        $content = str_replace('{direction}', self::Escape(Translator::Direction()), $content);
        $content = preg_replace_callback('/\{t:([a-zA-Z0-9_.\-]+)\}/', static function (array $match): string {
            return self::Escape(Translator::Get($match[1]));
        }, $content) ?? $content;

        // Mods expose named values as {mod:<slug>.<name>}. The output is
        // trusted HTML, so themes and mods must escape user-provided data.
        $templateName = $this->name;
        $content = preg_replace_callback('/\{mod:([a-z0-9][a-z0-9_-]*\.[a-z][a-z0-9_]*)\}/', static function (array $match) use ($templateName): string {
            $value = ModManager::ResolveThemeVariable($match[1], [
                'template' => $templateName,
                'theme' => self::GetTheme(),
            ]);

            return $value === null ? $match[0] : $value;
        }, $content) ?? $content;

        $this->template = '<!-- start: ' . $this->name . ' -->';
        $this->template .= $content;
        $this->template .= '<!-- end: ' . $this->name . ' -->';
    }

    /**
     * Add a single entry and its corresponding replacement value.
     *
     * @param string $variable  The name of the entry (placeholder).
     * @param mixed $replace    The value to replace the entry with.
     */
    public function AddEntry(string $variable, $replace): void
    {
        $this->variables[] = $variable;
        $this->replaces[] = $replace;
    }

    /**
     * Add a single entry whose value is escaped for HTML text or attribute context.
     *
     * @param string $variable The name of the entry (placeholder).
     * @param mixed  $replace  The value to escape and replace the entry with.
     */
    public function AddEscapedEntry(string $variable, mixed $replace): void
    {
        $this->AddEntry($variable, self::Escape($replace));
    }

    /**
     * Add a single entry whose value is encoded for a JavaScript string context.
     *
     * @param string $variable The name of the entry (placeholder).
     * @param mixed  $replace  The value to encode and replace the entry with.
     */
    public function AddJsEntry(string $variable, mixed $replace): void
    {
        $this->AddEntry($variable, self::EncodeJs($replace));
    }

    /**
     * Escape a value for HTML text or attribute context.
     */
    public static function Escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Encode a value for a JavaScript string context.
     */
    public static function EncodeJs(mixed $value): string
    {
        $encoded = json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return $encoded === false ? 'null' : $encoded;
    }

    /**
     * Add multiple entries and their corresponding replacement values.
     *
     * @param array $variables   An array of entry names (placeholders).
     * @param array $replaces    An array of replacement values.
     * @throws Error if the count of entries does not match the count of replacements.
     */
    public function AddEntries(array $variables = [], array $replaces = []): void
    {
        $variablesSize = count($variables);
        $replacesSize = count($replaces);

        if ($variablesSize !== $replacesSize)
            throw new Error("The entries size needs to be the same as replaces.");

        for ($i = 0; $i < $variablesSize; $i++) {
            $this->variables[] = $variables[$i];
            $this->replaces[] = $replaces[$i];
        }
    }

    /**
     * Render the template, optionally replacing placeholders with values.
     *
     * @param bool $replace Set to true to replace placeholders with values.
     */
    public function Render(bool $replace = false): void
    {
        if ($replace)
            $this->Replace();

        echo $this->template;
    }

    /**
     * Replace placeholders in the template content with their corresponding values.
     */
    public function Replace(): void
    {
        $this->template = str_replace($this->variables, $this->replaces, $this->template);
    }
}

?>