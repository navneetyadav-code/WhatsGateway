<?php

declare(strict_types=1);

/**
 * Lightweight PHP i18n helper with lazy-loaded flat locale catalogs.
 *
 * Locale resolution order:
 *   1. Explicit I18n::setLocale()
 *   2. $_SESSION['locale']
 *   3. $_COOKIE['locale']
 *   4. APP_LOCALE environment variable
 *   5. Default fallback 'en'
 */
final class I18n
{
    public const DEFAULT_LOCALE = 'en';

    /** @var array<string, array{label: string, html_lang: string}> */
    public const SUPPORTED_LOCALES = [
        'en' => [
            'label' => 'English',
            'html_lang' => 'en',
        ],
        'hinglish' => [
            'label' => 'Hinglish',
            'html_lang' => 'en',
        ],
        'hi' => [
            'label' => 'हिन्दी',
            'html_lang' => 'hi',
        ],
    ];

    /** Per-user AI reply language options (ai_agent_settings.reply_language). */
    public const REPLY_LANGUAGE_OPTIONS = [
        'auto' => 'Auto (match user)',
        'en' => 'English always',
        'hinglish' => 'Hinglish always',
        'hi' => 'Hindi always',
    ];

    public const DEFAULT_REPLY_LANGUAGE = 'auto';

    public static function normalizeReplyLanguage(?string $value): string
    {
        $v = strtolower(trim((string) $value));
        return array_key_exists($v, self::REPLY_LANGUAGE_OPTIONS) ? $v : self::DEFAULT_REPLY_LANGUAGE;
    }

