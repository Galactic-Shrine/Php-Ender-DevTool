<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Ender\Application\{Bootstrap, ConfigurationStorage};
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;

/** SQL profiles always use relational tables, regardless of the application's configuration layout. */
final class ProfileStorage
{
    public static function Key(Bootstrap $Bootstrap): string { return 'devtool.' . substr(hash('sha256', $Bootstrap->Key), 0, 32); }
    public static function Open(Bootstrap $Bootstrap): ConfigurationStorage
    {
        if (!in_array($Bootstrap->Backend, ['mysql', 'sqlite'], true)) { return $Bootstrap->Open(); }
        $Database = ConnectionFactory::Create($Bootstrap->ConnectionParameters());
        try { return new ConfigurationStorage(new SqlProfileStore($Database), static fn () => $Database->close()); }
        catch (\Throwable $Error) { $Database->close(); throw $Error; }
    }
}
