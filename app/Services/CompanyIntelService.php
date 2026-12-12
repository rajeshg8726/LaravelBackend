<?php

namespace App\Services;

use App\Models\InterviewRound;
use Illuminate\Support\Collection;

/**
 * Answers "what does this company actually test, and in what order".
 *
 * The problem this exists for, in a candidate's own words: "every company was
 * looking for a completely different ideal candidate. One interview would focus
 * entirely on how clearly I communicated, the next would grill me on core
 * technical fundamentals, and another expected me to be an AI-powered,
 * fast-executing machine." She concluded she had been "scrambling and reshaping
 * my prep for every single job description" — because there was nothing telling
 * her what any specific loop contained.
 *
 * Nobody publishes this. But our own users sit these loops, and the tracker is
 * already open in front of them when it happens. Each logged round is one
 * observation; aggregated, they become the only honest answer available.
 *
 * Privacy: this only ever emits aggregates and never identifies who reported
 * what. Companies with too few reports return "not enough data" rather than
 * exposing a single person's experience as though it were a pattern.
 */
class CompanyIntelService
{
    /** Below this many reports, one person's bad day would look like company policy. */
    public const MIN_REPORTS = 3;

    public function forCompany(string $companyName): array
    {
        $key = InterviewRound::normaliseCompany($companyName);

        $rounds = InterviewRound::where('company_key', $key)->get();

        // Distinct loops, not distinct rounds — five rounds from one candidate
        // is one data point about the process, not five.
        $reporterCount = $rounds->pluck('application_id')->unique()->count();

        if ($reporterCount < self::MIN_REPORTS) {
            return [
                'company_name'    => $companyName,
                'has_enough_data' => false,
                'reports'         => $reporterCount,
                'min_reports'     => self::MIN_REPORTS,
                'message'         => $reporterCount === 0
                    ? sprintf(
                        'No one has logged an interview loop here yet. Once %d candidates do, '
                        . 'we will show what this company actually tests and in what order.',
                        self::MIN_REPORTS
                    )
                    : sprintf(
                        'Only %d candidate%s logged an interview loop here so far. We need at '
                        . 'least %d before we will describe a pattern — one person\'s experience '
                        . 'is not a company\'s process.',
                        $reporterCount,
                        $reporterCount === 1 ? ' has' : 's have',
                        self::MIN_REPORTS
                    ),
                'stages'          => [],
            ];
        }

        return [
            'company_name'     => $rounds->first()->company_name ?? $companyName,
            'has_enough_data'  => true,
            'reports'          => $reporterCount,
            'total_rounds'     => $rounds->count(),
            'typical_length'   => $this->typicalLoopLength($rounds),
            'stages'           => $this->stages($rounds),
            'emphasis'         => $this->emphasis($rounds),
            'hardest_round'    => $this->hardestRound($rounds),
            'topics'           => $this->commonTopics($rounds),
        ];
    }

    /** Companies with enough reports to be worth browsing. */
    public function directory(int $limit = 40): array
    {
        $rows = InterviewRound::selectRaw(
            'company_key, MAX(company_name) as company_name, '
            . 'COUNT(DISTINCT application_id) as reports, COUNT(*) as rounds'
        )
            ->groupBy('company_key')
            ->havingRaw('COUNT(DISTINCT application_id) >= ?', [self::MIN_REPORTS])
            ->orderByDesc('reports')
            ->limit($limit)
            ->get();

        return $rows->map(fn ($r) => [
            'company_key'  => $r->company_key,
            'company_name' => $r->company_name,
            'reports'      => (int) $r->reports,
            'rounds'       => (int) $r->rounds,
        ])->all();
    }

