<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\DevelopmentErrors;
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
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
