<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\{TranslatableMessage, TranslatorInterface};

/** UI catalog only. Never pass captured request, SQL or exception data here. */
final class DevToolLocale {
    private const LANGUAGES = ['en', 'fr', 'es', 'it', 'ja', 'pt'];

    /** @return array{lang: string, labels: array<string, string>, credit_parts: list<string>} */
    public static function Read(string $Locale, ?TranslatorInterface $Translator = null): array {
        $Primary = strtolower(explode('-', str_replace('_', '-', $Locale), 2)[0]);
        $Language = in_array($Primary, self::LANGUAGES, true) ? $Primary : 'en';
        $Labels = require dirname(__DIR__) . '/Translate/DevTool/' . $Language . '.php';

        if ($Translator !== null) {
            foreach ($Labels as $Key => $Fallback) {
                try {
                    $Labels[$Key] = (new TranslatableMessage(
                        'ender.devtool.ui.' . $Key, [], $Fallback, 'devtool',
                    ))->Render($Translator, $Locale);
                } catch (\Throwable) {
                    // A host without this optional domain still uses the bundled catalog.
                    break;
                }
            }
        }

        // Keep the translated preposition with the official name, including in brand-first locales.
        $Credit = $Labels['credit'];
        $Product = 'Ender Framework';
        $Parts = match (true) {
            str_starts_with($Credit, $Product . ' ') => [$Product, substr($Credit, strlen($Product) + 1)],
            str_ends_with($Credit, ' ' . $Product) => [substr($Credit, 0, -strlen($Product) - 1), $Product],
            default => [$Credit],
        };

        return ['lang' => $Language, 'labels' => $Labels, 'credit_parts' => $Parts];
    }
}
