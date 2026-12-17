<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Odyssey\Loader\{FilesystemLoader, LoaderInterface};

/**
 * [EN] Keep Odyssey's directory boundary for both historical and PascalCase package paths.
 * [FR] Conserve le confinement Odyssey pour les chemins historiques et les dossiers en PascalCase.
 */
final readonly class DashboardTemplates implements LoaderInterface {

    private FilesystemLoader $Current;
    private FilesystemLoader $Legacy;

    public function __construct() {

        $Root = dirname(__DIR__);
        $Current = $Root . '/Templates';
        $Legacy = $Root . '/templates';
        $this->Current = new FilesystemLoader(is_dir($Current) ? $Current : $Legacy);
        $this->Legacy = is_file($Current . '/layout.odyssey') ? $this->Current : new FilesystemLoader($Legacy);
    }

    public function GetSource(string $Name): string {

        if ($Name === 'settings.odyssey' || str_starts_with($Name, 'Panels/')) {
            return $this->Current->GetSource($Name);
        }

        if ($Name === 'components/spans.odyssey' && is_file(dirname(__DIR__) . '/Templates/Components/spans.odyssey')) {
            return $this->Current->GetSource('Components/spans.odyssey');
        }

        return $this->Legacy->GetSource($Name);
    }
}
