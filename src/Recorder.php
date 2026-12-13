<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Routing\RouteMatch;

/** Per-request recorder. Never retains request bodies, credentials, query values or SQL parameters. */
final class Recorder
{
    private ?array $Profile = null;
    private int $Started = 0;

    public function Reset(): void { $this->Profile = null; }
    public function Start(Request $Request): void
    {
        $this->Started = hrtime(true);
        $this->Profile = [
            'token' => bin2hex(random_bytes(16)), 'created_at' => time(),
            'method' => substr($Request->Method, 0, 16), 'path' => substr(explode('?', $Request->Path, 2)[0], 0, 512),
            'request' => ['content_type' => substr($Request->Header('content-type', ''), 0, 128),
                'body_bytes' => strlen($Request->Body), 'query_keys' => array_slice(array_map('strval', array_keys($Request->Query)), 0, 20)],
            'route' => null, 'exceptions' => [], 'spans' => [],
        ];
    }

    public function Route(RouteMatch $Route): void
    {
        if ($this->Profile === null) { return; }
        $this->Profile['route'] = ['name' => $Route->Name, 'pattern' => $Route->Path,
            'parameter_names' => array_keys($Route->Parameters)];
    }

    public function Exception(\Throwable $Error): void
    {
        if ($this->Profile === null || count($this->Profile['exceptions']) >= 5) { return; }
        $this->Profile['exceptions'][] = self::ExceptionDetails($Error);
    }

    /** The same restricted fields are used in profiles and on the development error page. */
    public static function ExceptionDetails(\Throwable $Error): array
    {
        $Trace = [];
        foreach (array_slice($Error->getTrace(), 0, 12) as $Frame) {
            $Function = $Frame['function'] ?? '';
            // Recent PHP versions embed the source path in generated closure names.
            $ClosureOwner = strstr($Function, '{closure:', true);
            if ($ClosureOwner !== false) { $Function = $ClosureOwner . '{closure}'; }
            $Class = explode("\0", $Frame['class'] ?? '', 2)[0];
            $Trace[] = [
                'file' => basename(str_replace('\\', '/', $Frame['file'] ?? '')),
                'line' => $Frame['line'] ?? 0,
                'call' => substr($Class . ($Frame['type'] ?? '') . $Function, 0, 256),
            ];
        }
        // Exception messages may contain SQL, credentials or submitted values; no raw message or arguments.
        return [
            'class' => explode("\0", $Error::class, 2)[0],
            'file' => basename(str_replace('\\', '/', $Error->getFile())),
            'line' => $Error->getLine(),
            'trace' => $Trace,
        ];
    }

    public function Measure(string $Category, string $Label, \Closure $Operation): mixed
    {
        $Started = hrtime(true); $Success = false;
        try { $Result = $Operation(); $Success = true; return $Result; }
        finally { $this->Span($Category, $Label, (hrtime(true) - $Started) / 1e6, $Success); }
    }

    public function Span(string $Category, string $Label, float $Milliseconds, bool $Success): void
    {
        if ($this->Profile === null || count($this->Profile['spans']) >= 40) { return; }
        $this->Profile['spans'][] = ['category' => substr($Category, 0, 32), 'label' => substr($Label, 0, 512),
            'duration_ms' => round(max(0, $Milliseconds), 3), 'success' => $Success];
    }

    public static function SqlLabel(string $Sql): string
    {
        // Mask quoted literals, comments and numeric literals. Bound values are never supplied here.
        $Sql = preg_replace('~/\*.*?\*/|--[^\r\n]*|\#[^\r\n]*~s', ' ', $Sql) ?? '';
        $Sql = preg_replace('~\'(?:\'\'|\\\\.|[^\'\\\\])*\'|"(?:' . '""' . '|\\\\.|[^"\\\\])*"~s', '?', $Sql) ?? '';
        $Sql = preg_replace('/\b(?:0x[0-9a-f]+|\d+(?:\.\d+)?)\b/i', '?', $Sql) ?? '';
        return substr(preg_replace('/\s+/', ' ', trim($Sql)) ?? '', 0, 512);
    }

    public function Finish(Response $Response): ?array
    {
        if ($this->Profile === null) { return null; }
        $Profile = $this->Profile;
        $Profile['status'] = $Response->StatusCode;
        $Profile['duration_ms'] = round((hrtime(true) - $this->Started) / 1e6, 3);
        $Profile['memory_bytes'] = memory_get_peak_usage(true);
        $Profile['response_bytes'] = strlen($Response->Content);
        $Profile['php'] = PHP_VERSION;
        $this->Reset();
        return $Profile;
    }
}
