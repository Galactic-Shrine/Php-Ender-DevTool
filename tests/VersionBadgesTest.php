<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\DevTool\VersionBadges;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * [EN] Verifies version badges and stable patch selection.
 * [FR] Vérifie les badges et le choix des correctifs stables.
 */
final class VersionBadgesTest extends TestCase {
    /**
     * [EN] Displays installed versions and skips missing or unrelated releases.
     * [FR] Affiche les versions installées et ignore les versions hors série.
     */
    #[Test]
    public function TestInstalledVersionsAndStablePatches(): void {
        self::assertSame([
            ['label' => 'PHP', 'version' => '8.4.2', 'latest_patch' => '8.4.5'],
            ['label' => 'Ender', 'version' => 'v1.0.2', 'latest_patch' => 'v1.0.5'],
        ], VersionBadges::Build('8.4.2', 'v1.0.2', null, [
            'php' => ['8.5.0', '8.4.5', '8.4.9-RC1', '8.4.4'],
            'ender/framework' => ['v1.1.0', 'v1.0.2', 'v1.0.5'],
            'galactic-shrine/odyssey' => ['v1.0.9'],
        ]));

        $Badges = VersionBadges::Build('8.5.10', null, '0.1.0-alpha.3', [
            'galactic-shrine/odyssey' => ['0.1.5'],
        ]);
        self::assertSame(['label' => 'Odyssey TE', 'version' => '0.1.0-alpha.3', 'latest_patch' => null], $Badges[1]);
    }
}
