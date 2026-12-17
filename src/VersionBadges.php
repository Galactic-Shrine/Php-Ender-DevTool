<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool;

use Composer\InstalledVersions;

/**
 * [EN] Builds version badges using local runtime and release data only.
 * [FR] Construit les badges de version à partir de données locales uniquement.
 */
final class VersionBadges {
    /**
     * [EN] The compact bar shows packages only. PHP belongs to the profiler environment.
     * [FR] La barre compacte affiche les paquets. PHP figure dans l’environnement du profileur.
     *
     * @param array<string, list<string>> $Catalog [EN] Releases by package.
     *                                            [FR] Versions par paquet.
     * @return list<array{label: string, version: string, latest_patch: ?string}> [EN] Version badges.
     *                                                                           [FR] Badges de version.
     */
    public static function Read(array $Catalog = []): array {
        $Versions = self::Capture();
        return self::Build(null, $Versions['ender'], $Versions['odyssey'], $Catalog, $Versions['ender_package']);
    }

    /** @return array{ender: ?string, odyssey: ?string, ender_package: string} */
    public static function Capture(): array {
        $Ender = self::Installed('ender/framework');
        $EnderPackage = $Ender === null ? 'ender/application' : 'ender/framework';
        return ['ender' => $Ender ?? self::Installed($EnderPackage), 'odyssey' => self::Installed('galactic-shrine/odyssey'), 'ender_package' => $EnderPackage];
    }

    /**
     * @param ?string $Php [EN] Optional runtime for callers building a full inventory.
     *                     [FR] Version facultative pour les appels qui demandent un inventaire complet.
     * @param ?string $Ender [EN] Installed Ender version.
     *                       [FR] Version Ender installée.
     * @param ?string $Odyssey [EN] Installed Odyssey version.
     *                         [FR] Version Odyssey installée.
     * @param array<string, list<string>> $Catalog [EN] Releases by package.
     *                                            [FR] Versions par paquet.
     * @param string $EnderPackage [EN] Source of the Ender version.
     *                             [FR] Source de la version Ender.
     * @return list<array{label: string, version: string, latest_patch: ?string}> [EN] Version badges.
     *                                                                           [FR] Badges de version.
     */
    public static function Build(?string $Php, ?string $Ender, ?string $Odyssey, array $Catalog = [], string $EnderPackage = 'ender/framework'): array {
        $Badges = [];
        foreach ([
            ['php', 'PHP', $Php],
            [$EnderPackage, $EnderPackage === 'ender/application' ? 'Ender Application' : 'Ender', $Ender],
            ['galactic-shrine/odyssey', 'Odyssey TE', $Odyssey],
        ] as [$Package, $Label, $Version]) {
            if ($Version === null || $Version === '') {
                continue;
            }

            $Candidates = $Catalog[$Package] ?? [];
            $Badges[] = [
                'label' => $Label,
                'version' => $Version,
                'latest_patch' => self::LatestPatch($Version, is_array($Candidates) ? $Candidates : []),
            ];
        }

        return $Badges;
    }

    /**
     * @param string $Package [EN] Composer package name.
     *                        [FR] Nom du paquet Composer.
     * @return ?string [EN] Installed version, if known.
     *                 [FR] Version installée, si connue.
     */
    private static function Installed(string $Package): ?string {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled($Package)) {
            return null;
        }

        return InstalledVersions::getPrettyVersion($Package);
    }

    /**
     * @param string $Version [EN] Installed version.
     *                        [FR] Version installée.
     * @param array<mixed> $Candidates [EN] Available releases.
     *                                 [FR] Versions disponibles.
     * @return ?string [EN] Newer stable patch from the same series.
     *                 [FR] Correctif stable plus récent de la même série.
     */
    private static function LatestPatch(string $Version, array $Candidates): ?string {
        $Pattern = '/\Av?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z/D';
        if (preg_match($Pattern, $Version, $Current) !== 1) {
            return null;
        }

        $Latest = null;
        $LatestPatch = $Current[3];
        foreach ($Candidates as $Candidate) {
            if (!is_string($Candidate) || preg_match($Pattern, $Candidate, $Release) !== 1
                || $Release[1] !== $Current[1] || $Release[2] !== $Current[2] || strnatcmp($Release[3], $LatestPatch) <= 0) {
                continue;
            }

            $LatestPatch = $Release[3];
            $Latest = $Candidate;
        }

        return $Latest;
    }
}
