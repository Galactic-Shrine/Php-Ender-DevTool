<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\DevelopmentErrors;
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\ArrayLoader;
use GalacticShrine\Translation\Contracts\TranslatorInterface;
use PHPUnit\Framework\TestCase;

final class DevelopmentErrorsTest extends TestCase
{
    public function testLocalErrorRendersOdysseyWithoutSecretsAndProductionStaysOpaque(): void
    {
        $Previous = [$_SERVER, $_ENV];
        try {
            $_SERVER['APP_DEBUG'] = '1';
            $Request = new Request('GET', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
            $Error = new \RuntimeException('password=synthetic-secret <script>');
            $Response = DevelopmentErrors::Response($Error, $Request, 'dev');
            self::assertSame(500, $Response->StatusCode);
            self::assertStringContainsString('Erreur de développement', $Response->Content);
            self::assertStringContainsString('RuntimeException', $Response->Content);
            self::assertStringContainsString('DevelopmentErrorsTest.php', $Response->Content);
            self::assertStringNotContainsString('synthetic-secret', $Response->Content);
            self::assertStringNotContainsString('<script>', $Response->Content);
            self::assertStringNotContainsString('{{', $Response->Content);
            self::assertNull(DevelopmentErrors::Response($Error, $Request, 'prod'));
            self::assertNull(DevelopmentErrors::Response($Error, $Request, 'test'));
            self::assertNull(DevelopmentErrors::Response(new HttpException(403), $Request, 'dev'));
            self::assertNull(DevelopmentErrors::Response($Error, new Request('GET', '/', ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1'], Attributes: ['client_ip' => '203.0.113.1']), 'dev'));
            self::assertSame('', DevelopmentErrors::Response($Error, new Request('HEAD', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']), 'dev')->Content);
            $_SERVER['APP_DEBUG'] = '0';
            self::assertNull(DevelopmentErrors::Response($Error, $Request, 'dev'));
        } finally { [$_SERVER, $_ENV] = $Previous; }
    }

    public function testServerStatusLocaleStylePolicyAndEscaping(): void
    {
        $Request = new Request('GET', '/private-account-123', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
        $Error = new HttpException(503, 'private-account-123', new \RuntimeException('private previous error'), ['Retry-After' => '120']);
        $Translator = new class implements TranslatorInterface {
            public function Translate(string $Key, array $Parameters = [], ?string $Locale = null, string $Domain = 'messages'): string
            {
                TestCase::assertSame(['ender.http.service_unavailable', [], 'en-GB', 'http'], [$Key, $Parameters, $Locale, $Domain]);
                return '<strong>Temporarily unavailable</strong>';
            }
        };
        $Response = DevelopmentErrors::Response($Error, $Request, 'dev', 'en-GB', $Translator);
        self::assertSame(503, $Response->StatusCode);
        self::assertSame('120', $Response->Header('retry-after'));
        self::assertSame('text/html; charset=UTF-8', $Response->Header('content-type'));
        self::assertSame('en', $Response->Header('content-language'));
        self::assertSame('private, no-store', $Response->Header('cache-control'));
        self::assertStringContainsString('<html lang="en">', $Response->Content);
        self::assertStringContainsString('HTTP <strong>503</strong>', $Response->Content);
        self::assertStringContainsString('<h1>&lt;strong&gt;Temporarily unavailable&lt;/strong&gt;</h1>', $Response->Content);
        self::assertStringContainsString('href="#ender-error-stack"', $Response->Content);
        self::assertStringContainsString('id="ender-error-stack"', $Response->Content);
        self::assertStringNotContainsString('private-account-123', $Response->Content);
        self::assertStringNotContainsString('private previous error', $Response->Content);
        self::assertSame(1, preg_match('/<style nonce="([0-9a-f]{32})">/', $Response->Content, $Style));
        self::assertStringContainsString("style-src 'self' 'nonce-$Style[1]'", $Response->Header('content-security-policy'));
        $French = DevelopmentErrors::Response($Error, $Request, 'dev', 'fr-FR');
        self::assertStringContainsString('<h1>Service indisponible</h1>', $French->Content);
        self::assertStringContainsString('Pile d’appels', $French->Content);
    }

    public function testMissingTemplateFallsBackToPlainTextWithoutDiagnosticData(): void
    {
        $Request = new Request('GET', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
        $Templates = new Environment(new ArrayLoader([]));
        $Error = new HttpException(503, 'private exception', Headers: ['Retry-After' => '60']);
        $Response = DevelopmentErrors::Response($Error, $Request, 'dev', Templates: $Templates);
        self::assertSame(503, $Response->StatusCode);
        self::assertSame('60', $Response->Header('retry-after'));
        self::assertSame('text/plain; charset=UTF-8', $Response->Header('content-type'));
        self::assertSame('HTTP 503 — Service indisponible', $Response->Content);
        self::assertStringNotContainsString('nonce', $Response->Header('content-security-policy'));
    }

    public function testExistingErrorResponseControlsStatusAndFormat(): void
    {
        $Request = new Request('GET', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
        $Error = new \RuntimeException('private exception');
        $Json = new Response('{"error":"unavailable"}', 503, ['content-type' => 'application/problem+json']);
        self::assertNull(DevelopmentErrors::Response($Error, $Request, 'dev', Original: $Json));
        $Html = new Response('<p>Service Unavailable</p>', 503, [
            'content-type' => 'text/html; charset=UTF-8', 'retry-after' => '30', 'content-length' => '26',
        ]);
        $Response = DevelopmentErrors::Response($Error, $Request, 'dev', Original: $Html);
        self::assertSame(503, $Response->StatusCode);
        self::assertSame('30', $Response->Header('retry-after'));
        self::assertNull($Response->Header('content-length'));
        self::assertStringContainsString('HTTP <strong>503</strong>', $Response->Content);
    }

    public function testGeneratedTraceNamesCannotExposeAbsolutePathsOrArguments(): void
    {
        $Throw = static function (string $Private): void {
            throw new class($Private) extends \RuntimeException {};
        };
        try { $Throw('private-trace-argument'); } catch (\RuntimeException $Error) {
            $Request = new Request('GET', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
            $Response = DevelopmentErrors::Response($Error, $Request, 'dev');
            self::assertStringContainsString('RuntimeException@anonymous', $Response->Content);
            self::assertStringContainsString('{closure}', $Response->Content);
            self::assertStringContainsString('DevelopmentErrorsTest.php', $Response->Content);
            self::assertStringNotContainsString(__DIR__, $Response->Content);
            self::assertStringNotContainsString(str_replace('\\', '/', __DIR__), $Response->Content);
            self::assertStringNotContainsString('private-trace-argument', $Response->Content);
            self::assertStringNotContainsString("\0", $Response->Content);
        }
    }

    public function testWarningsBecomeVisibleAndPreviousHandlerIsRestored(): void
    {
        $Root = sys_get_temp_dir() . '/ender-development-errors-' . bin2hex(random_bytes(6));
        mkdir($Root, 0700);
        $Previous = [$_SERVER, $_ENV];
        $Reporting = error_reporting();
        $Display = ini_get('display_errors');
        $Handler = static fn () => true;
        set_error_handler($Handler);
        try {
            $_SERVER['APP_ENV'] = 'dev';
            $_SERVER['APP_DEBUG'] = '1';
            $Request = new Request('GET', '/', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
            $Response = DevelopmentErrors::Run($Root, $Request, static function (): Response {
                trigger_error('synthetic private warning', E_USER_WARNING);
                return new Response('unreachable');
            });
            self::assertSame(500, $Response->StatusCode);
            self::assertStringContainsString('ErrorException', $Response->Content);
            self::assertStringNotContainsString('synthetic private warning', $Response->Content);
            self::assertSame($Reporting, error_reporting());
            self::assertSame($Display, ini_get('display_errors'));
            $Actual = set_error_handler($Handler);
            self::assertSame($Handler, $Actual);
            restore_error_handler();
            $Suppressed = DevelopmentErrors::Run($Root, $Request, static function (): Response {
                @trigger_error('intentionally suppressed', E_USER_WARNING);
                return new Response('ok');
            });
            self::assertSame('ok', $Suppressed->Content);
        } finally { restore_error_handler(); [$_SERVER, $_ENV] = $Previous; rmdir($Root); }
    }
}
