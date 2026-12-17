<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\{Dashboard, DevToolLocale, ProfileRepository};
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\HttpKernel\RequestHandlerInterface;
use GalacticShrine\Translation\Contracts\TranslatorInterface;
use PHPUnit\Framework\TestCase;

final class DevToolLocaleTest extends TestCase {
    public function testCatalogsShareOneCompleteSetOfUIKeys(): void {
        $English = DevToolLocale::Read('en')['labels'];
        foreach (['es', 'fr', 'it', 'ja', 'pt'] as $Language) {
            $Catalog = DevToolLocale::Read($Language);
            self::assertSame($Language, $Catalog['lang']);
            self::assertSame(array_keys($English), array_keys($Catalog['labels']));
            self::assertNotSame($English['credit'], $Catalog['labels']['credit']);
            self::assertNotContains('', $Catalog['labels']);
        }
        self::assertSame($English, DevToolLocale::Read('unsupported')['labels']);
        self::assertSame('pt', DevToolLocale::Read('pt-BR')['lang']);
    }

    public function testSettingsFollowHostLocaleAndRetainBundledFallbacks(): void {
        $Locale = 'fr';
        $Storage = new ProfileRepository(static fn () => throw new \LogicException('No storage needed'), 'devtool.test');
        $Translator = new class implements TranslatorInterface {
            public function Translate(string $Key, array $Parameters = [], ?string $Locale = null, string $Domain = 'messages'): string {
                return $Locale === 'en' && $Domain === 'devtool' && $Key === 'ender.devtool.ui.site_return' ? 'Open the host site' : $Key;
            }
        };
        $Dashboard = new Dashboard($Storage, 'dev', '/_devtool',
            Locale: static function () use (&$Locale): string { return $Locale; },
            Translator: static fn () => $Translator,
        );
        $Handler = new class implements RequestHandlerInterface {
            public function Handle(Request $Request): Response { return new Response('Fallback', 404); }
        };
        $Request = new Request('GET', '/_devtool/settings', ['host' => 'localhost'], Attributes: ['client_ip' => '127.0.0.1']);
        $French = $Dashboard->Process($Request, $Handler);
        self::assertSame(200, $French->StatusCode);
        self::assertSame('fr', $French->Header('content-language'));
        self::assertStringContainsString('Retour au site', $French->Content);
        self::assertStringContainsString('Bleu Ender (par défaut)', $French->Content);
        $Locale = 'en';
        $English = $Dashboard->Process($Request, $Handler);
        self::assertSame(200, $English->StatusCode);
        self::assertSame('en', $English->Header('content-language'));
        self::assertStringContainsString('Open the host site', $English->Content);
        self::assertStringContainsString('Ender blue (default)', $English->Content);
        self::assertStringNotContainsString('Retour au site', $English->Content);
    }
}
