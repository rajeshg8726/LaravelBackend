<?php

namespace App\Console\Commands;

use App\Models\Jobs;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Measures how often each skill actually appears in the job postings we hold.
 *
 * Replaces hand-authored percentages that the product was displaying as
 * measured fact. Reads the role/skill taxonomy exported from the frontend
 * (lib/marketMatrix.ts remains the single source of truth) and counts real
 * matches across indexed descriptions.
 *
 * Writes the matched count AND the sample size, never just a percentage, so the
 * UI can always show its own denominator. A skill measured against 9 postings
 * is not the same claim as one measured against 900, and pretending otherwise
 * is the exact behaviour we are correcting.
 */
class ComputeSkillPrevalence extends Command
{
    protected $signature = 'skills:compute-prevalence
                            {--taxonomy= : Path to skill-taxonomy.json}
                            {--dry-run : Print results without writing}';

    protected $description = 'Measure skill prevalence across indexed job descriptions';

    /** Below this, a percentage is not worth publishing as measured. */
    public const MIN_SAMPLE = 12;

    public function handle(): int
    {
        $path = $this->option('taxonomy') ?: storage_path('app/skill-taxonomy.json');

        if (!file_exists($path)) {
            $this->error("Taxonomy not found at {$path}");
            $this->line('Generate it from the frontend:');
            $this->line('  node --experimental-strip-types scripts/export-taxonomy.mjs');
            return self::FAILURE;
        }

        $taxonomy = json_decode(file_get_contents($path), true);
        if (!is_array($taxonomy) || empty($taxonomy['roles'])) {
            $this->error('Taxonomy file is malformed.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // Load every posting once. The corpus is small enough to hold in memory
        // and this avoids 70+ LIKE scans per role.
        $postings = Jobs::withoutGlobalScope('published')
            ->select('id', 'title', 'role', 'description', 'requirements', 'niceToHave', 'eligibility')
            ->get()
            ->map(fn ($j) => [
                'title' => strtolower(($j->title ?? '') . ' ' . ($j->role ?? '')),
                'body'  => strtolower(strip_tags(
                    ($j->description ?? '') . ' ' .
                    ($j->requirements ?? '') . ' ' .
                    ($j->niceToHave ?? '') . ' ' .
                    ($j->eligibility ?? '')
                )),
            ]);

        $this->info("Corpus: {$postings->count()} postings");
        $this->newLine();

        $rows = [];
        $now = now();

        foreach ($taxonomy['roles'] as $role) {
            // Narrow the corpus to postings that look like this role family.
            $sample = $postings->filter(function ($p) use ($role) {
                foreach ($role['roleMatchTerms'] as $term) {
                    if (str_contains($p['title'], strtolower($term))) {
                        return true;
                    }
                }
                return false;
            })->values();

            $sampleSize = $sample->count();
            $flag = $sampleSize < self::MIN_SAMPLE ? ' (thin — will be marked unmeasured)' : '';
            $this->line("<fg=cyan>{$role['id']}</>: {$sampleSize} matching postings{$flag}");

            foreach ($role['skills'] as $skill) {
                $matched = $sample->filter(
                    fn ($p) => $this->mentionsSkill($p['body'], $skill['aliases'], $skill['name'])
                )->count();

                $prevalence = $sampleSize > 0
                    ? (int) round(($matched / $sampleSize) * 100)
                    : 0;

                $rows[] = [
                    'role_id'          => $role['id'],
                    'skill_name'       => $skill['name'],
                    'matched_postings' => $matched,
                    'sample_size'      => $sampleSize,
                    'prevalence'       => $prevalence,
                    'computed_at'      => $now,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ];

                if ($dryRun) {
                    $delta = $prevalence - (int) ($skill['curatedPrevalence'] ?? 0);
                    $this->line(sprintf(
                        '    %-42s measured %3d%% (%2d/%2d)   curated %3d%%   delta %+d',
                        substr($skill['name'], 0, 42),
                        $prevalence,
                        $matched,
                        $sampleSize,
                        $skill['curatedPrevalence'] ?? 0,
                        $delta
                    ));
                }
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->info('Dry run — nothing written.');
            return self::SUCCESS;
        }

        DB::table('skill_prevalence')->upsert(
            $rows,
            ['role_id', 'skill_name'],
            ['matched_postings', 'sample_size', 'prevalence', 'computed_at', 'updated_at']
        );

        $this->newLine();
        $this->info('Wrote ' . count($rows) . ' skill prevalence rows.');
        return self::SUCCESS;
    }

    /**
     * Whether a posting mentions a skill.
     *
     * Word-boundary matched so "go" does not fire on "going" and "r" does not
     * fire on every word. Presence is counted once per posting, never by
     * frequency — a description repeating "Python" six times is not evidence
     * that Python matters six times more.
     */
    private function mentionsSkill(string $body, array $aliases, string $name): bool
    {
        $terms = array_merge([$name], $aliases);

        foreach ($terms as $term) {
            $term = trim(strtolower($term));
            if ($term === '') {
                continue;
            }

            // Skip terms too short or too generic to match safely on their own.
            if (strlen($term) < 2) {
                continue;
            }

            $pattern = '/(?<![a-z0-9+#.])' . preg_quote($term, '/') . '(?![a-z0-9+#])/i';
            if (preg_match($pattern, $body) === 1) {
                return true;
            }
        }

        return false;
    }
}
