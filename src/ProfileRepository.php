<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Application\ConfigurationStorage;
use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;

/** Bounded history over the selected adapter: relational SQL or versioned JSON/YAML files. */
final readonly class ProfileRepository
{
    /** @param \Closure():ConfigurationStorage $Open */
    public function __construct(private \Closure $Open, private string $Key, private int $Limit = 20, private int $Lifetime = 86400)
    {
        DocumentCodec::CheckKey($Key);
        if ($Limit < 1 || $Limit > 100 || $Lifetime < 60 || $Lifetime > 604800) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid DevTool retention.'),
                'ender.devtool.retention_invalid',
            );
        }
    }

    public function Recent(): array
    {
        $Storage = ($this->Open)();
        try {
            return array_values(array_filter($Storage->Store->Load($this->Key)['data']['profiles'] ?? [],
                fn (array $Profile) => ($Profile['created_at'] ?? 0) >= time() - $this->Lifetime));
        } finally { $Storage->Close(); }
    }

    public function Find(string $Token): ?array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $Token) !== 1) { return null; }
        foreach ($this->Recent() as $Profile) { if ($Profile['token'] === $Token) { return $Profile; } }
        return null;
    }

    public function Save(array $Profile): void
    {
        $Storage = ($this->Open)();
        try {
            if ($Storage->Store instanceof SqlProfileStore && !$Storage->Store->SupportsSpanTiming()) {
                foreach ($Profile['spans'] as &$Span) { unset($Span['start_ms'], $Span['source']); }
                unset($Span);
            }
            if (isset($Profile['versions']) && $Storage->Store instanceof SqlProfileStore && !$Storage->Store->SupportsProfileVersions()) {
                unset($Profile['versions']);
            }
            for ($Attempt = 0; $Attempt < 5; ++$Attempt) {
                $Snapshot = $Storage->Store->Load($this->Key);
                $Profiles = array_values(array_filter($Snapshot['data']['profiles'] ?? [],
                    fn (array $Item) => ($Item['created_at'] ?? 0) >= time() - $this->Lifetime));
                array_unshift($Profiles, $Profile);
                $Profiles = array_slice($Profiles, 0, $this->Limit);
                // The storage document's byte/depth limits apply independently of the requested count.
                while (true) {
                    try { DocumentCodec::Encode(['profiles' => $Profiles]); break; }
                    catch (\InvalidArgumentException $Error) {
                        if (count($Profiles) <= 1) { throw $Error; }
                        array_pop($Profiles);
                    }
                }
                try { $Storage->Store->Save($this->Key, $Snapshot['revision'], ['profiles' => $Profiles]); return; }
                catch (StorageConflictException $Error) { if ($Attempt === 4) { throw $Error; } }
            }
        } finally { $Storage->Close(); }
    }
}
