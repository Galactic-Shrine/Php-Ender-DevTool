<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\MiddlewareInterface;
use GalacticShrine\Ender\HttpKernel\RequestHandlerInterface;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\FilesystemLoader;

/** Routing and view models only. Every HTML view, including the toolbar, is rendered by OdysseyTE. */
final readonly class Dashboard implements MiddlewareInterface
{
    private Environment $Templates;

    /**
     * [EN] Uses the project's renderer or the local views supplied with DevTool.
     * [FR] Utilise le moteur du projet ou les vues locales fournies par DevTool.
     *
     * @param array<string, list<string>> $VersionCatalog
     */
    public function __construct(
        private ProfileRepository $Profiles,
        private string $Environment,
        private string $Prefix,
        ?Environment $Templates = null,
        private array $VersionCatalog = [],
    ) {

        $Root = dirname(__DIR__);
        $this->Templates = $Templates ?? new Environment(new FilesystemLoader(
            is_dir($Root . '/Templates') ? $Root . '/Templates' : $Root . '/templates',
        ));
    }

    public function Process(Request $Request, RequestHandlerInterface $Handler): Response
    {
        if ($Request->Path !== $this->Prefix && !str_starts_with($Request->Path, $this->Prefix . '/')) { return $Handler->Handle($Request); }
        if (!Access::Allowed($Request, $this->Environment)) { return $this->Response('Not Found', 404, 'text/plain'); }
        if (!in_array($Request->Method, ['GET', 'HEAD'], true)) { return $this->Response('Method Not Allowed', 405, 'text/plain')->WithHeader('allow', 'GET, HEAD'); }
        if ($Request->Path === $this->Prefix . '/assets.css') {
            return $this->Response(file_get_contents(dirname(__DIR__) . '/assets/devtool.css'), 200, 'text/css');
        }
        try {
            if ($Request->Path === $this->Prefix || $Request->Path === $this->Prefix . '/') {
                $Filter = $Request->QueryParameter('q', '');
                $Filter = is_string($Filter) ? substr($Filter, 0, 100) : '';
                $Profiles = array_filter($this->Profiles->Recent(), static fn ($P) => $Filter === '' || stripos($P['path'], $Filter) !== false
                    || $P['method'] === strtoupper($Filter) || (string)$P['status'] === $Filter);
                return $this->View('history.odyssey', 'Historique', ['profiles' => array_values(array_map($this->ProfileView(...), $Profiles)), 'filter' => $Filter]);
            }
            $Token = substr($Request->Path, strlen($this->Prefix) + 1);
            $Profile = $this->Profiles->Find($Token);
            if ($Profile === null) { return $this->View('missing.odyssey', 'Profil absent', [], 404); }
            $View = $this->ProfileView($Profile);
            return $this->View('profile.odyssey', $Profile['method'] . ' ' . $Profile['path'], ['detail' => true, 'profile' => $View, 'php_version' => $Profile['php'],
                'sql' => ['rows' => array_values(array_filter($View['spans'], static fn ($S) => $S['category'] === 'sql')), 'empty' => 'Aucune requête SQL collectée. Le bridge Doctrine est optionnel.'],
                'custom' => ['rows' => array_values(array_filter($View['spans'], static fn ($S) => $S['category'] !== 'sql')), 'empty' => 'Aucune mesure personnalisée pour cette requête.']]);
        } catch (\Throwable) { return $this->Response('DevTool rendering or storage unavailable.', 503, 'text/plain'); }
    }

    private function View(string $Template, string $Title, array $Context = [], int $Status = 200): Response
    {
        return $this->Response($this->Templates->Render($Template, array_replace(
            ['title' => $Title, 'prefix' => $this->Prefix, 'php_version' => PHP_VERSION, 'detail' => false, 'installed_versions' => VersionBadges::Read()], $Context)), $Status);
    }

    private function ProfileView(array $P): array
    {
        $P['status_class'] = $P['status'] >= 400 ? 'dt-error' : 'dt-ok';
        $P['duration_display'] = number_format($P['duration_ms'], 2);
        $P['memory_display'] = number_format($P['memory_bytes'] / 1048576, 1);
        $P['time_display'] = gmdate('H:i:s', $P['created_at']) . ' UTC';
        $P['sql_count'] = self::SqlCount($P);
        $P['exception_count'] = count($P['exceptions']);
        $P['request']['content_type_display'] = $P['request']['content_type'] ?: 'Non renseigné';
        $P['request']['query_keys_display'] = implode(', ', $P['request']['query_keys']) ?: 'Aucune';
        $P['route_json'] = json_encode($P['route'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ($P['spans'] as &$Span) { $Span['duration_display'] = number_format($Span['duration_ms'], 3); }
        unset($Span);
        foreach ($P['exceptions'] as &$Error) {
            $Error['trace_json'] = json_encode($Error['trace'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        unset($Error);
        return $P;
    }

    private function Response(string $Body, int $Status = 200, string $Type = 'text/html'): Response
    {
        return new Response($Body, $Status, ['content-type' => $Type . '; charset=UTF-8', 'cache-control' => 'private, no-store',
            'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer', 'x-frame-options' => 'DENY',
            'content-security-policy' => "default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"]);
    }

    public static function SqlCount(array $P): int { return count(array_filter($P['spans'], static fn ($S) => $S['category'] === 'sql')); }
    /**
     * [EN] Renders installed versions and optional patch comparisons in development only.
     * [FR] Affiche les versions installées et les correctifs éventuels en développement uniquement.
     */
    public function Toolbar(array $P): string {

        if ($this->Environment !== 'dev') {
            return '';
        }

        return $this->Templates->Render('toolbar.odyssey', [
            'prefix' => $this->Prefix,
            'profile' => $this->ProfileView($P),
            'versions' => VersionBadges::Read($this->VersionCatalog),
        ]);
    }
}
