<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\Application\Configuration;
use GalacticShrine\Ender\DevTool\{DashboardTemplates, DevToolLocale, VersionBadges, VersionCatalog};
use GalacticShrine\Odyssey\Environment\Environment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * [EN] Uses synthetic release lists, independent of any upstream service.
 * [FR] Utilise des listes de versions fictives indépendantes de tout service distant.
 */
final class VersionCatalogTest extends TestCase {

    private function Load(mixed $Source, string $Environment = 'dev', bool $Toolbar = true): array {

        return VersionCatalog::FromConfiguration(new Configuration([
            'devtool' => ['version_catalog' => $Source, 'toolbar' => $Toolbar],
        ], __DIR__, $Environment));
    }

    /**
     * [EN] Stable patches are ordered numerically and scoped to the installed package and series.
     * [FR] Les correctifs stables sont triés numériquement par paquet et série installés.
     */
    #[Test]
    public function TestSeriesAndPackageIdentity(): void {

        $Catalog = $this->Load('Fixtures/Versions.json');
        self::assertSame($Catalog, $this->Load('%project_dir%/Fixtures/Versions.json'));
        self::assertSame($Catalog, $this->Load($Catalog));
        $Badges = VersionBadges::Build('8.4.8', 'v1.0.2', '0.1.1', $Catalog);
        self::assertSame(['8.4.12', 'v1.0.10', '0.1.4'], array_column($Badges, 'latest_patch'));

        $Fallback = VersionBadges::Build('8.5.0', '1.0.2', null, $Catalog, 'ender/application');
        self::assertSame(['PHP', 'Ender Application'], array_column($Fallback, 'label'));
        self::assertSame([null, '1.0.8'], array_column($Fallback, 'latest_patch'));
        self::assertSame([null, null, null], array_column(
            VersionBadges::Build('8.4.12', '1.0.11', '0.1.4', $Catalog), 'latest_patch',
        ));
    }

    /**
     * [EN] Renders the real toolbar without Odyssey package metadata.
     * [FR] Affiche la barre réelle sans métadonnées du paquet Odyssey.
     */
    #[Test]
    public function TestNoOdysseyBadgeWithoutInstalledVersion(): void {

        $Views = new Environment(new DashboardTemplates());
        $Html = $Views->Render('toolbar.odyssey', DevToolLocale::Read('en') + [
            'theme' => 'blue',
            'prefix' => '/_devtool',
            'panels' => ['request' => true, 'timeline' => false, 'route' => false, 'sql' => false, 'exceptions' => false],
            'versions' => VersionBadges::Build(null, 'dev-main', null, $this->Load('Fixtures/Versions.json')),
            'profile' => [
                'token' => 'demo', 'status_class' => 'dt-ok', 'status' => 200, 'method' => 'GET',
                'duration_display' => '1', 'memory_display' => '1', 'sql_count' => 0, 'exception_count' => 0,
            ],
        ]);
        self::assertSame(1, substr_count($Html, 'class="dt-badge dt-version"'));
        self::assertStringContainsString('Ender dev-main</span>', $Html);
        self::assertStringNotContainsString('Odyssey TE', $Html);
        self::assertStringNotContainsString('PHP', $Html);
        self::assertStringNotContainsString('dt-patch', $Html);
        self::assertStringContainsString('href="/_devtool/demo/request"', $Html);
        self::assertStringNotContainsString('/demo/timeline', $Html);
        self::assertStringNotContainsString('/demo/route', $Html);
        self::assertStringNotContainsString('/demo/sql', $Html);
        self::assertStringNotContainsString('/demo/exceptions', $Html);
    }

    /**
     * [EN] No inferred support or upgrade status for non-stable installs.
     * [FR] Aucun statut de support ou de mise à jour déduit pour les installations non stables.
     */
    #[Test]
    public function TestUnknownAndPrereleaseVersionsAreOnlyDisplayed(): void {

        $Catalog = $this->Load('Fixtures/Versions.json');
        foreach (['dev-main', '1.0.x-dev', '1.0.0-alpha.18', '1.0.1-RC1', '1.0', '1.0.01'] as $Installed) {
            $Badges = VersionBadges::Build('8.4.1-dev', $Installed, 'dev-feature', $Catalog);
            self::assertSame(['8.4.1-dev', $Installed, 'dev-feature'], array_column($Badges, 'version'));
            self::assertSame([null, null, null], array_column($Badges, 'latest_patch'));
        }
    }

    /**
     * [EN] An invalid snapshot cannot supply even a partially valid update.
     * [FR] Un instantané invalide ne fournit aucun correctif, même partiellement valide.
     */
    #[Test]
    public function TestInvalidSnapshotsAreDiscarded(): void {

        self::assertSame([], $this->Load('Fixtures/InvalidVersions.json'));
        foreach ([
            '{', '[]', 'null', '{"schema":2,"packages":{"php":["8.4.3"]}}',
            '{"schema":1,"packages":{"php":"8.4.3"}}',
            '{"schema":1,"packages":{"php":["8.4.3","8.4.3"]}}',
            '{"schema":1,"packages":{"php":["8.4.3"],"bad name":["1.0.2"]}}',
            '{"schema":1,"packages":{"php":["8.4.3"],"ender/application":[]}}',
            '{"schema":1,"packages":{"php":["<script>"]}}',
            '{"schema":1,"packages":{"php":["8.4.3"]},"unexpected":true}',
            str_repeat(' ', 1_048_576) . '{"schema":1,"packages":{"php":["8.4.3"]}}',
        ] as $Invalid) {
            self::assertSame([], VersionCatalog::Decode($Invalid));
        }
    }

    /**
     * [EN] Sources must be local project files and are used only for the development toolbar.
     * [FR] Seule la barre de développement peut consulter un fichier local du projet.
     */
    #[Test]
    public function TestOptionalSourceIsBoundedToTheProject(): void {

        foreach ([
            'absent.json', 'Fixtures/../Fixtures/Versions.json', 'file://' . __DIR__ . '/Fixtures/Versions.json',
            'php://memory', '//example.invalid/shared/versions.json', 'C:\outside\versions.json',
            '%env(ENDER_DEVTOOL_UNDEFINED_CATALOG_TEST)%', '', false,
        ] as $Invalid) {
            self::assertSame([], $this->Load($Invalid));
        }
        self::assertSame([], $this->Load('Fixtures/Versions.json', 'prod'));
        self::assertSame([], $this->Load('Fixtures/Versions.json', 'test'));
        self::assertSame([], $this->Load('Fixtures/Versions.json', 'dev', false));
    }
}
