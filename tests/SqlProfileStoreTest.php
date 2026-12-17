<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Logging\Middleware;
use GalacticShrine\Ender\Application\ConfigurationStorage;
use GalacticShrine\Ender\DevTool\{ProfileData, ProfileRepository, SqlProfileStore};
use GalacticShrine\Ender\DoctrineDbal\{ConnectionFactory, DocumentStore};
use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class ProfileQueryLog extends AbstractLogger
{
    public array $Queries = [];
    public ?\Closure $Before = null;
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) { $this->Queries[] = $context['sql']; ($this->Before ?? static fn () => null)($context['sql']); }
    }
}
final class SqlProfileStoreTest extends TestCase
{
    public static function Backends(): array { return [['sqlite'], ['mysql']]; }
    private function Parameters(string $Backend): array
    {
        if ($Backend === 'sqlite') { return ['driver' => 'pdo_sqlite', 'memory' => true]; }
        $Name = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
        if (!$Name) { self::markTestSkipped('Disposable MySQL profile database not configured.'); }
        if (!str_starts_with($Name, 'ender_test_')) { throw new \RuntimeException('Only disposable schemas are allowed.'); }
        return ['driver' => 'pdo_mysql', 'host' => getenv('ENDER_TEST_CONFIG_MYSQL_HOST'), 'port' => (int)getenv('ENDER_TEST_CONFIG_MYSQL_PORT'),
            'dbname' => $Name, 'user' => getenv('ENDER_TEST_CONFIG_MYSQL_USER'), 'password' => getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD')];
    }
    private function Open(string $Backend, ?ProfileQueryLog $Log = null): array
    {
        $Config = new Configuration();
        if ($Log) { $Config->setMiddlewares([new Middleware($Log)]); }
        $Db = ConnectionFactory::Create($this->Parameters($Backend), $Config);
        $Store = new SqlProfileStore($Db); $Store->InitializeSchema();
        return [$Db, $Store, 'devtool.' . bin2hex(random_bytes(16))];
    }
    private function Profile(int $Number, ?int $Date = null): array
    {
        return ['token' => str_pad(dechex($Number), 32, '0', STR_PAD_LEFT), 'created_at' => $Date ?? time(), 'method' => 'GET', 'path' => '/日本語/été',
            'request' => ['content_type' => 'text/html', 'body_bytes' => 17, 'query_keys' => ['q', 'lang', 'q']],
            'route' => ['name' => null, 'pattern' => '/{name}', 'parameter_names' => ['name']],
            'exceptions' => [['class' => 'RuntimeException', 'file' => 'src/é.php', 'line' => 42, 'trace' => [
                ['file' => 'src/index.php', 'line' => 2, 'call' => 'Example::Run'], ['file' => '', 'line' => 0, 'call' => 'internal']]],
                ['class' => 'LogicException', 'file' => '', 'line' => 0, 'trace' => []]],
            'spans' => [['category' => 'application', 'label' => 'é測', 'duration_ms' => 0.12345678901234566, 'success' => false],
                ['category' => 'test', 'label' => 'zero', 'duration_ms' => 0.0, 'success' => true]],
            'status' => 500, 'duration_ms' => 1.0, 'memory_bytes' => 12345678901, 'response_bytes' => 123, 'php' => '8.5.0'];
    }
    #[DataProvider('Backends')]
    public function testLosslessImportAndExportBackToLegacyForRollback(string $Backend): void
    {
        [$Db, $Store, $Key] = $this->Open($Backend);
        try {
            $Data = ['profiles' => [$this->Profile(1), $this->Profile(2, 1), $this->Profile(3)]];
            $Data['profiles'][0]['versions'] = ['ender' => '0.1.0', 'odyssey' => '0.2.0'];
            $Data['profiles'][2]['versions'] = ['ender' => '0.2.0', 'odyssey' => null];
            $Data['profiles'][0]['spans'][0]['start_ms'] = 0.125;
            $Data['profiles'][0]['spans'][0]['source'] = 'cms > DemoController::Index';
            $Data['profiles'][1]['route'] = null;
            $Data['profiles'][2]['route'] = ['name' => null, 'pattern' => null, 'parameter_names' => []];
            $Legacy = new DocumentStore($Db); $Legacy->InitializeSchema();
            $Db->insert('ender_documents', ['document_key' => $Key, 'revision' => 36, 'payload' => DocumentCodec::Encode($Data)]);
            $Source = $Legacy->Load($Key);
            $Store->ImportSnapshot($Key, $Source['revision'], $Source['data']);
            $Read = $Store->Load($Key);
            self::assertSame(36, $Read['revision']); self::assertTrue(ProfileData::Equivalent($Data, $Read['data']));
            self::assertSame($Source, $Legacy->Load($Key));
            self::assertSame(1, $Read['data']['profiles'][1]['created_at']); // Expired profiles are not pruned by import.
            self::assertNull($Read['data']['profiles'][1]['route']); self::assertNull($Read['data']['profiles'][2]['route']['pattern']);
            foreach (['devtool_profile', 'devtool_request_query_key', 'devtool_route_parameter', 'devtool_exception', 'devtool_exception_frame', 'devtool_span'] as $Table) {
                $Columns = $Db->createSchemaManager()->listTableColumns($Table);
                self::assertArrayNotHasKey('payload', $Columns); self::assertArrayNotHasKey('data', $Columns);
                self::assertNotEmpty($Db->createSchemaManager()->listTableForeignKeys($Table));
            }
            // Reverse conversion in a disposable row: old adapter reads the complete SQL export, same revision and dates.
            $RollbackKey = $Key . '.rollback';
            $Db->insert('ender_documents', ['document_key' => $RollbackKey, 'revision' => $Read['revision'], 'payload' => DocumentCodec::Encode($Read['data'])]);
            self::assertTrue(ProfileData::Equivalent($Source, $Legacy->Load($RollbackKey)));
            $OldRepository = new ProfileRepository(static fn () => new ConfigurationStorage($Legacy), $RollbackKey);
            self::assertTrue(ProfileData::Equivalent($Data['profiles'][0], $OldRepository->Find($Data['profiles'][0]['token'])));
            try { $Store->ImportSnapshot($Key, 36, $Data); self::fail('Import overwrite accepted.'); }
            catch (StorageConflictException) { self::assertTrue(ProfileData::Equivalent($Read, $Store->Load($Key))); }
        } finally { $Db->close(); }
    }
    public function testExistingSqlHistorySurvivesOptionalTimingProvision(): void
    {
        [$Db, $Store, $Key] = $this->Open('sqlite');
        try {
            $Legacy = $this->Profile(41);
            $Store->Save($Key, 0, ['profiles' => [$Legacy]]);
            // This database exists only in this test process.
            $Db->executeStatement('DROP TABLE devtool_span_timing');
            $Db->delete('devtool_schema', ['table_name' => 'devtool_span_timing']);
            $OldLayout = new SqlProfileStore($Db);
            self::assertFalse($OldLayout->SupportsSpanTiming());
            self::assertSame(['devtool_span_timing'], array_keys($OldLayout->SchemaPlan()));
            $Timed = $this->Profile(42);
            $Timed['spans'][0]['start_ms'] = 0.125;
            $Repository = new ProfileRepository(static fn () => new ConfigurationStorage($OldLayout), $Key);
            $Repository->Save($Timed);
            self::assertArrayNotHasKey('start_ms', $Repository->Find($Timed['token'])['spans'][0]);
            $OldLayout->InitializeSchema();
            self::assertTrue($OldLayout->SupportsSpanTiming());
            $New = $this->Profile(43);
            $New['spans'][0]['start_ms'] = 0.25;
            $Repository->Save($New);
            self::assertSame(0.25, $Repository->Find($New['token'])['spans'][0]['start_ms']);
            self::assertTrue(ProfileData::Equivalent($Legacy, $Repository->Find($Legacy['token'])));
        } finally { $Db->close(); }
    }

    #[DataProvider('Backends')]
    public function testAtomicFailuresStaleWritersAndImmutableProfiles(string $Backend): void
    {
        $Log = new ProfileQueryLog(); [$Db, $Store, $Key] = $this->Open($Backend, $Log);
        try {
            $Data = ['profiles' => [$this->Profile(11)]]; $Store->Save($Key, 0, $Data);
            $Next = ['profiles' => [$this->Profile(12), ...$Data['profiles']]];
            foreach ([0, 3] as $Wrong) {
                try { $Store->Save($Key, $Wrong, $Next); self::fail('Stale writer accepted.'); }
                catch (StorageConflictException) { self::assertSame(1, $Store->Revision($Key)); }
            }
            $Log->Before = static function (string $Sql): void { if (str_starts_with($Sql, 'INSERT INTO devtool_exception_frame')) { throw new \RuntimeException('Synthetic child insertion failure.'); } };
            try { $Store->Save($Key, 1, $Next); self::fail('Expected injection failure.'); }
            catch (\RuntimeException $Error) { self::assertSame('Synthetic child insertion failure.', $Error->getMessage()); }
            $Log->Before = null;
            self::assertSame(1, $Store->Revision($Key)); self::assertTrue(ProfileData::Equivalent($Data, $Store->Load($Key)['data']));
            self::assertSame(2, $Store->Save($Key, 1, $Next));
            $Changed = $Next; $Changed['profiles'][1]['path'] = '/overwrite';
            try { $Store->Save($Key, 2, $Changed); self::fail('Immutable profile overwritten.'); }
            catch (\InvalidArgumentException) { self::assertSame(2, $Store->Revision($Key)); }
            self::assertTrue(ProfileData::Equivalent($Next, $Store->Load($Key)['data']));
            foreach ([['profiles' => [$this->Profile(13), $this->Profile(13)]], ['profiles' => [$this->Profile(14) + ['future' => true]]]] as $Bad) {
                try { $Store->Save($Key, 2, $Bad); self::fail('Invalid profile accepted.'); }
                catch (\InvalidArgumentException) { self::assertSame(2, $Store->Revision($Key)); }
            }
        } finally { $Log->Before = null; $Db->close(); }
    }
    #[DataProvider('Backends')]
    public function testRetentionCascadesAndNormalQueriesNeverAccessDocuments(string $Backend): void
    {
        $Log = new ProfileQueryLog(); [$Db, $Store, $Key] = $this->Open($Backend, $Log);
        try {
            $Log->Queries = [];
            $Repository = new ProfileRepository(static fn () => new ConfigurationStorage($Store), $Key, 2, 60);
            $Store->ImportSnapshot($Key, 35, ['profiles' => [$this->Profile(20, time() - 120)]]);
            foreach ([21, 22, 23] as $Number) { $Repository->Save($this->Profile($Number)); }
            self::assertCount(2, $Repository->Recent()); self::assertNull($Repository->Find($this->Profile(21)['token']));
            self::assertSame($this->Profile(23)['token'], $Repository->Recent()[0]['token']);
            foreach (['devtool_profile' => 2, 'devtool_request_query_key' => 6, 'devtool_route_parameter' => 2, 'devtool_exception' => 4, 'devtool_exception_frame' => 4, 'devtool_span' => 4] as $Table => $Count) {
                self::assertSame($Count, (int)$Db->fetchOne('SELECT COUNT(*) FROM ' . $Table . ' WHERE stream_key = ?', [$Key]));
            }
            self::assertSame(38, $Store->Revision($Key));
            self::assertStringNotContainsString('ender_documents', implode("\n", $Log->Queries));
            self::assertStringNotContainsString('ender_configuration', implode("\n", $Log->Queries));
        } finally { $Db->close(); }
    }
    public function testPlanningDetectsCollisionsBeforeCreatingAnythingAndNoAutomaticDdl(): void
    {
        $Db = ConnectionFactory::Create($this->Parameters('sqlite'));
        try {
            $Store = new SqlProfileStore($Db); self::assertCount(10, $Store->SchemaPlan());
            self::assertSame([], $Db->createSchemaManager()->listTableNames());
            try { $Store->Load('test'); self::fail('Runtime implicitly provisioned.'); }
            catch (\RuntimeException) { self::assertSame([], $Db->createSchemaManager()->listTableNames()); }
            $Db->executeStatement('CREATE TABLE devtool_span (business_value TEXT)');
            $Db->insert('devtool_span', ['business_value' => 'untouched']);
            try { $Store->InitializeSchema(); self::fail('Collision accepted.'); }
            catch (\RuntimeException) { self::assertSame(['devtool_span'], $Db->createSchemaManager()->listTableNames()); }
            self::assertSame('untouched', $Db->fetchOne('SELECT business_value FROM devtool_span'));
        } finally { $Db->close(); }
    }
    public function testTwoConnectionsRejectAStaleSnapshotWithoutLosingTheFirstWriter(): void
    {
        $File = tempnam(sys_get_temp_dir(), 'devtool-race-');
        $A = ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'path' => $File]);
        $B = ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'path' => $File]);
        try {
            $First = new SqlProfileStore($A); $First->InitializeSchema(); $Second = new SqlProfileStore($B);
            $First->Save('race', 0, ['profiles' => [$this->Profile(30)]]); $Stale = $Second->Load('race');
            $Winner = ['profiles' => [$this->Profile(31), ...$Stale['data']['profiles']]]; $First->Save('race', 1, $Winner);
            try { $Second->Save('race', $Stale['revision'], ['profiles' => [$this->Profile(32), ...$Stale['data']['profiles']]]); self::fail('Lost-update accepted.'); }
            catch (StorageConflictException) { self::assertTrue(ProfileData::Equivalent($Winner, $Second->Load('race')['data'])); }
        } finally { $A->close(); $B->close(); unlink($File); }
    }
}
