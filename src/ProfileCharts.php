<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

final class ProfileCharts
{
    /** [EN] Build graph coordinates only from measurements that have a recorded start.
     *  [FR] Calculer les coordonnées uniquement à partir de mesures avec un début enregistré. */
    public static function Timeline(array $Spans, float $Duration, array $Labels = []): array
    {
        $Rows = [];
        $Names = ['routing' => $Labels['routing'] ?? 'Routage', 'controller' => $Labels['controller'] ?? 'Contrôleur',
            'odyssey' => $Labels['odyssey_render'] ?? 'Rendu Odyssey', 'http' => $Labels['http_processing'] ?? 'Traitement HTTP'];
        foreach ($Spans as $Span) {
            if (!isset($Span['start_ms'])) { continue; }
            $Start = min($Duration, max(0.0, $Span['start_ms']));
            $End = min($Duration, $Start + max(0.0, $Span['duration_ms']));
            $Scale = 1000 / max(0.001, $Duration);
            $Category = $Span['category'];
            $Kind = $Category === 'phase' ? $Span['label'] : $Category;
            $Type = $Names[$Kind] ?? ($Category === 'sql' ? 'SQL' : ($Category === 'phase' ? ($Labels['phase'] ?? 'Phase') : ($Labels['measurement'] ?? 'Mesure')));
            $Rows[] = [
                'label' => $Type,
                'subject' => $Category === 'phase' ? '' : $Span['label'],
                'source' => $Span['source'] ?? ($Category === 'sql' ? ($Labels['source_unknown'] ?? 'Provenance non instrumentée') : ''),
                'kind' => $Kind !== 'http' && (isset($Names[$Kind]) || $Kind === 'sql') ? $Kind : 'custom',
                'start' => $Start, 'start_display' => number_format($Start, 3, '.', ''),
                'duration_display' => number_format($Span['duration_ms'], 3, '.', ''),
                'success' => $Span['success'], 'x' => round($Start * $Scale, 3),
                'width' => round(($End - $Start) * $Scale, 3),
            ];
        }
        usort($Rows, static fn (array $Left, array $Right): int => $Left['start'] <=> $Right['start']);
        return $Rows;
    }

    /** [EN] Group captured SQL shapes by their existing redacted labels.
     *  [FR] Regrouper les formes SQL collectées par leurs libellés déjà masqués. */
    public static function Sql(array $Spans): array
    {
        $Groups = []; $Total = 0.0;
        foreach ($Spans as $Span) {
            if ($Span['category'] !== 'sql') { continue; }
            $Label = $Span['label']; $Duration = $Span['duration_ms']; $Total += $Duration;
            $Source = $Span['source'] ?? 'Provenance non instrumentée';
            $Key = $Label . "\0" . $Source;
            $Group = $Groups[$Key] ?? ['label' => $Label, 'source' => $Source, 'count' => 0, 'peak' => 0.0, 'total' => 0.0, 'errors' => 0];
            ++$Group['count'];
            $Group['peak'] = max($Group['peak'], $Duration);
            $Group['total'] += $Duration;
            $Group['errors'] += $Span['success'] ? 0 : 1;
            $Groups[$Key] = $Group;
        }
        usort($Groups, static fn (array $Left, array $Right): int =>
            ($Right['peak'] <=> $Left['peak']) ?: ($Right['total'] <=> $Left['total']) ?: strcmp($Left['label'], $Right['label']));
        $Scale = 1000 / max(0.001, $Groups[0]['peak'] ?? 0.0);
        $Rows = [];
        foreach (array_slice($Groups, 0, 5) as $Group) {
            $Group['width'] = round($Group['peak'] * $Scale, 3);
            $Group['peak_display'] = number_format($Group['peak'], 3, '.', '');
            $Group['total_display'] = number_format($Group['total'], 3, '.', '');
            $Rows[] = $Group;
        }
        return ['rows' => $Rows, 'total_display' => number_format($Total, 3, '.', '')];
    }
}
