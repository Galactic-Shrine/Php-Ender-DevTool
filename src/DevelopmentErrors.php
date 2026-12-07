<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\FilesystemLoader;

/** Local development diagnostics. Never renders arguments, raw exception messages or environment values. */
final class DevelopmentErrors
{
    public static function Response(\Throwable $Error, Request $Request, string $Environment): ?Response
    {
        $Debug = $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG');
        if (!Access::Allowed($Request, $Environment) || ($Debug !== false && $Debug !== null
            && filter_var($Debug, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true)
            || $Error instanceof HttpException && $Error->StatusCode < 500) { return null; }
        $Recorder = new Recorder();
        $Recorder->Start($Request);
        $Recorder->Exception($Error);
        $Details = $Recorder->Finish(new Response('', 500))['exceptions'][0];
        try {
            $Templates = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
            $Body = $Templates->Render('error.odyssey', ['error' => $Details]);
            $Type = 'text/html; charset=UTF-8';
        } catch (\Throwable) {
            $Body = $Details['class'] . ' at ' . $Details['file'] . ':' . $Details['line'];
            $Type = 'text/plain; charset=UTF-8';
        }
        return new Response($Request->Method === 'HEAD' ? '' : $Body, $Error instanceof HttpException ? $Error->StatusCode : 500,
            ['content-type' => $Type, 'cache-control' => 'private, no-store', 'x-content-type-options' => 'nosniff',
                'content-security-policy' => "default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'",
                'x-ender-development-error' => '1']);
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
