<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Application\Bootstrap;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;

/** Provision/import is explicit. Normal request handling has no legacy fallback and performs no DDL. */
final readonly class DevToolStorageCommand implements CommandInterface
{
    public function __construct(private string $Root) {}
    public function GetName(): string { return 'devtool:storage'; }
    public function GetDescription(): string { return 'Plan relational DevTool tables [--file=SNAPSHOT.json] [--execute], or --export=NEW_FILE.json. Never removes the source.'; }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Input = Input::Parse($Arguments);
        $File = $Input->Option('file'); $Export = $Input->Option('export'); $Execute = $Input->Option('execute');
        if ($Input->Arguments !== [] || array_diff(array_keys($Input->Options), ['file', 'execute', 'export'])
            || ($File !== null && !is_string($File)) || ($Export !== null && !is_string($Export))
            || ($Execute !== null && $Execute !== true) || ($Export !== null && ($File !== null || $Execute !== null))) {
            $Output->Writeln($this->GetDescription(), true); return 2;
        }
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        if ($Bootstrap->Environment !== 'dev' || !in_array($Bootstrap->Backend, ['mysql', 'sqlite'], true)) {
            throw ExceptionMessages::Attach(
                new \LogicException('DevTool SQL management requires a development SQL profile.'),
                'ender.devtool.profile_storage_incompatible',
            );
        }
        $Key = ProfileStorage::Key($Bootstrap); $Snapshot = null;
        if ($File !== null) {
            if (!is_file($File) || filesize($File) > 1048576) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Provide a profile snapshot up to 1 MiB.'),
                    'ender.devtool.snapshot_file_invalid',
                    parameters: ['limit' => 1],
                );
            }
            $Snapshot = json_decode(file_get_contents($File), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($Snapshot) || count($Snapshot) !== 3 || ($Snapshot['key'] ?? null) !== $Key
                || !is_int($Snapshot['revision'] ?? null) || $Snapshot['revision'] < 1 || !is_array($Snapshot['data'] ?? null)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Snapshot key, revision or shape does not match the selected profile.'),
                    'ender.devtool.snapshot_incompatible',
                );
            }
            ProfileData::Validate($Snapshot['data']);
        }
        $Storage = ProfileStorage::Open($Bootstrap);
        try {
            $Store = $Storage->Store;
            if (!$Store instanceof SqlProfileStore) {
                throw ExceptionMessages::Attach(
                    new \LogicException('Relational DevTool storage required.'),
                    'ender.devtool.profile_storage_incompatible',
                );
            }
            if ($Export !== null) {
                $Snapshot = ['key' => $Key] + $Store->Load($Key);
                if ($Snapshot['revision'] === 0) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('No DevTool stream to export.'),
                        'ender.devtool.export_source_missing',
                    );
                }
                $Bytes = json_encode($Snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                // Exclusive creation and restrictive permissions; private parent directory remains the operator's responsibility on Windows.
                $Mask = umask(0077);
                try { $Handle = fopen($Export, 'xb'); } finally { umask($Mask); }
                if ($Handle === false) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Cannot exclusively create the export file.'),
                        'ender.devtool.export_destination_invalid',
                    );
                }
                try { if (fwrite($Handle, $Bytes) !== strlen($Bytes) || !fflush($Handle)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Incomplete export; retain the SQL source.'),
                        'ender.devtool.export_incomplete',
                    );
                } }
                finally { fclose($Handle); }
                $Output->Writeln('Profiles exported without changing SQL. SHA256=' . hash('sha256', $Bytes)); return 0;
            }
            $Plan = $Store->SchemaPlan();
            if ($Snapshot !== null && !isset($Plan['devtool_stream']) && $Store->Revision($Key) !== 0) { throw StorageConflictException::ForPublicMessage('ender.storage.profile_target_exists', 'The profile import target already exists.', 'Import target already exists; no table or profile was written.'); }
            $Output->Writeln('DevTool: ' . count($Plan) . ' tables to create; profiles to import=' . count($Snapshot['data']['profiles'] ?? []));
            foreach (array_keys($Plan) as $Name) { $Output->Writeln('Create: ' . $Name); }
            if ($Execute !== true) { $Output->Writeln('Plan only. No schema or data was written.'); return 0; }
            $Storage->Initialize();
            if ($Snapshot !== null) {
                $Store->ImportSnapshot($Key, $Snapshot['revision'], $Snapshot['data']);
                $Actual = $Store->Load($Key);
                if ($Actual['revision'] !== $Snapshot['revision'] || !ProfileData::Equivalent($Actual['data'], $Snapshot['data'])) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Imported profile verification failed; source retained.'),
                        'ender.devtool.import_verification_failed',
                    );
                }
            }
            $Output->Writeln('Relational DevTool storage ready; imported data compared. Source and configuration unchanged.'); return 0;
        } finally { $Storage->Close(); }
    }
}
