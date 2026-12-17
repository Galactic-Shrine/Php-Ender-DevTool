<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\ProfilePreferences;
use GalacticShrine\Ender\HttpFoundation\Request;
use PHPUnit\Framework\TestCase;

final class ProfilePreferencesTest extends TestCase {

    public function testThemeRoundTripAndLegacyCookie(): void {
        $Prefs = new ProfilePreferences('fixture');
        $Request = new Request('POST', '/_devtool/settings', ['host' => 'localhost', 'content-type' => 'application/x-www-form-urlencoded'],
            'history_limit=20&toolbar=1&width=fluid&theme=light&panel_sql=1');

        $Cookie = $Prefs->SettingsCookie($Request, 'save');
        self::assertNotNull($Cookie);
        $Pair = explode(';', $Cookie, 2)[0];
        self::assertStringEndsWith('=8.1.20.fluid.light', $Pair);

        $Get = new Request('GET', '/_devtool', ['host' => 'localhost', 'cookie' => $Pair]);
        $Read = $Prefs->Read($Get);
        self::assertSame('light', $Read['theme']);
        self::assertTrue($Read['fluid']);
        self::assertTrue($Read['panels']['sql']);
        self::assertSame(20, $Read['limit']);

        $Legacy = new Request('GET', '/_devtool', ['host' => 'localhost', 'cookie' => substr($Pair, 0, -6)]);
        self::assertSame('blue', $Prefs->Read($Legacy)['theme']);
        self::assertSame(20, $Prefs->Read($Legacy)['limit']);

        $Invalid = new Request('POST', '/_devtool/settings', ['host' => 'localhost', 'content-type' => 'application/x-www-form-urlencoded'],
            'history_limit=20&toolbar=1&width=fluid&theme=invalid');
        self::assertNull($Prefs->SettingsCookie($Invalid, 'save'));
        self::assertStringContainsString('Max-Age=0', $Prefs->SettingsCookie($Get, 'reset') ?? '');
    }
}