    /** Idempotent: add ai_agent_settings.reply_language if migration 067 not yet applied. */
    public static function ensureReplyLanguageColumn(?PDO $pdo = null): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = $pdo ?: Database::pdo();
            $check = $pdo->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_agent_settings'
                   AND COLUMN_NAME = 'reply_language'"
            );
            $check->execute();
            if (!$check->fetchColumn()) {
                $pdo->exec("ALTER TABLE `ai_agent_settings` ADD COLUMN `reply_language` VARCHAR(16) NOT NULL DEFAULT 'auto'");
            }
        } catch (Throwable) {
            // Never break page load on a migration check.
        }
    }

    private static ?string $explicitLocale = null;

    private static string $langDir = '';

    /** @var array<string, array<string, string>> */
    private static array $catalogs = [];

    /**
     * Configure the language directory without eagerly loading catalogs or
     * overriding dynamic session/cookie/env resolution.
     */
    public static function init(?string $langDir = null): void
    {
        self::$langDir = ($langDir !== null && $langDir !== '')
            ? rtrim($langDir, '/\\')
            : dirname(__DIR__) . '/lang';
    }

    /** @return list<string> */
    public static function supportedLocales(): array
    {
        return array_keys(self::SUPPORTED_LOCALES);
    }

    public static function isSupported(string $locale): bool
    {
        return array_key_exists(self::normalize($locale), self::SUPPORTED_LOCALES);
    }

    /**
     * Explicitly set the active locale for the current process/request.
     * Pass null or '' to clear the explicit override and resume resolution.
     */
    public static function setLocale(?string $locale): void
    {
        if ($locale === null || trim($locale) === '') {
            self::$explicitLocale = null;
            return;
        }

        $normalized = self::normalize($locale);
        if (array_key_exists($normalized, self::SUPPORTED_LOCALES)) {
            self::$explicitLocale = $normalized;
        }
    }

    /**
     * Reset explicit locale and cached catalogs.
     */
    public static function reset(): void
    {
        self::$explicitLocale = null;
        self::$catalogs = [];
    }

    /**
     * Resolve the active locale:
     *   explicit setLocale() > session 'locale' > cookie 'locale' > env APP_LOCALE > 'en'
     */
    public static function locale(): string
    {
        if (self::$explicitLocale !== null) {
            return self::$explicitLocale;
        }

        if (isset($_SESSION) && is_array($_SESSION) && isset($_SESSION['locale']) && is_string($_SESSION['locale'])) {
            $candidate = self::normalize($_SESSION['locale']);
            if (array_key_exists($candidate, self::SUPPORTED_LOCALES)) {
                return $candidate;
            }
        }

        if (isset($_COOKIE['locale']) && is_string($_COOKIE['locale'])) {
            $candidate = self::normalize($_COOKIE['locale']);
            if (array_key_exists($candidate, self::SUPPORTED_LOCALES)) {
                return $candidate;
            }
        }

        $envLocale = self::readEnvLocale();
        if ($envLocale !== null) {
            $candidate = self::normalize($envLocale);
            if (array_key_exists($candidate, self::SUPPORTED_LOCALES)) {
                return $candidate;
            }
        }

        return self::DEFAULT_LOCALE;
    }

    /**
     * Return the HTML lang attribute value for the active (or given) locale.
     * Maps hinglish -> en, hi -> hi, en -> en.
     */
    public static function htmlLang(?string $locale = null): string
    {
        $resolved = $locale !== null ? self::normalize($locale) : self::locale();
        return self::SUPPORTED_LOCALES[$resolved]['html_lang'] ?? self::DEFAULT_LOCALE;
    }

    /**
     * Translate a key using the active locale, falling back to 'en', then key.
     * Replaces {placeholder} tokens using $params.
     *
     * @param array<string, mixed> $params
     */
    public static function t(string $key, array $params = []): string
    {
        $locale = self::locale();
        $catalog = self::loadLocale($locale);

        if (array_key_exists($key, $catalog) && is_string($catalog[$key])) {
            $text = $catalog[$key];
        } elseif ($locale !== self::DEFAULT_LOCALE) {
            $fallback = self::loadLocale(self::DEFAULT_LOCALE);
            $text = (array_key_exists($key, $fallback) && is_string($fallback[$key]))
                ? $fallback[$key]
                : $key;
        } else {
            $text = $key;
        }

        if ($params === []) {
            return $text;
        }

        $replacements = [];
        foreach ($params as $name => $value) {
            if ($value === null) {
                $stringValue = '';
            } elseif (is_scalar($value) || $value instanceof Stringable) {
                $stringValue = (string) $value;
            } else {
                continue;
            }
            $replacements['{' . (string) $name . '}'] = $stringValue;
        }

        return $replacements === [] ? $text : strtr($text, $replacements);
    }

    /** @return array<string, string> */
    private static function loadLocale(string $locale): array
    {
        if (!array_key_exists($locale, self::SUPPORTED_LOCALES)) {
            return [];
        }

        if (isset(self::$catalogs[$locale])) {
            return self::$catalogs[$locale];
        }

        $dir = self::$langDir !== '' ? self::$langDir : dirname(__DIR__) . '/lang';
        $path = $dir . '/' . $locale . '.php';
        if (!is_file($path)) {
            self::$catalogs[$locale] = [];
            return self::$catalogs[$locale];
        }

        $loaded = require $path;
        self::$catalogs[$locale] = is_array($loaded) ? $loaded : [];
        return self::$catalogs[$locale];
    }

    private static function normalize(string $locale): string
    {
        return strtolower(trim($locale));
    }

    private static function readEnvLocale(): ?string
    {
        if (function_exists('config_env')) {
            $value = config_env('APP_LOCALE');
            if ($value !== null && trim($value) !== '') {
                return $value;
            }
        }

        $raw = getenv('APP_LOCALE');
        if ($raw !== false && trim((string) $raw) !== '') {
            return (string) $raw;
        }

        if (isset($_ENV['APP_LOCALE']) && is_string($_ENV['APP_LOCALE']) && trim($_ENV['APP_LOCALE']) !== '') {
            return $_ENV['APP_LOCALE'];
        }

        return null;
    }
}

if (!function_exists('t')) {
    /**
     * Translate a message key using the active locale.
     *
     * @param array<string, mixed> $params
     */
    function t(string $key, array $params = []): string
    {
        return I18n::t($key, $params);
    }
}
