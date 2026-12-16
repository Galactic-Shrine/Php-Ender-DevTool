<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\FilesystemLoader;
use GalacticShrine\Translation\Contracts\{TranslatableMessage, TranslatorInterface};

/** Local development diagnostics. Never renders arguments, raw exception messages or environment values. */
final class DevelopmentErrors
{
    private const Labels = [
        'fr' => [
            'title' => 'Erreur de développement', 'origin' => 'Origine de l’exception', 'file' => 'Fichier',
            'line' => 'ligne', 'stack' => 'Pile d’appels', 'jump' => 'Voir la pile d’appels',
            'no_frames' => 'Aucun appel enregistré.', 'internal_call' => 'Appel interne',
            'server_error' => 'Erreur interne du serveur', 'unavailable' => 'Service indisponible',
        ],
        'en' => [
            'title' => 'Development error', 'origin' => 'Exception origin', 'file' => 'File',
            'line' => 'line', 'stack' => 'Call stack', 'jump' => 'View call stack',
            'no_frames' => 'No calls recorded.', 'internal_call' => 'Internal call',
            'server_error' => 'Internal Server Error', 'unavailable' => 'Service Unavailable',
        ],
    ];

    public static function Response(
        \Throwable $Error,
        Request $Request,
        string $Environment,
        string $Locale = 'fr',
        ?TranslatorInterface $Translator = null,
        ?Response $Original = null,
        ?Environment $Templates = null,
    ): ?Response {
        $Debug = $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG');
        $Status = $Original?->StatusCode ?? ($Error instanceof HttpException ? $Error->StatusCode : 500);
        $OriginalType = $Original?->Header('content-type');
        if (!Access::Allowed($Request, $Environment) || ($Debug !== false && $Debug !== null
            && filter_var($Debug, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true)
            || $Status < 500 || ($OriginalType !== null && strtolower(trim(explode(';', $OriginalType, 2)[0])) !== 'text/html')) {
            return null;
        }

        $Language = strtolower(explode('-', str_replace('_', '-', $Locale), 2)[0]) === 'fr' ? 'fr' : 'en';
        $Labels = self::Labels[$Language];
        $Caption = $Status === 503 ? $Labels['unavailable'] : $Labels['server_error'];
        $Policy = "default-src 'none'; base-uri 'none'; frame-ancestors 'none'";
        try {
            // Only a fixed public message is looked up. Exception messages and their parameters can contain private data.
            $Message = new TranslatableMessage(
                $Status === 503 ? 'ender.http.service_unavailable' : 'ender.http.internal_server_error', [], $Caption, 'http',
            );
            try { $Caption = $Message->Render($Translator, $Locale); } catch (\Throwable) { /* Keep the localized fallback. */ }
            $Nonce = bin2hex(random_bytes(16));
            $Templates ??= new Environment(new FilesystemLoader((is_dir(dirname(__DIR__) . '/templates') ? dirname(__DIR__) . '/templates' : dirname(__DIR__) . '/Templates')));
            $Details = Recorder::ExceptionDetails($Error);
            $Body = $Templates->Render('error.odyssey', [
                'lang' => $Language, 'labels' => $Labels, 'status' => $Status, 'caption' => $Caption,
                'nonce' => $Nonce, 'error' => $Details, 'frame_count' => count($Details['trace']),
            ]);
            $Type = 'text/html; charset=UTF-8';
            $Policy .= "; style-src 'self' 'nonce-$Nonce'";
        } catch (\Throwable) {
            $Body = "HTTP $Status — " . ($Status === 503 ? $Labels['unavailable'] : $Labels['server_error']);
            $Type = 'text/plain; charset=UTF-8';
        }

        $Headers = [
            'content-type' => $Type, 'content-language' => $Language, 'cache-control' => 'private, no-store',
            'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer',
            'content-security-policy' => $Policy, 'x-ender-development-error' => '1',
        ];
        // Keep retry instructions, while discarding metadata that described the replaced body.
        $RetryAfter = $Original?->Header('retry-after');
        if ($RetryAfter === null && $Error instanceof HttpException) {
            $RetryAfter = array_change_key_case($Error->Headers)['retry-after'] ?? null;
        }
        if ($RetryAfter !== null) { $Headers['retry-after'] = $RetryAfter; }
        $Response = new Response(strtoupper($Request->Method) === 'HEAD' ? '' : $Body, $Status, $Headers);
        if ($Original !== null) { $Response->Cookies = $Original->Cookies; }
        return $Response;
    }

    /** Wrap an HTTP entry point to display warnings and uncaught startup failures locally. */
    public static function Run(string $Root, Request $Request, \Closure $Next): Response
    {
        (new DotEnv())->BootEnv($Root);
        $Environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'dev';
        $Debug = $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG');
        if (!Access::Allowed($Request, $Environment) || ($Debug !== false && $Debug !== null
            && filter_var($Debug, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true)) { return $Next(); }
        $Reporting = error_reporting(E_ALL);
        $Display = ini_get('display_errors');
        // The structured Odyssey response replaces PHP's raw output and avoids breaking headers.
        ini_set('display_errors', '0');
        set_error_handler(static function (int $Severity, string $Message, string $File, int $Line): bool {
            if (!(error_reporting() & $Severity)) { return false; }
            throw new \ErrorException($Message, 0, $Severity, $File, $Line);
        });
        try { return $Next(); }
        catch (\Throwable $Error) {
            $Response = self::Response($Error, $Request, $Environment);
            if ($Response === null) { throw $Error; }
            return $Response;
        } finally {
            restore_error_handler();
            error_reporting($Reporting);
            ini_set('display_errors', $Display);
        }
    }
}
