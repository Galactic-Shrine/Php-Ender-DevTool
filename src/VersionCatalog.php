<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\Application\Configuration;

/**
 * [EN] Reads the optional release snapshot once when the development module is registered.
 * [FR] Lit l’instantané facultatif des versions à l’enregistrement du module de développement.
 */
final class VersionCatalog {

    private const int MaxBytes = 1_048_576;
    private const string Package = '~\A(?:php|[a-z0-9]+(?:[._-][a-z0-9]+)*/[a-z0-9]+(?:[._-][a-z0-9]+)*)\z~D';
    private const string Release = '~\Av?(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z~D';

    /**
     * [EN] Preserves inline lists. A project-relative snapshot also works with a fixed SQL schema.
     * [FR] Conserve les listes intégrées. Un instantané relatif au projet convient aussi au schéma SQL fixe.
     *
     * @return array<string, list<string>>
     */
    public static function FromConfiguration(Configuration $Configuration): array {

        if ($Configuration->Environment !== 'dev' || $Configuration->Get('devtool.toolbar', true) !== true) {
            return [];
        }

        try {
            $Source = $Configuration->Get('devtool.version_catalog');
        } catch (\RuntimeException) {
            return [];
        }

        if (is_array($Source)) {
            return $Source;
        }

        if ($Source === null) {
            $Source = $_SERVER['ENDER_DEVTOOL_VERSION_CATALOG'] ?? $_ENV['ENDER_DEVTOOL_VERSION_CATALOG']
                ?? getenv('ENDER_DEVTOOL_VERSION_CATALOG');
            if ($Source === false) {
                $Source = 'var/devtool/versions.json';
            }
        }

        if (!is_string($Source) || $Source === '') {
            return [];
        }

        $Path = self::LocalPath($Configuration->ProjectDirectory, $Source);
        if ($Path === null || !is_file($Path) || !is_readable($Path)) {
            return [];
        }

        // [EN] A concurrent replacement can make the optional file disappear after the checks.
        // [FR] Un remplacement concurrent peut faire disparaître le fichier après les vérifications.
        $Json = @file_get_contents($Path, length: self::MaxBytes + 1);

        return is_string($Json) ? self::Decode($Json) : [];
    }

    /**
     * [EN] Rejects wrappers, network paths and links before reading a file inside the project.
     * [FR] Écarte les protocoles, chemins réseau et liens avant toute lecture dans le projet.
     */
    private static function LocalPath(string $Directory, string $Source): ?string {

        $Root = rtrim(str_replace('\\', '/', $Directory), '/');
        $Relative = str_replace('\\', '/', $Source);
        if ($Root === '' || str_starts_with($Root, '//') || str_contains($Root, '://')) {
            return null;
        }
        if (str_starts_with($Relative, $Root . '/')) {
            $Relative = substr($Relative, strlen($Root) + 1);
        }
        if (!str_ends_with($Relative, '.json') || preg_match('~[:\x00-\x1f]~', $Relative)) {
            return null;
        }

        $Path = $Root;
        foreach (explode('/', $Relative) as $Part) {
            if ($Part === '' || $Part === '.' || $Part === '..' || rtrim($Part, ' .') !== $Part) {
                return null;
            }

            $Path .= '/' . $Part;
            if (is_link($Path)) {
                return null;
            }
        }

        return $Path;
    }

    /**
     * [EN] Accepts a complete v1 snapshot or discards it entirely, without using partial results.
     * [FR] Accepte un instantané v1 complet ou l’écarte intégralement, sans résultat partiel.
     *
     * @return array<string, list<string>>
     */
    public static function Decode(string $Json): array {

        if (strlen($Json) > self::MaxBytes) {
            return [];
        }

        try {
            $Data = json_decode($Json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_object($Data) || ($Data->schema ?? null) !== 1 || !is_object($Data->packages ?? null)
            || count((array) $Data) !== 2) {
            return [];
        }

        $Catalog = [];
        foreach ($Data->packages as $Name => $Versions) {
            if (preg_match(self::Package, $Name) !== 1 || !is_array($Versions) || $Versions === []) {
                return [];
            }

            $Seen = [];
            foreach ($Versions as $Version) {
                if (!is_string($Version) || strlen($Version) > 128 || preg_match(self::Release, $Version) !== 1
                    || isset($Seen[$Version])) {
                    return [];
                }
                $Seen[$Version] = true;
            }
            $Catalog[$Name] = $Versions;
        }

        return $Catalog;
    }
}
