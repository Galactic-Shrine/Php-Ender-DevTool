<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\{ProfileCharts, Recorder};
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\OdysseyBridge\OdysseyTemplateEngine;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\ArrayLoader;
use PHPUnit\Framework\TestCase;

final class ProfileChartsTest extends TestCase
{
    public function testRealOffsetsAndNestedOdysseyRender(): void
    {
        $Request = new Request('GET', '/');
        $Recorder = new Recorder();
        $Router = new Router();
        $Kernel = new HttpKernel($Router);
        $Views = new Environment(new ArrayLoader(['home' => 'Ender']));
        if (!method_exists($Kernel, 'SetTimingObserver')) {
            $Recorder->Start($Request);
            $Response = $Recorder->MeasurePhase('controller', static fn () => new Response(
                $Recorder->MeasurePhase('odyssey', static fn () => $Views->Render('home'), 'home'),
            ), 'Controller::Home');
            $Profile = $Recorder->Finish($Response, true);
            self::assertSame('Ender', $Response->Content);
            $Spans = array_column($Profile['spans'], null, 'category');
            self::assertSame(['odyssey', 'controller', 'phase'], array_keys($Spans));
            self::assertSame('home', $Spans['odyssey']['label']);
            self::assertLessThanOrEqual($Spans['odyssey']['start_ms'], $Spans['controller']['start_ms']);
            self::assertLessThanOrEqual($Spans['phase']['duration_ms'], $Spans['controller']['duration_ms']);
            self::assertCount(3, ProfileCharts::Timeline($Profile['spans'], $Profile['duration_ms']));
            return;
        }
        $Kernel->SetTimingObserver($Recorder->MeasurePhase(...));
        $Adapter = new OdysseyTemplateEngine($Views, $Kernel->MeasureOperation(...));
        $Router->Add(['GET'], '/', static function () use ($Recorder, $Adapter): Response {
            $Recorder->Measure('sql', 'SELECT id FROM example WHERE id = ?', static fn () => null, 'cms');
            return new Response($Adapter->Render('home'));
        }, 'home_route');
        $Recorder->Start($Request);
        $Response = $Kernel->Handle($Request);
        self::assertSame('Ender', $Response->Content);
        $Profile = $Recorder->Finish($Response);
        $Spans = array_column($Profile['spans'], null, 'category');
        self::assertSame(['routing', 'sql', 'odyssey', 'controller'], array_keys($Spans));
        self::assertSame('home_route · /', $Spans['routing']['label']);
        self::assertSame('home', $Spans['odyssey']['label']);
        self::assertSame('Gestionnaire anonyme', $Spans['controller']['label']);
        self::assertSame('cms > Gestionnaire anonyme', $Spans['sql']['source']);
        self::assertLessThanOrEqual($Spans['odyssey']['start_ms'], $Spans['controller']['start_ms']);
        self::assertLessThanOrEqual($Spans['controller']['duration_ms'], $Spans['odyssey']['duration_ms']);
        self::assertCount(4, ProfileCharts::Timeline($Profile['spans'], $Profile['duration_ms']));
    }

    public function testGroupingUsesRedactedLabelsAndLegacyHasNoArtificialOffsets(): void
    {
        $Recorder = new Recorder();
        $Recorder->Start(new Request('GET', '/'));
        $First = Recorder::SqlLabel("SELECT * FROM users WHERE name = 'private-test-secret'");
        $Second = Recorder::SqlLabel("SELECT * FROM users WHERE name = 'another-secret'");
        self::assertSame($First, $Second);
        $Recorder->Span('sql', $First, 2.5, true);
        $Recorder->Span('sql', $Second, 4.0, false);
        $Recorder->Span('sql', 'SELECT DISTINCT id FROM users', 1.0, true);
        $Profile = $Recorder->Finish(new Response(''));
        $Chart = ProfileCharts::Sql($Profile['spans']);
        self::assertSame([], ProfileCharts::Timeline($Profile['spans'], $Profile['duration_ms']));
        self::assertSame('7.500', $Chart['total_display']);
        self::assertSame(2, $Chart['rows'][0]['count']);
        self::assertSame(1, $Chart['rows'][0]['errors']);
        self::assertSame('4.000', $Chart['rows'][0]['peak_display']);
        self::assertStringNotContainsString('secret', json_encode($Chart, JSON_THROW_ON_ERROR));
    }
}
