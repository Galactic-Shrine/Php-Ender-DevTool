<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\HttpFoundation\Request;

final class Access
{
    public static function Allowed(Request $Request, string $Environment): bool
    {
        if ($Environment !== 'dev' || !in_array($Request->Attribute('client_ip'), ['127.0.0.1', '::1'], true)) { return false; }
        // Forwarded headers never authorize access. Host restriction also prevents DNS rebinding.
        return preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/iD', $Request->Header('host', '')) === 1;
    }
}
