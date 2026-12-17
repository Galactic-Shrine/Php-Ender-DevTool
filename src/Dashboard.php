<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\MiddlewareInterface;
use GalacticShrine\Ender\HttpKernel\RequestHandlerInterface;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Translation\Contracts\TranslatorInterface;

/** Routing and view models only. Every HTML view, including the toolbar, is rendered by OdysseyTE. */
final readonly class Dashboard implements MiddlewareInterface
{
    private const array PANELS = [
        '' => ['overview', 'profile.odyssey'],
        'request' => ['request_response', 'Panels/Request.odyssey'],
        'timeline' => ['performance', 'Panels/Timeline.odyssey'],
        'route' => ['routing', 'Panels/Route.odyssey'],
        'sql' => ['sql_queries', 'Panels/Sql.odyssey'],
        'exceptions' => ['exceptions', 'Panels/Exceptions.odyssey'],
        'environment' => ['environment', 'Panels/Environment.odyssey'],
    ];

    private Environment $Templates;
    private ProfilePreferences $Preferences;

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
        ?ProfilePreferences $Preferences = null,
        private ?\Closure $Locale = null,
        private ?\Closure $Translator = null,
    ) {

        $this->Preferences = $Preferences ?? new ProfilePreferences($Prefix);
        $this->Templates = $Templates ?? new Environment(new DashboardTemplates());
    }

    public function Process(Request $Request, RequestHandlerInterface $Handler): Response
    {
        if ($Request->Path !== $this->Prefix && !str_starts_with($Request->Path, $this->Prefix . '/')) { return $Handler->Handle($Request); }
        if (!Access::Allowed($Request, $this->Environment)) { return $this->Response('Not Found', 404, 'text/plain'); }
        if ($Request->Path === $this->Prefix . '/settings') { return $this->Settings($Request); }
        if (!in_array($Request->Method, ['GET', 'HEAD'], true)) {
            return $this->Response($this->Ui([])['labels']['method_not_allowed'], 405, 'text/plain')->WithHeader('allow', 'GET, HEAD');
        }
        if ($Request->Path === $this->Prefix . '/assets.css') {
            return $this->Response(file_get_contents(dirname(__DIR__) . '/assets/devtool.css'), 200, 'text/css');
        }
        $Icon = match ($Request->Path) {
            $this->Prefix . '/ender-icon.png' => 'ender-icon.png',
            $this->Prefix . '/ender-logo.png' => 'ender-logo.png',
            $this->Prefix . '/odyssey-logo.png' => 'odyssey-logo.png',
            default => null,
        };
        if ($Icon !== null) {
            $File = dirname(__DIR__) . '/assets/' . $Icon;
            $Content = is_file($File) ? file_get_contents($File) : false;
            return $Content === false ? $this->Response('Not Found', 404, 'text/plain')
                : $this->Response($Content, 200, 'image/png')->WithHeader('content-type', 'image/png');
        }
        if ($Request->Path === $this->Prefix . '/timeline.js') {
            $File = dirname(__DIR__) . '/assets/devtool-timeline.min.js';
            if (!is_file($File)) { return $this->Response('Not Found', 404, 'text/plain'); }
            $Content = file_get_contents($File);
            return $Content === false ? $this->Response('Not Found', 404, 'text/plain')
                : $this->Response($Content, 200, 'text/javascript');
        }
        try {
            $Preferences = $this->Preferences->Read($Request);
            $Ui = $this->Ui($Preferences);
            $Labels = $Ui['labels'];
            if ($Request->Path === $this->Prefix || $Request->Path === $this->Prefix . '/') {
                $Filter = $Request->QueryParameter('q', '');
                $Filter = is_string($Filter) ? substr($Filter, 0, 100) : '';
                $Profiles = array_filter($this->Profiles->Recent(), static fn ($P) => $Filter === '' || stripos($P['path'], $Filter) !== false
                    || $P['method'] === strtoupper($Filter) || (string)$P['status'] === $Filter);
                if ($Preferences['limit'] > 0) { $Profiles = array_slice($Profiles, 0, $Preferences['limit']); }
                return $this->View('history.odyssey', $Labels['history'], $Ui + [
                    'profiles' => array_values(array_map(fn (array $Profile) => $this->ProfileView($Profile, $Labels), $Profiles)),
                    'filter' => $Filter, 'panels' => $Preferences['panels'],
                ]);
            }
            $Path = substr($Request->Path, strlen($this->Prefix) + 1);
            if (!preg_match('/\A([a-f0-9]{32})(?:\/([a-z]+))?\z/D', $Path, $Match)) {
                return $this->View('missing.odyssey', $Labels['profile_missing'], $Ui, 404);
            }

            $Panel = $Match[2] ?? '';
            $Panels = $Preferences['panels'];
            if (!isset(self::PANELS[$Panel]) || !($Panels[$Panel] ?? true)) {
                return $this->View('missing.odyssey', $Labels['panel_unavailable'], $Ui + ['missing_panel' => true], 404);
            }

            $Profile = $this->Profiles->Find($Match[1]);
            if ($Profile === null) {
                return $this->View('missing.odyssey', $Labels['profile_missing'], $Ui, 404);
            }

            return $this->ProfilePage($Profile, $Panel, $Panels, $Ui);
        } catch (\Throwable) {
            return $this->Response($Labels['devtool_unavailable'] ?? 'DevTool rendering or storage unavailable.', 503, 'text/plain');
        }
    }

    /**
     * [EN] Build only the selected panel from the saved profile. Never replay the original request.
     * [FR] Prépare uniquement la rubrique choisie à partir du profil, sans rejouer la requête.
     */
    private function ProfilePage(array $Profile, string $Panel, array $Panels, array $Ui): Response {
        $Labels = $Ui['labels'];
        [$LabelKey, $Template] = self::PANELS[$Panel];
        $Label = $Labels[$LabelKey];
        $Base = $this->Prefix . '/' . $Profile['token'];
        $Navigation = [];
        foreach (self::PANELS as $Key => [$Name]) {
            if ($Panels[$Key] ?? true) {
                $Navigation[] = [
                    'url' => $Key === '' ? $Base : $Base . '/' . $Key,
                    'id' => $Key ?: 'overview', 'label' => $Labels[$Name], 'current' => $Key === $Panel,
                ];
            }
        }

        $View = $this->ProfileView($Profile, $Labels);
        $Context = $Ui + [
            'detail' => true, 'profile' => $View, 'panels' => $Panels, 'navigation' => $Navigation,
            'panel_title' => $Label, 'base' => $Base, 'php_version' => $Profile['php'],
            'settings_url' => $this->Prefix . '/settings?' . http_build_query(['profile' => $Profile['token'], 'panel' => $Panel]),
        ];
        $Spans = $View['spans'];
        if ($Panel === '') {
            $Versions = $Profile['versions'] ?? null;
            $Context['captured_versions'] = [
                ['label' => 'Ender', 'version' => $Versions['ender'] ?? $Labels['not_collected'], 'logo' => 'ender-logo.png'],
            ];
            if ($Versions === null || $Versions['odyssey'] !== null) {
                $Context['captured_versions'][] =
                    ['label' => 'Odyssey TE', 'version' => $Versions['odyssey'] ?? $Labels['not_collected'], 'logo' => 'odyssey-logo.png'];
            }
        }
        if ($Panel === 'environment') {
            $Context['installed_versions'] = VersionBadges::Read();
            $Context['runtime_settings'] = [
                ['label' => $Labels['mode'], 'value' => $this->Environment],
                ['label' => $Labels['php_interface'], 'value' => PHP_SAPI],
                ['label' => $Labels['timezone'], 'value' => date_default_timezone_get()],
                ['label' => $Labels['memory_limit'], 'value' => (string) ini_get('memory_limit')],
                ['label' => $Labels['max_execution'], 'value' => (string) ini_get('max_execution_time')],
            ];
        }
        if ($Panel === 'timeline') {
            $Timeline = ProfileCharts::Timeline($Spans, $View['duration_ms'], $Labels);
            $Context['timeline'] = $Timeline;
            $Context['timeline_duration'] = $View['duration_ms'];
            $Context['timeline_interactive'] = $Timeline !== [] && is_file(dirname(__DIR__) . '/assets/devtool-timeline.min.js');
            $Context['untimed'] = ['labels' => $Labels, 'rows' => array_values(array_filter($Spans, static fn ($Span) =>
                !isset($Span['start_ms']) && in_array($Span['category'], ['phase', 'routing', 'controller', 'odyssey', 'sql'], true)))];
            $Context['custom'] = [
                'labels' => $Labels, 'rows' => array_values(array_filter($Spans, static fn ($Span) =>
                    !in_array($Span['category'], ['sql', 'phase', 'routing', 'controller', 'odyssey'], true))),
                'empty' => $Labels['no_custom'],
            ];
        } elseif ($Panel === 'sql') {
            $Context['sql_chart'] = ProfileCharts::Sql($Spans);
            $Context['sql'] = [
                'labels' => $Labels, 'rows' => array_values(array_filter($Spans, static fn ($Span) => $Span['category'] === 'sql')),
                'empty' => $Labels['no_sql'],
            ];
        } elseif ($Panel === 'route' || $Panel === '') {
            $Context['handlers'] = array_values(array_filter($Spans, static fn ($Span) => $Span['category'] === 'controller'));
            $Context['route_parameters'] = implode(', ', $Profile['route']['parameter_names'] ?? []);
        }

        return $this->View($Template, $Label . ' · ' . $Profile['method'] . ' ' . $Profile['path'], $Context);
    }

    public function ShowToolbar(Request $Request): bool
    {
        return $this->Preferences->Read($Request)['toolbar'];
    }

    private function Settings(Request $Request): Response
    {
        $Path = $this->Prefix . '/settings';
        $Prefs = $this->Preferences->Read($Request);
        $Ui = $this->Ui($Prefs);
        $Labels = $Ui['labels'];
        if ($Request->Method === 'POST') {
            if (!$this->Preferences->AcceptsForm($Request)) { return $this->Response($Labels['form_denied'], 403, 'text/plain'); }
            $Action = $Request->FormParameter('action');
            $Cookie = is_string($Action) ? $this->Preferences->SettingsCookie($Request, $Action) : null;
            if ($Cookie === null) { return $this->Response($Labels['preferences_invalid'], 400, 'text/plain'); }
            $Context = $this->SettingsContext($Request->FormParameter('return_profile'), $Request->FormParameter('return_panel'), $Labels);
            $Destination = $Path . '?saved=1';
            if ($Context !== null) {
                $Panel = $Context['panel'];
                $Enabled = $Action === 'reset' || $Panel === '' || $Panel === 'environment'
                    || $Request->FormParameter('panel_' . $Panel) === '1';
                $Destination = $Enabled ? $Context['url'] : $this->Prefix . '/' . $Context['profile'];
            }
            return $this->Response('', 303, 'text/plain')->WithHeader('location', $Destination)->WithHeader('set-cookie', $Cookie);
        }
        if (!in_array($Request->Method, ['GET', 'HEAD'], true)) {
            return $this->Response($Labels['method_not_allowed'], 405, 'text/plain')->WithHeader('allow', 'GET, HEAD, POST');
        }
        $Token = $this->Preferences->FormToken($Request);
        $Panels = [];
        foreach (['request' => 'request_response', 'route' => 'routing', 'timeline' => 'performance_timeline',
            'sql' => 'sql_queries', 'exceptions' => 'exceptions'] as $Key => $Label) {
            $Panels[] = ['name' => 'panel_' . $Key, 'label' => $Labels[$Label], 'checked' => $Prefs['panels'][$Key]];
        }
        $Choices = [];
        foreach ([0, 10, 20, 50, 100] as $Limit) {
            $Choices[] = ['value' => $Limit, 'label' => $Limit === 0 ? $Labels['retained_all'] : (string)$Limit, 'selected' => $Limit === $Prefs['limit']];
        }
        $Themes = [];
        foreach (ProfilePreferences::THEMES as $Theme) {
            $Themes[] = ['value' => $Theme, 'label' => $Labels['theme_' . $Theme], 'selected' => $Theme === $Ui['theme']];
        }
        return $this->View('settings.odyssey', $Labels['settings'], $Ui + [
            'preferences' => $Prefs, 'form_token' => $Token, 'panel_choices' => $Panels, 'theme_choices' => $Themes,
            'history_choices' => $Choices, 'saved' => $Request->QueryParameter('saved') === '1',
            'return_context' => $this->SettingsContext($Request->QueryParameter('profile'), $Request->QueryParameter('panel'), $Labels),
        ])->WithHeader('set-cookie', $this->Preferences->FormCookie($Request, $Path, $Token));
    }

    /** Build the return URL internally; never redirect to user-supplied URLs. */
    private function SettingsContext(mixed $Profile, mixed $Panel, array $Labels): ?array
    {
        if (!is_string($Profile) || preg_match('/\A[a-f0-9]{32}\z/D', $Profile) !== 1
            || !is_string($Panel) || !isset(self::PANELS[$Panel])) { return null; }
        try { if ($this->Profiles->Find($Profile) === null) { return null; } }
        catch (\Throwable) { return null; }
        return ['profile' => $Profile, 'panel' => $Panel, 'label' => $Labels[self::PANELS[$Panel][0]],
            'url' => $this->Prefix . '/' . $Profile . ($Panel === '' ? '' : '/' . $Panel)];
    }

    /** Fetch the active request locale from Ender's HTTP kernel, not from a DevTool-specific setting. */
    private function Ui(array $Preferences): array
    {
        $Locale = $this->Locale !== null ? ($this->Locale)() : 'fr';
        $Translator = $this->Translator !== null ? ($this->Translator)() : null;
        return DevToolLocale::Read($Locale, $Translator instanceof TranslatorInterface ? $Translator : null) + [
            'theme' => $Preferences['theme'] ?? 'blue',
            'fluid_width' => $Preferences['fluid'] ?? false,
        ];
    }

    private function View(string $Template, string $Title, array $Context = [], int $Status = 200): Response
    {
        $Defaults = [
            'title' => $Title, 'prefix' => $this->Prefix, 'php_version' => PHP_VERSION,
            'detail' => false, 'timeline_interactive' => false, 'missing_panel' => false, 'fluid_width' => false,
            'history_current' => $Template === 'history.odyssey',
            'settings_current' => $Template === 'settings.odyssey', 'settings_url' => $this->Prefix . '/settings',
            'installed_versions' => [],
        ];

        return $this->Response(
            $this->Templates->Render($Template, array_replace($Defaults, $Context)), $Status,
            AllowTimelineScript: ($Context['timeline_interactive'] ?? false) === true,
        )->WithHeader('content-language', $Context['lang']);
    }

    private function ProfileView(array $P, array $Labels): array
    {
        $P['status_class'] = $P['status'] >= 400 ? 'dt-error' : 'dt-ok';
        $P['duration_display'] = number_format($P['duration_ms'], 2);
        $P['memory_display'] = number_format($P['memory_bytes'] / 1048576, 1);
        $P['time_display'] = gmdate('H:i:s', $P['created_at']) . ' UTC';
        $P['sql_count'] = self::SqlCount($P);
        $P['exception_count'] = count($P['exceptions']);
        $P['request']['content_type_display'] = $P['request']['content_type'] ?: $Labels['not_specified'];
        $P['request']['query_keys_display'] = implode(', ', $P['request']['query_keys']) ?: $Labels['none_feminine'];
        $P['date_display'] = gmdate('d/m/Y', $P['created_at']);
        foreach ($P['spans'] as &$Span) {
            $Span['duration_display'] = number_format($Span['duration_ms'], 3);
            $Span['source'] ??= $Span['category'] === 'sql' ? $Labels['source_unknown'] : '';
        }
        unset($Span);
        return $P;
    }

    private function Response(string $Body, int $Status = 200, string $Type = 'text/html', bool $AllowTimelineScript = false): Response
    {
        return new Response($Body, $Status, ['content-type' => $Type . '; charset=UTF-8', 'cache-control' => 'private, no-store',
            'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer', 'x-frame-options' => 'DENY',
            'content-security-policy' => "default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" . ($AllowTimelineScript ? "; script-src 'self'" : '')]);
    }

    public static function SqlCount(array $P): int { return count(array_filter($P['spans'], static fn ($S) => $S['category'] === 'sql')); }
    /**
     * [EN] Renders installed versions and optional patch comparisons in development only.
     * [FR] Affiche les versions installées et les correctifs éventuels en développement uniquement.
     */
    public function Toolbar(array $P, ?Request $Request = null): string {

        if ($this->Environment !== 'dev') {
            return '';
        }

        $Prefs = $Request === null ? [] : $this->Preferences->Read($Request);
        $Ui = $this->Ui($Prefs);
        return $this->Templates->Render('toolbar.odyssey', $Ui + [
            'prefix' => $this->Prefix,
            'profile' => $this->ProfileView($P, $Ui['labels']),
            'panels' => $Prefs['panels'] ?? array_fill_keys(array_keys(self::PANELS), true),
            'versions' => VersionBadges::Read($this->VersionCatalog),
        ]);
    }
}
