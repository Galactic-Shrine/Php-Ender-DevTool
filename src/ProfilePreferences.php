<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\HttpFoundation\Request;

/** Browser-local display preferences; never changes profile retention or application settings. */
final readonly class ProfilePreferences
{
    private const PANELS = ['request' => 1, 'route' => 2, 'timeline' => 4, 'sql' => 8, 'exceptions' => 16];
    private const LIMITS = [0, 10, 20, 50, 100];
    public const THEMES = ['blue', 'dark', 'light', 'purple', 'gold'];

    public function __construct(private string $Scope) {}

    public function Read(Request $Request): array
    {
        $Value = $Request->Cookie($this->Name($Request));
        $Mask = 31; $Toolbar = true; $Limit = 0; $Fluid = false; $Theme = 'blue';
        if ($Value !== null && preg_match('/\A([0-9]{1,2})\.([01])\.(0|10|20|50|100)(?:\.(fixed|fluid)(?:\.(blue|dark|light|purple|gold))?)?\z/D', $Value, $Match) === 1 && (int)$Match[1] <= 31) {
            $Mask = (int)$Match[1]; $Toolbar = $Match[2] === '1'; $Limit = (int)$Match[3]; $Fluid = ($Match[4] ?? 'fixed') === 'fluid'; $Theme = $Match[5] ?? 'blue';
        }
        $Panels = [];
        foreach (self::PANELS as $Panel => $Bit) { $Panels[$Panel] = ($Mask & $Bit) !== 0; }
        return ['panels' => $Panels, 'toolbar' => $Toolbar, 'limit' => $Limit, 'fluid' => $Fluid, 'theme' => $Theme];
    }

    public function FormToken(Request $Request): string
    {
        $Token = $Request->Cookie($this->Name($Request) . '_form');
        return $Token !== null && preg_match('/\A[a-f0-9]{64}\z/D', $Token) === 1 ? $Token : bin2hex(random_bytes(32));
    }

    public function FormCookie(Request $Request, string $Path, string $Token): string
    {
        return $this->Name($Request) . '_form=' . $Token . '; Path=' . $Path . '; Max-Age=3600; HttpOnly; SameSite=Strict';
    }

    public function AcceptsForm(Request $Request): bool
    {
        $Host = strtolower($Request->Header('host', ''));
        $Origin = strtolower($Request->Header('origin', ''));
        $Fetch = $Request->Header('sec-fetch-site');
        $Type = strtolower(trim(explode(';', $Request->Header('content-type', ''), 2)[0]));
        if ($Type !== 'application/x-www-form-urlencoded' || strlen($Request->Body) > 2048
            || ($Fetch !== null && $Fetch !== 'same-origin')
            || ($Origin !== '' && $Origin !== 'null' && !in_array($Origin, ['http://' . $Host, 'https://' . $Host], true))) { return false; }
        $Expected = $Request->Cookie($this->Name($Request) . '_form');
        $Submitted = $Request->FormParameter('token');
        return is_string($Expected) && preg_match('/\A[a-f0-9]{64}\z/D', $Expected) === 1
            && is_string($Submitted) && hash_equals($Expected, $Submitted);
    }

    public function SettingsCookie(Request $Request, string $Action): ?string
    {
        $Name = $this->Name($Request);
        $Flags = '; Path=/; HttpOnly; SameSite=Strict';
        if ($Action === 'reset') { return $Name . '=; Max-Age=0' . $Flags; }
        if ($Action !== 'save') { return null; }

        $Limit = $Request->FormParameter('history_limit');
        $Toolbar = $Request->FormParameter('toolbar');
        $Width = $Request->FormParameter('width', 'fixed');
        $Theme = $Request->FormParameter('theme', $this->Read($Request)['theme']);
        if (!is_string($Limit) || !in_array($Limit, array_map('strval', self::LIMITS), true)
            || ($Toolbar !== null && $Toolbar !== '1') || !in_array($Width, ['fixed', 'fluid'], true) || !in_array($Theme, self::THEMES, true)) { return null; }
        $Mask = 0;
        foreach (self::PANELS as $Panel => $Bit) {
            $Enabled = $Request->FormParameter('panel_' . $Panel);
            if ($Enabled !== null && $Enabled !== '1') { return null; }
            if ($Enabled === '1') { $Mask |= $Bit; }
        }
        return $Name . '=' . $Mask . '.' . ($Toolbar === '1' ? '1' : '0') . '.' . $Limit . '.' . $Width . ($Theme === 'blue' ? '' : '.' . $Theme) . '; Max-Age=2592000' . $Flags;
    }

    private function Name(Request $Request): string
    {
        return 'ender_devtool_' . substr(hash('sha256', $this->Scope . "\0" . strtolower($Request->Header('host', ''))), 0, 24);
    }
}
