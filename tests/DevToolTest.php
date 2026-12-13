<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, ConfigurationStorage};
use GalacticShrine\Ender\DevTool\{Access, DevToolModule, ProfileRepository, ProfileStorage, Recorder};
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
use GalacticShrine\Ender\Storage\{JsonStore, VersionedStoreInterface};
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileController
{
    public function Html(Request $Request, array $Parameters): Response { return new Response('<html><body>Bonjour</body></html>', 200, ['content-type' => 'text/html', 'content-length' => '45', 'etag' => 'before']); }
    public function Json(Request $Request, array $Parameters): Response { return new Response('{"ok":true}', 200, ['content-type' => 'application/json']); }
    public function Error(Request $Request, array $Parameters): Response { throw new \RuntimeException('password=private-test-secret'); }
    public function Unavailable(Request $Request, array $Parameters): Response { throw new HttpException(503, 'private-test-secret', Headers: ['Retry-After' => '30']); }
    public function Empty(Request $Request, array $Parameters): Response { return new Response('', 304); }
}
final class DevToolTest extends TestCase
{
    private string $Root;
    private array $Environment;
    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-devtool-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
        $this->Environment = [$_SERVER, $_ENV];
        $_SERVER['APP_ENV'] = 'dev'; $_SERVER['ENDER_CONFIG_BACKEND'] = 'json';
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . '/config-store'; $_SERVER['ENDER_CONFIG_KEY'] = 'application';
    }
    protected function tearDown(): void
    {
        [$_SERVER, $_ENV] = $this->Environment;
        gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() && !$File->isLink() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    public static function Backends(): array { return [['json'], ['sqlite'], ['yaml']]; }
    private function Initialize(string $Backend = 'json'): Bootstrap
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml missing.'); }
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . ($Backend === 'sqlite' ? '/settings/config.sqlite' : '/config-store');
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Storage = $Bootstrap->Open(true);
        $Document = ['schema' => 1, 'parameters' => ['devtool' => ['enabled' => true]], 'modules' => [DevToolModule::class => ['all' => true]],
            'services' => [ProfileController::class => ['class' => ProfileController::class]], 'commands' => [], 'routes' => []];
        foreach (['html' => ['/hello/{name}', 'Html'], 'json' => ['/json', 'Json'], 'error' => ['/error', 'Error'],
            'unavailable' => ['/unavailable', 'Unavailable'], 'empty' => ['/empty', 'Empty']] as $Name => [$Path, $Action]) {
            $Document['routes'][$Name] = ['path' => $Path, 'controller' => [ProfileController::class, $Action]];
        }
        try { $Storage->Initialize(); $Storage->Store->Save('application', 0, $Document); } finally { $Storage->Close(); }
        $Profiles = ProfileStorage::Open($Bootstrap);
        try { $Profiles->Initialize(); } finally { $Profiles->Close(); }
        return $Bootstrap;
    }
    private function Request(string $Path, string $Method = 'GET'): Request
    {
        return new Request($Method, $Path, ['host' => 'localhost:8080', 'authorization' => 'Bearer private-test-secret', 'cookie' => 'session=private-test-secret'],
            'private-test-secret', ['password' => 'private-test-secret'], ['client_ip' => '127.0.0.1']);
    }
    private function Repository(Bootstrap $Bootstrap, int $Limit = 20): ProfileRepository
    {
        return new ProfileRepository(static fn () => ProfileStorage::Open($Bootstrap), ProfileStorage::Key($Bootstrap), $Limit);
    }

    public function testTypedConfigurationAndProfilerHistoryUseIndependentStores(): void
    {
        $_SERVER['ENDER_CONFIG_LAYOUT'] = 'tables';
        $Bootstrap = $this->Initialize('sqlite');
        $Database = \GalacticShrine\Ender\DoctrineDbal\ConnectionFactory::Create($Bootstrap->ConnectionParameters());
        try { self::assertNotContains('ender_documents', $Database->createSchemaManager()->listTableNames()); } finally { $Database->close(); }
        $Settings = $Bootstrap->Open(); $Before = $Settings->Store->Load('application'); $Settings->Close();
        $Kernel = new ApiKernel($this->Root);
        $Response = $Kernel->Handle($this->Request('/hello/Luna'));
        self::assertSame(200, $Response->StatusCode);
        self::assertStringContainsString('ender-devtool-bar', $Response->Content);
        $Token = $Response->Header('x-devtool-token');
        self::assertNotNull($this->Repository($Bootstrap)->Find($Token));
        self::assertSame(200, $Kernel->Handle($this->Request('/_devtool/' . $Token))->StatusCode);
        $Settings = $Bootstrap->Open();
        try { self::assertSame($Before, $Settings->Store->Load('application')); } finally { $Settings->Close(); }
    }
    public function testNativeStorageCommandPlansImportsAndExportsWithoutOverwriting(): void
    {
        $Bootstrap = $this->Initialize('sqlite');
        $Recorder = new Recorder(); $Recorder->Start($this->Request('/imported'));
        $Profile = $Recorder->Finish(new Response('synthetic'));
        $Snapshot = ['key' => ProfileStorage::Key($Bootstrap), 'revision' => 36, 'data' => ['profiles' => [$Profile]]];
        $Input = $this->Root . '/legacy.json'; $Export = $this->Root . '/export.json';
        file_put_contents($Input, json_encode($Snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $Before = hash_file('sha256', $Input);
        $Kernel = new ApiKernel($this->Root); $Output = new \GalacticShrine\Ender\Console\Output\BufferedOutput();
        self::assertSame(0, $Kernel->Console(['devtool:storage', '--file=' . $Input], $Output));
        $Storage = ProfileStorage::Open($Bootstrap);
        try { self::assertSame(0, $Storage->Store->Revision($Snapshot['key'])); } finally { $Storage->Close(); }
        self::assertSame(0, $Kernel->Console(['devtool:storage', '--file=' . $Input, '--execute'], $Output));
        self::assertTrue(\GalacticShrine\Ender\DevTool\ProfileData::Equivalent($Profile, $this->Repository($Bootstrap)->Find($Profile['token'])));
        self::assertSame(0, $Kernel->Console(['devtool:storage', '--export=' . $Export], $Output));
        self::assertTrue(\GalacticShrine\Ender\DevTool\ProfileData::Equivalent($Snapshot, json_decode(file_get_contents($Export), true, flags: JSON_THROW_ON_ERROR)));
        self::assertSame(1, $Kernel->Console(['devtool:storage', '--file=' . $Input, '--execute'], $Output));
        self::assertSame($Before, hash_file('sha256', $Input));
        self::assertSame(200, $Kernel->Handle($this->Request('/_devtool/' . $Profile['token']))->StatusCode);
    }
    #[DataProvider('Backends')]
    public function testStoredProfilerToolbarRoutePrivacyAndDashboard(string $Backend): void
    {
        $Bootstrap = $this->Initialize($Backend);
        $Kernel = new ApiKernel($this->Root);
        $Response = $Kernel->Handle($this->Request('/hello/Luna'));
        self::assertSame(200, $Response->StatusCode);
        self::assertStringContainsString('ender-devtool-bar', $Response->Content);
        self::assertNull($Response->Header('content-length'));
        self::assertNull($Response->Header('etag'));
        $Token = $Response->Header('x-devtool-token');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $Token);
        $Profile = $this->Repository($Bootstrap)->Find($Token);
        self::assertSame('html', $Profile['route']['name']);
        self::assertSame('/hello/{name}', $Profile['route']['pattern']);
        self::assertGreaterThanOrEqual(0, $Profile['duration_ms']);
        self::assertStringNotContainsString('private-test-secret', json_encode($Profile));
        $Page = $Kernel->Handle($this->Request('/_devtool/' . $Token));
        self::assertSame(200, $Page->StatusCode);
        self::assertStringContainsString('Requête et réponse', $Page->Content);
        self::assertSame('private, no-store', $Page->Header('cache-control'));
        self::assertCount(1, $this->Repository($Bootstrap)->Recent());
        self::assertSame(200, $Kernel->Handle($this->Request('/_devtool/assets.css'))->StatusCode);
        self::assertSame(404, $Kernel->Handle($this->Request('/_devtool/../../secret'))->StatusCode);
        self::assertSame(405, $Kernel->Handle($this->Request('/_devtool', 'POST'))->StatusCode);
    }
    public function testJsonHeadErrorAndNotFoundKeepTheirSemantics(): void
    {
        $Bootstrap = $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $Json = $Kernel->Handle($this->Request('/json'));
        self::assertSame('{"ok":true}', $Json->Content);
        self::assertNotNull($Json->Header('x-devtool-link'));
        self::assertSame('', $Kernel->Handle($this->Request('/hello/Luna', 'HEAD'))->Content);
        self::assertSame('', $Kernel->Handle($this->Request('/empty'))->Content);
        $Error = $Kernel->Handle($this->Request('/error'));
        self::assertSame(500, $Error->StatusCode);
        $Profile = $this->Repository($Bootstrap)->Find($Error->Header('x-devtool-token'));
        self::assertSame(\RuntimeException::class, $Profile['exceptions'][0]['class']);
        self::assertStringNotContainsString('private-test-secret', json_encode($Profile));
        self::assertSame(404, $Kernel->Handle($this->Request('/missing'))->StatusCode);
    }
    public function testRemoteRequestsSpoofedHeadersAndProductionCannotUseDevTool(): void
    {
        $Bootstrap = $this->Initialize();
        $Remote = new Request('GET', '/hello/Luna', ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1'], Attributes: ['client_ip' => '203.0.113.2']);
        $Kernel = new ApiKernel($this->Root);
        self::assertNull($Kernel->Handle($Remote)->Header('x-devtool-token'));
        self::assertFalse(Access::Allowed(new Request('GET', '/', ['host' => 'attacker.example'], Attributes: ['client_ip' => '127.0.0.1']), 'dev'));
        self::assertFalse(Access::Allowed(new Request('GET', '/', ['host' => 'localhost']), 'dev'));
        $_SERVER['APP_ENV'] = 'prod';
        self::assertSame(200, $Kernel->Handle($this->Request('/hello/Luna'))->StatusCode);
        self::assertNull($Kernel->Handle($this->Request('/hello/Luna'))->Header('x-devtool-token'));
        self::assertSame(404, $Kernel->Handle($this->Request('/_devtool'))->StatusCode);
        self::assertSame([], $this->Repository($Bootstrap)->Recent());
    }

    public function testUnavailablePageUsesTheActiveLocaleAndKeepsTheToolbarInDevelopmentOnly(): void
    {
        $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $French = new Request('GET', '/unavailable', ['host' => 'localhost'], Query: ['lang' => 'fr'], Attributes: ['client_ip' => '127.0.0.1']);
        $Response = $Kernel->Handle($French);
        self::assertSame(503, $Response->StatusCode);
        self::assertSame('30', $Response->Header('retry-after'));
        self::assertStringContainsString('Service indisponible', $Response->Content);
        self::assertStringContainsString('ender-devtool-bar', $Response->Content);
        self::assertStringContainsString('/_devtool/assets.css', $Response->Content);
        self::assertStringNotContainsString('private-test-secret', $Response->Content);
        $English = $Kernel->Handle($this->Request('/unavailable'));
        self::assertSame('en', $English->Header('content-language'));
        self::assertStringContainsString('Service Unavailable', $English->Content);
        self::assertStringNotContainsString('Service indisponible', $English->Content);
        $Head = $Kernel->Handle($this->Request('/unavailable', 'HEAD'));
        self::assertSame(503, $Head->StatusCode);
        self::assertSame('30', $Head->Header('retry-after'));
        self::assertSame('', $Head->Content);
        $_SERVER['APP_ENV'] = 'prod';
        $Public = $Kernel->Handle($French);
        self::assertSame(503, $Public->StatusCode);
        self::assertSame('30', $Public->Header('retry-after'));
        self::assertSame('Erreur interne du serveur', $Public->Content);
        self::assertNull($Public->Header('x-ender-development-error'));
        self::assertNull($Public->Header('x-devtool-token'));
    }
    public function testProfileRetentionAndConcurrentWriteRetry(): void
    {
        mkdir($this->Root . '/store');
        $Base = new JsonStore($this->Root . '/store');
        $Store = new class($Base) implements VersionedStoreInterface {
            private bool $First = true;
            public function __construct(private VersionedStoreInterface $Base) {}
            public function Load(string $Key): array { return $this->Base->Load($Key); }
            public function Save(string $Key, int $ExpectedRevision, array $Data): int {
                if ($this->First) { $this->First = false; throw new StorageConflictException('Race'); }
                return $this->Base->Save($Key, $ExpectedRevision, $Data);
            }
        };
        $Repository = new ProfileRepository(static fn () => new ConfigurationStorage($Store), 'ring', 2, 60);
        foreach (['a', 'b', 'c'] as $Letter) { $Repository->Save(['token' => str_repeat($Letter, 32), 'created_at' => time()]); }
        self::assertCount(2, $Repository->Recent());
        self::assertNull($Repository->Find(str_repeat('a', 32)));
        self::assertNotNull($Repository->Find(str_repeat('c', 32)));
        $Repository->Save(['token' => str_repeat('d', 32), 'created_at' => time() - 120]);
        self::assertNull($Repository->Find(str_repeat('d', 32)));
    }
    public function testCustomMeasurementsAndHttpPeerAreCapturedWithoutForwardedTrust(): void
    {
        $Request = Request::FromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1']);
        self::assertSame('203.0.113.9', $Request->Attribute('client_ip'));
        $Recorder = new Recorder(); $Recorder->Start($this->Request('/'));
        self::assertSame(42, $Recorder->Measure('application', 'calculation', static fn () => 42));
        $Profile = $Recorder->Finish(new Response('ok'));
        self::assertTrue($Profile['spans'][0]['success']);
        self::assertNull($Recorder->Finish(new Response('ok')));
    }

    public function testDashboardAndToolbarRenderThroughOdysseyWithAutomaticEscaping(): void
    {
        $Bootstrap = $this->Initialize();
        $Recorder = new Recorder(); $Recorder->Start(new Request('GET', '/<script>alert(1)</script>'));
        $Profile = $Recorder->Finish(new Response('ok'));
        $Templates = new \GalacticShrine\Odyssey\Environment\Environment(new \GalacticShrine\Odyssey\Loader\ArrayLoader([
            'toolbar.odyssey' => 'ODYSSEY TOOLBAR {{ profile.path }}',
            'history.odyssey' => 'ODYSSEY HISTORY {{ filter }}',
        ]));
        $Dashboard = new \GalacticShrine\Ender\DevTool\Dashboard($this->Repository($Bootstrap), 'dev', '/_devtool', $Templates);
        self::assertSame('ODYSSEY TOOLBAR /&lt;script&gt;alert(1)&lt;/script&gt;', $Dashboard->Toolbar($Profile));
        $Next = new class implements \GalacticShrine\Ender\HttpKernel\RequestHandlerInterface {
            public function Handle(Request $Request): Response { throw new \LogicException('Dashboard must intercept its route'); }
        };
        $Request = new Request('GET', '/_devtool', ['host' => 'localhost'], Query: ['q' => '<img src=x>'], Attributes: ['client_ip' => '127.0.0.1']);
        self::assertSame('ODYSSEY HISTORY &lt;img src=x&gt;', $Dashboard->Process($Request, $Next)->Content);
        $Response = (new ApiKernel($this->Root))->Handle($this->Request('/hello/Luna'));
        self::assertStringContainsString('data-renderer="OdysseyTE"', $Response->Content);
    }
}
