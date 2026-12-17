<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool\Tests;

use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, ConfigurationStorage};
use GalacticShrine\Ender\DevTool\{Access, DevToolModule, ProfileRepository, ProfileStorage, Recorder};
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request, Response};
use GalacticShrine\Ender\Storage\{JsonStore, VersionedStoreInterface};
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * [EN] Counts HTTP attempts without opening a connection during the test.
 * [FR] Compte les tentatives HTTP sans ouvrir de connexion pendant le test.
 */
final class DevBarNetworkProbe {

    public mixed $context;
    public static int $Calls = 0;

    public function url_stat(string $Path, int $Flags): false {

        ++self::$Calls;
        return false;
    }

    public function stream_open(string $Path, string $Mode, int $Options, ?string &$OpenedPath): false {

        ++self::$Calls;
        return false;
    }
}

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
    private function Initialize(string $Backend = 'json', array $DevTool = []): Bootstrap
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml missing.'); }
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . ($Backend === 'sqlite' ? '/settings/config.sqlite' : '/config-store');
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Storage = $Bootstrap->Open(true);
        $Document = ['schema' => 1, 'parameters' => ['framework' => ['locale' => 'fr', 'locales' => ['fr', 'en']], 'devtool' => $DevTool + ['enabled' => true]], 'modules' => [DevToolModule::class => ['all' => true]],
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
        $Spans = array_column($Profile['spans'], null, 'category');
        if (method_exists(\GalacticShrine\Ender\HttpKernel\HttpKernel::class, 'SetTimingObserver')) {
            self::assertSame('html · /hello/{name}', $Spans['routing']['label']);
            self::assertSame(ProfileController::class . '::Html', $Spans['controller']['label']);
            self::assertStringNotContainsString('Luna', $Spans['routing']['label']);
        } else {
            self::assertSame('http', $Spans['phase']['label']);
            self::assertSame(0.0, $Spans['phase']['start_ms']);
            self::assertArrayNotHasKey('controller', $Spans);
        }
        self::assertGreaterThanOrEqual(0, $Profile['duration_ms']);
        self::assertStringNotContainsString('private-test-secret', json_encode($Profile));
        $Page = $Kernel->Handle($this->Request('/_devtool/' . $Token));
        self::assertSame(200, $Page->StatusCode);
        self::assertStringContainsString('Requête et réponse', $Page->Content);
        self::assertStringContainsString('Chronologie', $Page->Content);
        self::assertStringNotContainsString('/timeline.js', $Page->Content);
        self::assertStringNotContainsString('script-src', $Page->Header('content-security-policy'));
        $Page = $Kernel->Handle($this->Request('/_devtool/' . $Token . '/timeline'));
        self::assertSame(200, $Page->StatusCode);
        self::assertStringContainsString('data-dt-minimum', $Page->Content);
        self::assertStringContainsString('dt-chart-phase', $Page->Content);
        self::assertStringContainsString('data-dt-timeline-rows', $Page->Content);
        self::assertStringContainsString('/_devtool/timeline.js', $Page->Content);
        self::assertStringContainsString("script-src 'self'", $Page->Header('content-security-policy'));
        $Script = $Kernel->Handle($this->Request('/_devtool/timeline.js'));
        self::assertSame(200, $Script->StatusCode);
        self::assertStringStartsWith('text/javascript', $Script->Header('content-type'));
        $Index = $Kernel->Handle($this->Request('/_devtool'));
        self::assertStringNotContainsString('/_devtool/timeline.js', $Index->Content);
        self::assertStringNotContainsString('script-src', $Index->Header('content-security-policy'));
        self::assertStringNotContainsString('dt-chart-phase', $Response->Content);
        $Page = $Kernel->Handle($this->Request('/_devtool/' . $Token . '/environment'));
        self::assertStringContainsString('PHP ' . PHP_VERSION, $Page->Content);
        self::assertSame(1, substr_count($Page->Content, 'PHP ' . PHP_VERSION));
        self::assertStringNotContainsString('PHP ' . PHP_VERSION, $Response->Content);
        self::assertSame('private, no-store', $Page->Header('cache-control'));
        self::assertCount(1, $this->Repository($Bootstrap)->Recent());
        self::assertSame(200, $Kernel->Handle($this->Request('/_devtool/assets.css'))->StatusCode);
        self::assertSame(404, $Kernel->Handle($this->Request('/_devtool/../../secret'))->StatusCode);
        self::assertSame(405, $Kernel->Handle($this->Request('/_devtool', 'POST'))->StatusCode);
    }
    public function testSqlChartRendersOnlyOnProfileWhenQueriesWereCaptured(): void
    {
        $Bootstrap = $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $Recorder = new Recorder();
        $Recorder->Start($this->Request('/sql-fixture'));
        $Label = Recorder::SqlLabel("SELECT 'private-test-secret'");
        $Recorder->Measure('sql', $Label, static fn () => null);
        $Recorder->Measure('sql', $Label, static fn () => null);
        $Profile = $Recorder->Finish(new Response(''));
        $this->Repository($Bootstrap)->Save($Profile);
        $Page = $Kernel->Handle($this->Request('/_devtool/' . $Profile['token'] . '/sql'));
        self::assertSame(200, $Page->StatusCode);
        self::assertStringContainsString('Requêtes les plus lentes', $Page->Content);
        self::assertStringContainsString('2 exécution(s)', $Page->Content);
        self::assertStringContainsString('dt-chart-sql', $Page->Content);
        self::assertStringNotContainsString('private-test-secret', $Page->Content);
        $Response = $Kernel->Handle($this->Request('/hello/Luna'));
        $NoSql = $Kernel->Handle($this->Request($Response->Header('x-devtool-link') . '/sql'));
        self::assertStringNotContainsString('dt-chart-sql', $NoSql->Content);
    }

    public function testSettingsReturnKeepsTheSameProfileAndRejectsAnExternalDestination(): void
    {
        $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $Home = $Kernel->Handle($this->Request('/hello/Luna'));
        $ProfileUrl = $Home->Header('x-devtool-link');
        $Profile = basename($ProfileUrl);
        $Attributes = ['client_ip' => '127.0.0.1'];
        $Headers = ['host' => 'localhost:8080'];
        $SettingsPath = '/_devtool/settings';
        $Page = $Kernel->Handle($this->Request($ProfileUrl . '/sql'));
        self::assertStringContainsString('profile=' . $Profile . '&amp;panel=sql', $Page->Content);
        $Form = $Kernel->Handle(new Request('GET', $SettingsPath, $Headers,
            Query: ['profile' => $Profile, 'panel' => 'sql'], Attributes: $Attributes));
        self::assertStringContainsString('href="' . $ProfileUrl . '/sql"', $Form->Content);
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]{64})"/', $Form->Content, $Token));
        $Headers += ['cookie' => explode(';', $Form->Header('set-cookie'))[0],
            'content-type' => 'application/x-www-form-urlencoded', 'sec-fetch-site' => 'same-origin'];
        $Fields = ['token' => $Token[1], 'action' => 'save', 'history_limit' => '10', 'return_profile' => $Profile];
        foreach ([
            ['return_panel' => 'sql', 'panel_sql' => '1', 'expected' => $ProfileUrl . '/sql'],
            ['return_panel' => 'sql', 'expected' => $ProfileUrl],
            ['return_panel' => '//outside.invalid', 'expected' => $SettingsPath . '?saved=1'],
        ] as $Case) {
            $Expected = $Case['expected']; unset($Case['expected']);
            $Post = $Kernel->Handle(new Request('POST', $SettingsPath, $Headers, http_build_query($Fields + $Case), Attributes: $Attributes));
            self::assertSame(303, $Post->StatusCode);
            self::assertSame($Expected, $Post->Header('location'));
        }
    }

    public function testSettingsPersistOnlyDisplayPreferencesAndRejectCrossSiteWrites(): void
    {
        $Bootstrap = $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $Attributes = ['client_ip' => '127.0.0.1'];
        $Headers = ['host' => 'localhost:8080'];
        $Path = '/_devtool/settings';
        $Oldest = null;
        for ($Index = 0; $Index < 11; ++$Index) {
            $Rsp = $Kernel->Handle($this->Request('/hello/Luna'));
            $Oldest ??= $Rsp->Header('x-devtool-link');
        }
        $Settings = $Kernel->Handle(new Request('GET', $Path, $Headers, Attributes: $Attributes));
        self::assertSame(200, $Settings->StatusCode);
        self::assertStringContainsString('Paramètres du profileur', $Settings->Content);
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]{64})"/', $Settings->Content, $Token));
        self::assertStringContainsString('Adapter à la fenêtre', $Settings->Content);
        $Csrf = explode(';', $Settings->Header('set-cookie'))[0];
        $PostHeaders = $Headers + ['cookie' => $Csrf, 'content-type' => 'application/x-www-form-urlencoded', 'sec-fetch-site' => 'same-origin'];
        $Body = http_build_query(['token' => $Token[1], 'action' => 'save', 'history_limit' => '10', 'width' => 'fluid', 'panel_route' => '1']);
        $CrossSite = $Kernel->Handle(new Request('POST', $Path, $PostHeaders + ['origin' => 'https://example.invalid'], $Body, Attributes: $Attributes));
        self::assertSame(403, $CrossSite->StatusCode);
        $WithoutToken = $Kernel->Handle(new Request('POST', $Path, $PostHeaders, 'action=reset', Attributes: $Attributes));
        self::assertSame(403, $WithoutToken->StatusCode);
        $Saved = $Kernel->Handle(new Request('POST', $Path, $PostHeaders, $Body, Attributes: $Attributes));
        self::assertSame(303, $Saved->StatusCode);
        $Cookie = explode(';', $Saved->Header('set-cookie'))[0];
        $Browser = $Headers + ['cookie' => $Cookie];
        $Page = $Kernel->Handle(new Request('GET', '/_devtool', $Browser, Attributes: $Attributes));
        self::assertSame(10, substr_count($Page->Content, '>/hello/Luna</a>'));
        self::assertStringContainsString('dt-width-fluid', $Page->Content);
        self::assertCount(11, $this->Repository($Bootstrap)->Recent());
        $Profile = $Kernel->Handle(new Request('GET', $Oldest, $Browser, Attributes: $Attributes));
        self::assertSame(200, $Profile->StatusCode);
        self::assertStringContainsString('href="' . $Oldest . '/route"', $Profile->Content);
        self::assertStringNotContainsString('href="' . $Oldest . '/timeline"', $Profile->Content);
        self::assertStringNotContainsString('href="' . $Oldest . '/timeline"', $Page->Content);
        $Route = $Kernel->Handle(new Request('GET', $Oldest . '/route', $Browser, Attributes: $Attributes));
        self::assertStringContainsString('id="route"', $Route->Content);
        $Disabled = $Kernel->Handle(new Request('GET', $Oldest . '/timeline', $Browser, Attributes: $Attributes));
        self::assertSame(404, $Disabled->StatusCode);
        self::assertStringNotContainsString('script-src', $Disabled->Header('content-security-policy'));
        self::assertStringNotContainsString('id="timeline"', $Profile->Content);
        self::assertStringNotContainsString('/timeline.js', $Profile->Content);
        $Application = $Kernel->Handle(new Request('GET', '/hello/Luna', $Browser, Attributes: $Attributes));
        self::assertStringNotContainsString('ender-devtool-bar', $Application->Content);
        self::assertNotNull($Application->Header('x-devtool-token'));
        $Reset = $Kernel->Handle(new Request('POST', $Path, $PostHeaders, 'action=reset&token=' . $Token[1], Attributes: $Attributes));
        self::assertSame(303, $Reset->StatusCode);
        self::assertStringContainsString('Max-Age=0', $Reset->Header('set-cookie'));
        $Remote = $Kernel->Handle(new Request('GET', $Path, $Headers, Attributes: ['client_ip' => '192.0.2.1']));
        self::assertSame(404, $Remote->StatusCode);
    }

    #[Test]
    public function TestPanelNavigationAndRestrictedScriptPolicy(): void {

        $Bootstrap = $this->Initialize(DevTool: ['path' => '/_tools']);
        $Kernel = new ApiKernel($this->Root);
        $Response = $Kernel->Handle($this->Request('/hello/Luna'));
        $Base = $Response->Header('x-devtool-link');
        self::assertSame('/_tools/' . $Response->Header('x-devtool-token'), $Base);
        $History = $Kernel->Handle($this->Request('/_tools'));
        $Pages = [
            '' => 'Vue d’ensemble', '/request' => 'Taille avant DevBar', '/timeline' => 'data-dt-timeline-rows',
            '/route' => '/hello/{name}', '/sql' => 'Aucune requête SQL collectée.',
            '/exceptions' => 'Aucune exception interceptée.', '/environment' => 'PHP ' . PHP_VERSION,
        ];

        foreach ($Pages as $Suffix => $Marker) {
            $Url = $Base . $Suffix;
            $Link = 'href="' . $Url . '"';
            self::assertStringContainsString($Link, $Response->Content);
            self::assertStringContainsString($Link, $History->Content);

            $Page = $Kernel->Handle($this->Request($Url));
            self::assertSame(200, $Page->StatusCode, $Suffix);
            self::assertSame(1, substr_count($Page->Content, 'aria-current="page"'));
            self::assertStringContainsString($Link . ' aria-current="page"', $Page->Content);
            self::assertStringContainsString($Marker, $Page->Content);
            self::assertStringContainsString('<code>' . $Response->Header('x-devtool-token') . '</code>', $Page->Content);
            self::assertStringContainsString('dt-badge dt-ok">200', $Page->Content);
            self::assertStringNotContainsString('private-test-secret', $Page->Content);
            self::assertStringNotContainsString('session=', $Page->Content);
            self::assertNull($Page->Header('set-cookie'));
            self::assertSame('private, no-store', $Page->Header('cache-control'));
            $Policy = $Page->Header('content-security-policy');
            self::assertStringContainsString("default-src 'none'", $Policy);
            self::assertStringNotContainsString('unsafe-', $Policy);
            self::assertSame($Suffix === '/timeline', str_contains($Page->Content, '<script'));
            self::assertSame($Suffix === '/timeline', str_contains($Policy, "script-src 'self'"));
            self::assertSame('', $Kernel->Handle($this->Request($Url, 'HEAD'))->Content);
        }

        foreach (['/unknown', '/sql/route', '/SQL', '/timeline/', '/..', '/%2E%2E', '//sql', 'a', '/'] as $Suffix) {
            $Page = $Kernel->Handle($this->Request($Base . $Suffix));
            self::assertSame(404, $Page->StatusCode, $Suffix);
            self::assertStringNotContainsString('script-src', $Page->Header('content-security-policy'));
        }

        self::assertSame(404, $Kernel->Handle($this->Request('/_tools/' . str_repeat('0', 32) . '/route'))->StatusCode);
        self::assertSame(405, $Kernel->Handle($this->Request($Base . '/sql', 'POST'))->StatusCode);
        $External = new Request('GET', $Base . '/timeline', ['host' => 'localhost'], Attributes: ['client_ip' => '192.0.2.1']);
        self::assertSame(404, $Kernel->Handle($External)->StatusCode);
        self::assertCount(1, $this->Repository($Bootstrap)->Recent());
    }

    #[Test]
    public function TestUntimedSpansAndEscapedDiagnosticsStayOnTheirPanels(): void {

        $Bootstrap = $this->Initialize();
        $Kernel = new ApiKernel($this->Root);
        $Recorder = new Recorder();
        $Recorder->Start($this->Request('/<img>'));
        $Recorder->Span('controller', '<handler>', 1.25, true);
        $Recorder->Span('sql', Recorder::SqlLabel("SELECT 'private-test-secret'"), 2, true);
        $Recorder->Exception(new \RuntimeException('private-test-secret'));
        $Profile = $Recorder->Finish(new Response('', 500));
        $Profile['exceptions'][0]['trace'] = [['file' => '<frame>', 'line' => 17, 'call' => '<call>']];
        $this->Repository($Bootstrap)->Save($Profile);

        $Base = '/_devtool/' . $Profile['token'];
        $Timeline = $Kernel->Handle($this->Request($Base . '/timeline'));
        self::assertStringContainsString('Opérations sans début enregistré', $Timeline->Content);
        self::assertStringContainsString('&lt;handler&gt;', $Timeline->Content);
        self::assertStringContainsString('1.250 ms', $Timeline->Content);
        self::assertStringNotContainsString('/timeline.js', $Timeline->Content);
        self::assertStringNotContainsString('data-dt-start=', $Timeline->Content);
        self::assertStringNotContainsString('script-src', $Timeline->Header('content-security-policy'));
        self::assertStringNotContainsString('private-test-secret', $Timeline->Content);
        self::assertStringNotContainsString('&lt;frame&gt;', $Timeline->Content);
        $Errors = $Kernel->Handle($this->Request($Base . '/exceptions'));
        self::assertStringContainsString('dt-badge dt-error">500', $Errors->Content);
        self::assertStringContainsString('&lt;img&gt;', $Errors->Content);
        self::assertStringContainsString('&lt;frame&gt;', $Errors->Content);
        self::assertStringContainsString('&lt;call&gt;', $Errors->Content);
        self::assertStringNotContainsString('private-test-secret', $Errors->Content);
        self::assertStringNotContainsString('SELECT', $Errors->Content);
        self::assertStringContainsString('Aucune route enregistrée.', $Kernel->Handle($this->Request($Base . '/route'))->Content);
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
        $ExceptionUrl = $Error->Header('x-devtool-link') . '/exceptions';
        self::assertStringContainsString('href="' . $ExceptionUrl . '"', $Error->Content);
        $Diagnostic = $Kernel->Handle($this->Request($ExceptionUrl));
        self::assertSame(200, $Diagnostic->StatusCode);
        self::assertStringContainsString('RuntimeException', $Diagnostic->Content);
        self::assertStringContainsString('DevToolTest.php', $Diagnostic->Content);
        self::assertStringNotContainsString('private-test-secret', $Diagnostic->Content);
        self::assertStringNotContainsString(__DIR__, $Diagnostic->Content);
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

    /**
     * [EN] A network address supplied as a snapshot never reaches a stream wrapper.
     * [FR] Une adresse distante fournie comme instantané n’atteint jamais un flux réseau.
     */
    #[Test]
    public function TestDevBarNeverFetchesRemoteVersions(): void {

        $this->Initialize('json', ['version_catalog' => 'https://example.invalid/versions.json']);
        DevBarNetworkProbe::$Calls = 0;
        $Replaced = [];
        try {
            foreach (['http', 'https'] as $Protocol) {
                if (!in_array($Protocol, stream_get_wrappers(), true)) {
                    continue;
                }
                self::assertTrue(stream_wrapper_unregister($Protocol));
                $Replaced[] = $Protocol;
                self::assertTrue(stream_wrapper_register($Protocol, DevBarNetworkProbe::class));
            }

            $Kernel = new ApiKernel($this->Root);
            foreach (['/hello/Luna', '/unavailable'] as $Path) {
                $Html = $Kernel->Handle($this->Request($Path))->Content;
                self::assertStringContainsString('ender-devtool-bar', $Html);
                self::assertStringNotContainsString('PHP ' . PHP_VERSION, $Html);
                self::assertStringNotContainsString('dt-patch', $Html);
                self::assertStringNotContainsString('example.invalid', $Html);
            }
        } finally {
            foreach ($Replaced as $Protocol) {
                stream_wrapper_restore($Protocol);
            }
        }
        self::assertSame(0, DevBarNetworkProbe::$Calls);
    }

    /**
     * [EN] A saved request keeps its original PHP version when viewed from another runtime.
     * [FR] Une requête conservée garde sa version PHP d’origine lors d’une consultation ultérieure.
     */
    #[Test]
    public function TestProfileShowsRecordedPhpOnceInTheEnvironment(): void {

        $Bootstrap = $this->Initialize();
        $Recorder = new Recorder();
        $Recorder->Start($this->Request('/archived'));
        $Profile = $Recorder->Finish(new Response('ok'));
        $Profile['php'] = PHP_MINOR_VERSION === 4 ? '8.5.10' : '8.4.28';
        $this->Repository($Bootstrap)->Save($Profile);

        $Page = (new ApiKernel($this->Root))->Handle($this->Request('/_devtool/' . $Profile['token'] . '/environment'));
        self::assertSame(200, $Page->StatusCode);
        self::assertStringContainsString('PHP ' . $Profile['php'], $Page->Content);
        self::assertSame(1, substr_count($Page->Content, 'PHP '));
        self::assertStringNotContainsString('PHP ' . PHP_VERSION, $Page->Content);
        self::assertStringNotContainsString('<br>Odyssey TE ', $Page->Content);
        $History = (new ApiKernel($this->Root))->Handle($this->Request('/_devtool'));
        self::assertStringContainsString('Environnement dev</span>', $History->Content);
        self::assertStringNotContainsString('<br>Ender ', $History->Content);
        self::assertStringNotContainsString('<br>Odyssey TE ', $History->Content);
    }

    /**
     * [EN] Reads the snapshot outside the SQL schema and keeps production responses clean.
     * [FR] Lit l’instantané hors du schéma SQL et préserve les réponses de production.
     */
    #[Test]
    public function TestVersionSnapshotWithStructuredConfiguration(): void {

        $_SERVER['ENDER_CONFIG_LAYOUT'] = 'tables';
        $_SERVER['ENDER_DEVTOOL_VERSION_CATALOG'] = 'snapshot.json';
        $Next = $this->OdysseyPatch(1);
        file_put_contents($this->Root . '/snapshot.json', json_encode([
            'schema' => 1, 'packages' => ['galactic-shrine/odyssey' => [$Next ?? '0.1.1'], 'php' => [PHP_VERSION]],
        ], JSON_THROW_ON_ERROR));
        $Bootstrap = $this->Initialize('sqlite');
        $Kernel = new ApiKernel($this->Root);
        $Html = $Kernel->Handle($this->Request('/hello/Luna'))->Content;
        self::assertStringNotContainsString('PHP ' . PHP_VERSION, $Html);
        if ($Next === null) {
            self::assertStringNotContainsString('dt-patch', $Html);
        } else {
            self::assertStringContainsString('<strong class="dt-patch"> → ' . $Next . '</strong>', $Html);
        }

        $_SERVER['APP_ENV'] = 'prod';
        $Response = (new ApiKernel($this->Root))->Handle($this->Request('/hello/Luna'));
        self::assertNull($Response->Header('x-devtool-token'));
        self::assertStringNotContainsString('ender-devtool-bar', $Response->Content);
        self::assertStringNotContainsString(PHP_VERSION, $Response->Content);
        $Dashboard = new \GalacticShrine\Ender\DevTool\Dashboard($this->Repository($Bootstrap), 'prod', '/_devtool');
        self::assertSame('', $Dashboard->Toolbar([]));
    }

    /**
     * [EN] Missing or damaged files leave the installed versions visible.
     * [FR] Un fichier absent ou endommagé laisse les versions installées visibles.
     */
    #[Test]
    public function TestMissingOrInvalidSnapshotLeavesInstalledVersionsVisible(): void {

        $this->Initialize('json', ['version_catalog' => 'versions.json']);
        foreach ([null, '{', '{"schema":2,"packages":{}}'] as $Json) {
            if ($Json !== null) {
                file_put_contents($this->Root . '/versions.json', $Json);
            }

            $Html = (new ApiKernel($this->Root))->Handle($this->Request('/hello/Luna'))->Content;
            self::assertStringNotContainsString('PHP ' . PHP_VERSION, $Html);
            self::assertStringNotContainsString('dt-patch', $Html);
            foreach (['ender/framework' => 'Ender', 'galactic-shrine/odyssey' => 'Odyssey TE'] as $Package => $Label) {
                if (\Composer\InstalledVersions::isInstalled($Package)) {
                    $Version = \Composer\InstalledVersions::getPrettyVersion($Package);
                    if ($Version !== null) {
                        self::assertStringContainsString($Label . ' ' . htmlspecialchars($Version), $Html);
                    }
                }
            }
        }
    }

    /**
     * [EN] An inline list takes priority over a local snapshot without modifying either source.
     * [FR] Une liste intégrée prime sur l’instantané local sans modifier les deux sources.
     */
    #[Test]
    public function TestInlineVersionsStillWorkWithAConfiguredFile(): void {

        $_SERVER['ENDER_DEVTOOL_VERSION_CATALOG'] = 'versions.json';
        $FilePatch = $this->OdysseyPatch(1) ?? '0.1.1';
        $InlinePatch = $this->OdysseyPatch(2);
        $Catalog = ['schema' => 1, 'packages' => ['galactic-shrine/odyssey' => [$FilePatch]]];
        file_put_contents($this->Root . '/versions.json', json_encode($Catalog, JSON_THROW_ON_ERROR));
        $this->Initialize('json', ['version_catalog' => ['galactic-shrine/odyssey' => [$InlinePatch ?? '0.1.2']]]);
        $Html = (new ApiKernel($this->Root))->Handle($this->Request('/hello/Luna'))->Content;
        if ($InlinePatch === null) {
            self::assertStringNotContainsString('dt-patch', $Html);
        } else {
            self::assertStringContainsString(' → ' . $InlinePatch . '</strong>', $Html);
        }
        self::assertStringNotContainsString(' → ' . $FilePatch . '</strong>', $Html);
    }

    /**
     * [EN] Generates a synthetic next patch only for a stable Composer version.
     * [FR] Génère un correctif fictif uniquement pour une version Composer stable.
     */
    private function OdysseyPatch(int $Offset): ?string {

        $Version = \Composer\InstalledVersions::getPrettyVersion('galactic-shrine/odyssey');
        if ($Version === null || !preg_match('/\Av?(\d+\.\d+\.)(\d+)\z/D', $Version, $Parts)) {
            return null;
        }

        return $Parts[1] . ((int) $Parts[2] + $Offset);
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
        $English = $Kernel->Handle(new Request('GET', '/unavailable', ['host' => 'localhost'],
            Query: ['lang' => 'en'], Attributes: ['client_ip' => '127.0.0.1']));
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
        self::assertContains($Public->Content, ['Erreur interne du serveur', 'Internal Server Error']);
        self::assertStringNotContainsString('private-test-secret', $Public->Content);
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
        self::assertStringNotContainsString('PHP', $Response->Content);
        self::assertStringNotContainsString(PHP_VERSION, $Response->Content);
        $History = (new ApiKernel($this->Root))->Handle($this->Request('/_devtool'));
        self::assertStringContainsString('Environnement dev</span>', $History->Content);
        self::assertStringNotContainsString('PHP ' . PHP_VERSION, $History->Content);
    }
}
