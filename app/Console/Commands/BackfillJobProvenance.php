<?php

namespace App\Console\Commands;

use App\Models\Jobs;
use App\Services\JobVerificationService;
use App\Services\RemoteWorkClassifier;
use Illuminate\Console\Command;

/**
 * Recovers provenance for jobs scraped before we started storing it.
 *
 * The apply URL was always there; we just never read the trust signal out of it.
 * Also re-derives years-of-experience from the description text, which the
 * scraper parses and then discards.
 */
class BackfillJobProvenance extends Command
{
    protected $signature = 'jobs:backfill-provenance {--dry-run : Report what would change without writing}';

    protected $description = 'Classify existing jobs by apply-URL provenance and experience requirement';

    public function handle(JobVerificationService $verifier, RemoteWorkClassifier $remote): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tally  = [];
        $modeTally = [];
        $fresherCount = 0;
        $updated = 0;

        $query = Jobs::withoutGlobalScope('published');
        $total = $query->count();
        $this->info("Scanning {$total} jobs" . ($dryRun ? ' (dry run)' : '') . '...');

        $query->chunkById(100, function ($jobs) use ($verifier, $remote, $dryRun, &$tally, &$modeTally, &$fresherCount, &$updated) {
            foreach ($jobs as $job) {
                $class = $verifier->classify($job->joblink);
                $years = $this->extractExperienceYears(
                    (string) $job->description . ' ' . (string) $job->requirements . ' ' . (string) $job->eligibility
                );
                $fresher = $verifier->isFresherFriendly($years, (string) $job->role . ' ' . (string) $job->title);

                // Whether someone outside the employer's country can apply.
                // The description is included so work-authorisation clauses are
                // caught, not just the location string.
                $work = $remote->classify(
                    $job->location,
                    (string) $job->description . ' ' . (string) $job->eligibility
                );

                $tally[$class['ats_source']] = ($tally[$class['ats_source']] ?? 0) + 1;
                $modeTally[$work['work_mode']] = ($modeTally[$work['work_mode']] ?? 0) + 1;
                if ($fresher) {
                    $fresherCount++;
                }

                if (!$dryRun) {
                    $job->forceFill([
                        'ats_source'                => $class['ats_source'],
                        'verification_tier'         => $class['verification_tier'],
                        'experience_years_required' => $years,
                        'is_fresher_friendly'       => $fresher,
                        'work_mode'                 => $work['work_mode'],
                        'remote_restriction'        => $work['remote_restriction'],
                    ])->saveQuietly();
                }

                $updated++;
            }
        });

        $this->newLine();
        $this->info("Processed {$updated} jobs.");
        arsort($tally);
        foreach ($tally as $source => $count) {
            $this->line('  ' . str_pad($source, 20) . $count);
        }
        $this->info("Fresher-friendly: {$fresherCount}");

        $this->newLine();
        $this->info('Work mode:');
        arsort($modeTally);
        foreach ($modeTally as $mode => $count) {
            $this->line('  ' . str_pad($mode, 20) . $count);
        }

        return self::SUCCESS;
    }

    /**
     * Mirrors the parsing in ScrapeAtsJobs so a backfilled job and a freshly
     * scraped one agree on the number.
     */
    private function extractExperienceYears(string $text): ?int
    {
        $text = strtolower(strip_tags($text));
        $maxYears = null;

        $patterns = [
            '/(\d+)\s*(?:-|to)\s*(\d+)\s*\+?\s*(?:years?|yrs?)\b/i'                                              => 2,
            '/\b(\d+)\s*\+?\s*(?:years?|yrs?)\s+(?:of\s+)?(?:relevant\s+|professional\s+|hands[- ]on\s+|industry\s+)?experience\b/i' => 1,
            '/(?:minimum|at\s+least|min\.?)\s*(\d+)\s*\+?\s*(?:years?|yrs?)/i'                                   => 1,
        ];

        foreach ($patterns as $pattern => $group) {
            if (preg_match_all($pattern, $text, $matches)) {
                foreach ($matches[$group] as $value) {
                    $value = (int) $value;
                    // Guard against absurd parses like "10000 years of heritage".
                    if ($value >= 0 && $value <= 25 && ($maxYears === null || $value > $maxYears)) {
                        $maxYears = $value;
                    }
                }
            }
        }

        return $maxYears;
    }
}
