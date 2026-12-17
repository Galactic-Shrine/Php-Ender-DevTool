<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\{AbstractMySQLPlatform, SQLitePlatform};
use GalacticShrine\Ender\Storage\{DocumentCodec, RevisionAwareStoreInterface};
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;

/** Relational profile adapter. Its stream revision is independent of application configuration. */
final class SqlProfileStore implements RevisionAwareStoreInterface
{
    private bool $Checked = false;
    private bool $SpanTiming = false;
    private bool $ProfileVersions = false;
    private readonly bool $Mysql;
    public function __construct(private readonly Connection $Database)
    {
        $Platform = $Database->getDatabasePlatform();
        if (!$Platform instanceof AbstractMySQLPlatform && !$Platform instanceof SQLitePlatform) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('DevTool supports MySQL and SQLite.'),
                'ender.devtool.database_incompatible',
            );
        }
        $this->Mysql = $Platform instanceof AbstractMySQLPlatform;
        $this->AssertConnection();
        if (!$this->Mysql) { $Database->executeStatement('PRAGMA foreign_keys = ON'); }
    }
    private function AssertConnection(): void
    {
        if ($this->Database->isTransactionActive() || !$this->Database->isAutoCommit()) {
            throw ExceptionMessages::Attach(
                new \LogicException('DevTool requires its own autocommit connection.'),
                'ender.devtool.storage_transaction_incompatible',
            );
        }
    }
    private function Definitions(): array
    {
        $Key = $this->Mysql ? 'VARBINARY(100)' : 'TEXT COLLATE BINARY';
        $Token = $this->Mysql ? 'CHAR(32) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $Text = $this->Mysql ? 'LONGTEXT' : 'TEXT';
        $Suffix = $this->Mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $ProfileKey = "stream_key $Key NOT NULL, token $Token NOT NULL";
        $ProfileReference = 'FOREIGN KEY (stream_key, token) REFERENCES devtool_profile(stream_key, token) ON DELETE CASCADE';
        return [
            'devtool_schema' => 'CREATE TABLE devtool_schema (table_name VARCHAR(64) PRIMARY KEY NOT NULL, definition_hash CHAR(64) NOT NULL)' . $Suffix,
            'devtool_stream' => "CREATE TABLE devtool_stream (stream_key $Key PRIMARY KEY NOT NULL, revision BIGINT NOT NULL CHECK (revision > 0))" . $Suffix,
            'devtool_profile' => "CREATE TABLE devtool_profile ($ProfileKey, position_index BIGINT NOT NULL, created_at BIGINT NOT NULL, method $Text NOT NULL, path $Text NOT NULL, status INTEGER NOT NULL, duration_ms DOUBLE NOT NULL, memory_bytes BIGINT NOT NULL, response_bytes BIGINT NOT NULL, php_version $Text NOT NULL, request_content_type $Text NOT NULL, request_body_bytes BIGINT NOT NULL, route_present BOOLEAN NOT NULL, route_name $Text NULL, route_pattern $Text NULL, PRIMARY KEY (stream_key, token), FOREIGN KEY (stream_key) REFERENCES devtool_stream(stream_key) ON DELETE CASCADE)" . $Suffix,
            'devtool_request_query_key' => "CREATE TABLE devtool_request_query_key ($ProfileKey, position_index BIGINT NOT NULL, name $Text NOT NULL, PRIMARY KEY (stream_key, token, position_index), $ProfileReference)" . $Suffix,
            'devtool_profile_versions' => "CREATE TABLE devtool_profile_versions ($ProfileKey, ender_version $Text NULL, odyssey_version $Text NULL, PRIMARY KEY (stream_key, token), $ProfileReference)" . $Suffix,
            'devtool_route_parameter' => "CREATE TABLE devtool_route_parameter ($ProfileKey, position_index BIGINT NOT NULL, name $Text NOT NULL, PRIMARY KEY (stream_key, token, position_index), $ProfileReference)" . $Suffix,
            'devtool_exception' => "CREATE TABLE devtool_exception ($ProfileKey, position_index BIGINT NOT NULL, exception_class $Text NOT NULL, file_name $Text NOT NULL, line_number BIGINT NOT NULL, PRIMARY KEY (stream_key, token, position_index), $ProfileReference)" . $Suffix,
            'devtool_exception_frame' => "CREATE TABLE devtool_exception_frame ($ProfileKey, exception_index BIGINT NOT NULL, position_index BIGINT NOT NULL, file_name $Text NOT NULL, line_number BIGINT NOT NULL, call_name $Text NOT NULL, PRIMARY KEY (stream_key, token, exception_index, position_index), FOREIGN KEY (stream_key, token, exception_index) REFERENCES devtool_exception(stream_key, token, position_index) ON DELETE CASCADE)" . $Suffix,
            'devtool_span' => "CREATE TABLE devtool_span ($ProfileKey, position_index BIGINT NOT NULL, category $Text NOT NULL, label $Text NOT NULL, duration_ms DOUBLE NOT NULL, success BOOLEAN NOT NULL, PRIMARY KEY (stream_key, token, position_index), $ProfileReference)" . $Suffix,
            'devtool_span_timing' => "CREATE TABLE devtool_span_timing ($ProfileKey, position_index BIGINT NOT NULL, start_ms DOUBLE NOT NULL, source_name $Text NULL, PRIMARY KEY (stream_key, token, position_index), FOREIGN KEY (stream_key, token, position_index) REFERENCES devtool_span(stream_key, token, position_index) ON DELETE CASCADE)" . $Suffix,
        ];
    }
    /** Read-only ownership/collision check, before any DDL. */
    public function SchemaPlan(): array
    {
        $this->AssertConnection();
        $Existing = $this->Database->createSchemaManager()->listTableNames();
        $Owned = in_array('devtool_schema', $Existing, true) ? $this->Database->fetchAllKeyValue('SELECT table_name, definition_hash FROM devtool_schema') : [];
        $Plan = [];
        foreach ($this->Definitions() as $Name => $Sql) {
            if (in_array($Name, $Existing, true)) {
                if (!isset($Owned[$Name]) || !hash_equals(hash('sha256', $Sql), $Owned[$Name])) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('DevTool table collision or schema change: ' . $Name),
                        'ender.devtool.storage_layout_conflict',
                    );
                }
            } else { $Plan[$Name] = $Sql; }
        }
        return $Plan;
    }
    public function InitializeSchema(): void
    {
        $Plan = $this->SchemaPlan();
        foreach ($Plan as $Name => $Sql) {
            $this->Database->executeStatement($Sql); // No IF NOT EXISTS: concurrent ownership cannot be silently assumed.
            $this->Database->insert('devtool_schema', ['table_name' => $Name, 'definition_hash' => hash('sha256', $Sql)]);
        }
        $this->SpanTiming = true;
        $this->ProfileVersions = true;
        $this->Checked = true;
    }
    public function SupportsSpanTiming(): bool
    {
        $this->CheckSchema(); return $this->SpanTiming;
    }
    public function SupportsProfileVersions(): bool
    {
        $this->CheckSchema(); return $this->ProfileVersions;
    }
    private function CheckSchema(): void
    {
        if (!$this->Checked) {
            $Plan = $this->SchemaPlan();
            $this->SpanTiming = !isset($Plan['devtool_span_timing']);
            $this->ProfileVersions = !isset($Plan['devtool_profile_versions']);
            unset($Plan['devtool_span_timing'], $Plan['devtool_profile_versions']);
            if ($Plan !== []) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('DevTool tables must be provisioned explicitly with devtool:storage.'),
                    'ender.devtool.storage_initialization_required',
                );
            }
            $this->Checked = true;
        }
    }
    private function ReadRevision(string $Key): int
    {
        $Value = $this->Database->fetchOne('SELECT revision FROM devtool_stream WHERE stream_key = ?', [$Key]);
        if ($Value === false) { return 0; }
        $Revision = filter_var($Value, FILTER_VALIDATE_INT);
        if ($Revision === false || $Revision < 1) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid DevTool stream revision.'),
                'ender.devtool.stream_revision_invalid',
            );
        }
        return $Revision;
    }
    public function Revision(string $Key): int
    {
        DocumentCodec::CheckKey($Key); $this->AssertConnection(); $this->CheckSchema(); return $this->ReadRevision($Key);
    }
    public function Load(string $Key): array
    {
        DocumentCodec::CheckKey($Key); $this->AssertConnection(); $this->CheckSchema();
        for ($Attempt = 0; $Attempt < 3; ++$Attempt) {
            $this->Database->beginTransaction();
            try {
                $Revision = $this->ReadRevision($Key);
                $Data = $Revision === 0 ? [] : ['profiles' => array_values($this->ReadProfiles($Key))];
                $Stable = $this->ReadRevision($Key) === $Revision;
                $this->Database->commit();
            } catch (\Throwable $Error) { $this->Database->rollBack(); throw $Error; }
            if ($Stable) { if ($Revision !== 0) { ProfileData::Validate($Data); } return ['revision' => $Revision, 'data' => $Data]; }
        }
        throw StorageConflictException::ForPublicMessage('ender.storage.profile_history_changed', 'The profile history changed while it was being read.', 'DevTool history changed during reading.');
    }
    private function ReadProfiles(string $Key): array
    {
        $Profiles = [];
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_profile WHERE stream_key = ? ORDER BY position_index', [$Key]) as $Row) {
            $Profiles[$Row['token']] = [
                'token' => $Row['token'], 'created_at' => (int)$Row['created_at'], 'method' => $Row['method'], 'path' => $Row['path'],
                'request' => ['content_type' => $Row['request_content_type'], 'body_bytes' => (int)$Row['request_body_bytes'], 'query_keys' => []],
                'route' => (bool)$Row['route_present'] ? ['name' => $Row['route_name'], 'pattern' => $Row['route_pattern'], 'parameter_names' => []] : null,
                'exceptions' => [], 'spans' => [], 'status' => (int)$Row['status'], 'duration_ms' => (float)$Row['duration_ms'],
                'memory_bytes' => (int)$Row['memory_bytes'], 'response_bytes' => (int)$Row['response_bytes'], 'php' => $Row['php_version'],
            ];
        }
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_request_query_key WHERE stream_key = ? ORDER BY token, position_index', [$Key]) as $Row) { $Profiles[$Row['token']]['request']['query_keys'][] = $Row['name']; }
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_route_parameter WHERE stream_key = ? ORDER BY token, position_index', [$Key]) as $Row) { $Profiles[$Row['token']]['route']['parameter_names'][] = $Row['name']; }
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_exception WHERE stream_key = ? ORDER BY token, position_index', [$Key]) as $Row) {
            $Profiles[$Row['token']]['exceptions'][(int)$Row['position_index']] = ['class' => $Row['exception_class'], 'file' => $Row['file_name'], 'line' => (int)$Row['line_number'], 'trace' => []];
        }
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_exception_frame WHERE stream_key = ? ORDER BY token, exception_index, position_index', [$Key]) as $Row) {
            $Profiles[$Row['token']]['exceptions'][(int)$Row['exception_index']]['trace'][] = ['file' => $Row['file_name'], 'line' => (int)$Row['line_number'], 'call' => $Row['call_name']];
        }
        foreach ($this->Database->fetchAllAssociative('SELECT * FROM devtool_span WHERE stream_key = ? ORDER BY token, position_index', [$Key]) as $Row) {
            $Profiles[$Row['token']]['spans'][] = ['category' => $Row['category'], 'label' => $Row['label'], 'duration_ms' => (float)$Row['duration_ms'], 'success' => (bool)$Row['success']];
        }
        if ($this->SpanTiming) {
            foreach ($this->Database->fetchAllAssociative('SELECT token, position_index, start_ms, source_name FROM devtool_span_timing WHERE stream_key = ?', [$Key]) as $Row) {
                $Profiles[$Row['token']]['spans'][(int)$Row['position_index']]['start_ms'] = (float)$Row['start_ms'];
                if ($Row['source_name'] !== null) { $Profiles[$Row['token']]['spans'][(int)$Row['position_index']]['source'] = $Row['source_name']; }
            }
        }
        if ($this->ProfileVersions) {
            foreach ($this->Database->fetchAllAssociative('SELECT token, ender_version, odyssey_version FROM devtool_profile_versions WHERE stream_key = ?', [$Key]) as $Row) {
                $Profiles[$Row['token']]['versions'] = ['ender' => $Row['ender_version'], 'odyssey' => $Row['odyssey_version']];
            }
        }
        return $Profiles;
    }
    private function InsertProfile(string $Key, int $Position, array $Profile): void
    {
        $Identity = ['stream_key' => $Key, 'token' => $Profile['token']];
        $this->Database->insert('devtool_profile', $Identity + [
            'position_index' => $Position, 'created_at' => $Profile['created_at'], 'method' => $Profile['method'], 'path' => $Profile['path'],
            'status' => $Profile['status'], 'duration_ms' => json_encode($Profile['duration_ms'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'memory_bytes' => $Profile['memory_bytes'], 'response_bytes' => $Profile['response_bytes'], 'php_version' => $Profile['php'],
            'request_content_type' => $Profile['request']['content_type'], 'request_body_bytes' => $Profile['request']['body_bytes'],
            'route_present' => (int)($Profile['route'] !== null), 'route_name' => $Profile['route']['name'] ?? null, 'route_pattern' => $Profile['route']['pattern'] ?? null,
        ]);
        if (isset($Profile['versions'])) {
            if (!$this->ProfileVersions) { throw new \RuntimeException('Provision DevTool profile versions before importing versioned profiles.'); }
            $this->Database->insert('devtool_profile_versions', $Identity + [
                'ender_version' => $Profile['versions']['ender'], 'odyssey_version' => $Profile['versions']['odyssey'],
            ]);
        }
        foreach ($Profile['request']['query_keys'] as $Index => $Name) { $this->Database->insert('devtool_request_query_key', $Identity + ['position_index' => $Index, 'name' => $Name]); }
        foreach ($Profile['route']['parameter_names'] ?? [] as $Index => $Name) { $this->Database->insert('devtool_route_parameter', $Identity + ['position_index' => $Index, 'name' => $Name]); }
        foreach ($Profile['exceptions'] as $Index => $Error) {
            $this->Database->insert('devtool_exception', $Identity + ['position_index' => $Index, 'exception_class' => $Error['class'], 'file_name' => $Error['file'], 'line_number' => $Error['line']]);
            foreach ($Error['trace'] as $FrameIndex => $Frame) {
                $this->Database->insert('devtool_exception_frame', $Identity + ['exception_index' => $Index, 'position_index' => $FrameIndex, 'file_name' => $Frame['file'], 'line_number' => $Frame['line'], 'call_name' => $Frame['call']]);
            }
        }
        foreach ($Profile['spans'] as $Index => $Span) {
            $this->Database->insert('devtool_span', $Identity + ['position_index' => $Index, 'category' => $Span['category'], 'label' => $Span['label'],
                'duration_ms' => json_encode($Span['duration_ms'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'success' => (int)$Span['success']]);
            if (isset($Span['start_ms'])) {
                if (!$this->SpanTiming) { throw new \RuntimeException('Provision DevTool span timing before importing timed profiles.'); }
                $this->Database->insert('devtool_span_timing', $Identity + ['position_index' => $Index, 'start_ms' => json_encode($Span['start_ms'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                    'source_name' => $Span['source'] ?? null]);
            }
        }
    }
    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        DocumentCodec::CheckRevision($ExpectedRevision);
        return $this->Write($Key, $ExpectedRevision, $ExpectedRevision + 1, $Data);
    }
    /** Absent destination only; preserves every profile, including expired ones, and the original stream revision. */
    public function ImportSnapshot(string $Key, int $Revision, array $Data): void
    {
        DocumentCodec::CheckRevision($Revision);
        if ($Revision < 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('An imported profile revision must be positive.'),
                'ender.devtool.import_revision_invalid',
            );
        }
        $this->Write($Key, 0, $Revision, $Data);
    }
    private function Write(string $Key, int $Expected, int $Next, array $Data): int
    {
        DocumentCodec::CheckKey($Key); ProfileData::Validate($Data); $this->AssertConnection(); $this->CheckSchema();
        $this->Database->beginTransaction();
        try {
            if ($Expected === 0) {
                try { $this->Database->insert('devtool_stream', ['stream_key' => $Key, 'revision' => $Next]); }
                catch (UniqueConstraintViolationException $Error) { throw StorageConflictException::ForPublicMessage('ender.storage.profile_stream_exists', 'The profile stream already exists.', 'DevTool stream already exists.', 0, $Error); }
            } elseif ($this->Database->executeStatement('UPDATE devtool_stream SET revision = ? WHERE stream_key = ? AND revision = ?', [$Next, $Key, $Expected]) !== 1) {
                throw StorageConflictException::ForPublicMessage('ender.storage.profile_revision_conflict', 'The profile stream revision has changed.', 'DevTool stream revision conflict.');
            }
            // The stream CAS serializes writers before reading/reordering its profiles.
            $Previous = $this->ReadProfiles($Key); $Keep = [];
            foreach ($Data['profiles'] as $Position => $Profile) {
                $Token = $Profile['token']; $Keep[$Token] = true;
                if (isset($Previous[$Token])) {
                    if (!ProfileData::Equivalent($Previous[$Token], $Profile)) {
                        throw ExceptionMessages::Attach(
                            new \InvalidArgumentException('Existing profiles are immutable; refusing to overwrite profile content.'),
                            'ender.devtool.profile_already_exists',
                        );
                    }
                    $this->Database->update('devtool_profile', ['position_index' => $Position], ['stream_key' => $Key, 'token' => $Token]);
                } else { $this->InsertProfile($Key, $Position, $Profile); }
            }
            // Existing repository retention policy; children are removed by their explicit foreign keys.
            foreach ($Previous as $Token => $_) { if (!isset($Keep[$Token])) { $this->Database->delete('devtool_profile', ['stream_key' => $Key, 'token' => $Token]); } }
            $this->Database->commit();
            return $Next;
        } catch (\Throwable $Error) { $this->Database->rollBack(); throw $Error; }
    }
}