    /**
     * What happens at each position in the loop. Reported as a share, because
     * companies run variants and pretending otherwise would be a false promise.
     */
    private function stages(Collection $rounds): array
    {
        $byPosition = $rounds->groupBy('round_number')->sortKeys();
        $out = [];

        foreach ($byPosition as $position => $group) {
            $types = $group->groupBy('round_type')
                ->map(fn ($g) => $g->count())
                ->sortDesc();

            $total = $group->count();
            $variants = [];
            foreach ($types as $type => $count) {
                $variants[] = [
                    'type'  => $type,
                    'label' => InterviewRound::roundTypeLabel($type),
                    'share' => (int) round(($count / $total) * 100),
                    'count' => $count,
                ];
            }

            $out[] = [
                'round_number' => (int) $position,
                'most_common'  => $variants[0]['label'] ?? 'Unknown',
                'variants'     => $variants,
                'observations' => $total,
            ];
        }

        return $out;
    }

    private function typicalLoopLength(Collection $rounds): int
    {
        $perApplication = $rounds->groupBy('application_id')->map(fn ($g) => $g->max('round_number'));

        if ($perApplication->isEmpty()) {
            return 0;
        }

        // Median resists one outlier loop that dragged to eight rounds.
        $values = $perApplication->values()->sort()->values();
        $mid = intdiv($values->count(), 2);

        return (int) ($values->count() % 2 === 0
            ? round(($values[$mid - 1] + $values[$mid]) / 2)
            : $values[$mid]);
    }

    /**
     * Which competency this company leans on, by how much of the loop it occupies.
     * This is the thing that differs company to company and that candidates
     * cannot currently find out in advance.
     */
    private function emphasis(Collection $rounds): array
    {
        $total = $rounds->count();
        if ($total === 0) {
            return [];
        }

        return $rounds->groupBy('round_type')
            ->map(fn ($g, $type) => [
                'type'  => $type,
                'label' => InterviewRound::roundTypeLabel($type),
                'share' => (int) round(($g->count() / $total) * 100),
                'count' => $g->count(),
            ])
            ->sortByDesc('share')
            ->values()
            ->all();
    }

    /** Where candidates actually fail, plus reported difficulty. */
    private function hardestRound(Collection $rounds): ?array
    {
        $scored = $rounds->groupBy('round_type')->map(function ($group, $type) {
            $attempted = $group->whereIn('outcome', ['passed', 'failed'])->count();
            $failed    = $group->where('outcome', 'failed')->count();
            $difficulties = $group->whereNotNull('difficulty')->pluck('difficulty');

            return [
                'type'          => $type,
                'label'         => InterviewRound::roundTypeLabel($type),
                'attempted'     => $attempted,
                'failed'        => $failed,
                'fail_rate'     => $attempted > 0 ? (int) round(($failed / $attempted) * 100) : null,
                'avg_difficulty' => $difficulties->isNotEmpty()
                    ? round($difficulties->avg(), 1)
                    : null,
            ];
        })->filter(fn ($r) => $r['attempted'] >= 2 && $r['fail_rate'] !== null);

        if ($scored->isEmpty()) {
            return null;
        }

        return $scored->sortByDesc('fail_rate')->first();
    }

    /**
     * Most frequently mentioned topics across free-text reports. Crude term
     * frequency on purpose — it surfaces what people keep writing down without
     * pretending to understand it.
     */
    private function commonTopics(Collection $rounds, int $limit = 10): array
    {
        $stop = ['the','and','for','with','was','were','that','this','from','they','asked','about',
                 'they','had','has','have','question','questions','round','interview','very','some',
                 'more','then','than','also','but','you','your','our','are','not','all','one','two'];

        $counts = [];
        foreach ($rounds->pluck('topics')->filter() as $blob) {
            $words = preg_split('/[^a-z0-9+#.]+/i', strtolower((string) $blob), -1, PREG_SPLIT_NO_EMPTY);
            foreach (array_unique($words) as $word) {
                if (strlen($word) < 3 || in_array($word, $stop, true)) {
                    continue;
                }
                $counts[$word] = ($counts[$word] ?? 0) + 1;
            }
        }

        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, $limit, true) as $term => $count) {
            if ($count < 2) {
                continue;
            }
            $out[] = ['term' => $term, 'mentions' => $count];
        }

        return $out;
    }
}
