<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Application\{Bootstrap, Configuration, ModuleInterface};
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\HttpKernel\Event\{RequestReceivedEvent, RouteMatchedEvent, KernelExceptionEvent, ResponseCreatedEvent};
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Translation\Contracts\TranslatorInterface;

final class DevToolModule implements ModuleInterface
{
    public function Register(Container $Services, Configuration $Configuration): void
    {
        if ($Configuration->Environment !== 'dev' || $Configuration->Get('devtool.enabled', false) !== true) { return; }
        if (!$Services->Has(HttpKernel::class) || !$Services->Has(EventDispatcher::class)) { return; }
        $Prefix = $Configuration->Get('devtool.path', '/_devtool');
        if (!is_string($Prefix) || preg_match('/\A\/_[a-z0-9_-]+\z/D', $Prefix) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid DevTool path.'),
                'ender.devtool.path_invalid',
            );
        }
        $Bootstrap = Bootstrap::FromDirectory($Configuration->ProjectDirectory);
        $Open = static fn () => ProfileStorage::Open($Bootstrap);
        if ($Services->Has(\GalacticShrine\Ender\Console\Application::class)) {
            $Services->Get(\GalacticShrine\Ender\Console\Application::class)->Add(new DevToolStorageCommand($Configuration->ProjectDirectory));
        }
        $Repository = new ProfileRepository($Open, ProfileStorage::Key($Bootstrap),
            $Configuration->Get('devtool.max_profiles', 20), $Configuration->Get('devtool.lifetime', 86400));
        $Recorder = new Recorder();
        $Kernel = $Services->Get(HttpKernel::class);
        $Dashboard = new Dashboard(
            $Repository, $Configuration->Environment, $Prefix,
            VersionCatalog: VersionCatalog::FromConfiguration($Configuration),
            Preferences: new ProfilePreferences($Configuration->ProjectDirectory . "\0" . ProfileStorage::Key($Bootstrap) . "\0" . $Prefix),
            Locale: $Kernel->Locale(...),
            Translator: static fn () => $Services->Has(TranslatorInterface::class) ? $Services->Get(TranslatorInterface::class) : null,
        );
        $Services->Set(Recorder::class, $Recorder);
        $Services->Set(ProfileRepository::class, $Repository);
        $Kernel->AddMiddleware($Dashboard);
        $DetailedTiming = method_exists($Kernel, 'SetTimingObserver');
        if ($DetailedTiming) {
            $Kernel->SetTimingObserver($Recorder->MeasurePhase(...));
        }
        $Translator = $Services->Has(TranslatorInterface::class) ? $Services->Get(TranslatorInterface::class)
            : ($Services->Has(TextManager::class) ? $Services->Get(TextManager::class) : null);
        $Events = $Services->Get(EventDispatcher::class);
        $Events->AddListener(RequestReceivedEvent::class, static function ($Event) use ($Recorder, $Prefix, $Configuration): void {
            $Recorder->Reset();
            if (Access::Allowed($Event->Request, $Configuration->Environment)
                && $Event->Request->Path !== $Prefix && !str_starts_with($Event->Request->Path, $Prefix . '/')) { $Recorder->Start($Event->Request); }
        }, 1000);
        $Events->AddListener(RouteMatchedEvent::class, static fn ($Event) => $Recorder->Route($Event->Route));
        $Events->AddListener(KernelExceptionEvent::class, static fn ($Event) => $Recorder->Exception($Event->Error));
        $Events->AddListener(KernelExceptionEvent::class, static function (KernelExceptionEvent $Event) use ($Configuration, $Kernel, $Translator): void {
            $Response = DevelopmentErrors::Response($Event->Error, $Event->Request, $Configuration->Environment,
                $Kernel->Locale(), $Translator, $Event->Response);
            if ($Response !== null) { $Event->Response = $Response; }
        }, -1000);
        $Events->AddListener(ResponseCreatedEvent::class, static function ($Event) use ($Recorder, $Repository, $Dashboard, $Prefix, $Configuration, $DetailedTiming): void {
            $Profile = $Recorder->Finish($Event->Response, !$DetailedTiming);
            if ($Profile === null) { return; }
            try { $Repository->Save($Profile); }
            catch (\Throwable) { error_log('Ender DevTool: profile persistence failed.'); return; }
            $Response = $Event->Response->WithHeader('x-devtool-token', $Profile['token'])
                ->WithHeader('x-devtool-link', $Prefix . '/' . $Profile['token'])->WithHeader('cache-control', 'private, no-store');
            if ($Configuration->Get('devtool.toolbar', true) === true && $Dashboard->ShowToolbar($Event->Request) && $Event->Request->Method !== 'HEAD'
                && $Response->StatusCode >= 200 && !in_array($Response->StatusCode, [204, 206, 304], true)
                && str_starts_with(strtolower($Response->Header('content-type', '')), 'text/html')
                && $Response->Header('content-encoding') === null && $Response->Header('content-disposition') === null
                && ($Position = strripos($Response->Content, '</body>')) !== false) {
                try { $Toolbar = $Dashboard->Toolbar($Profile, $Event->Request); }
                catch (\Throwable) {
                    error_log('Ender DevTool: Odyssey toolbar rendering failed.');
                    $Event->Response = $Response; return;
                }
                $Response->Content = substr_replace($Response->Content, $Toolbar, $Position, 0);
                foreach (array_keys($Response->Headers) as $Name) {
                    if (in_array(strtolower($Name), ['content-length', 'etag', 'content-md5'], true)) { unset($Response->Headers[$Name]); }
                }
            }
            $Event->Response = $Response;
        }, -1000);
    }
}
