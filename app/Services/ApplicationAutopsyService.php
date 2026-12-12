<?php

namespace App\Services;

use App\Models\ApplicationTracker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Computes the feedback that employers never give.
 *
 * Every candidate we interviewed described the same void: applications go out,
 * nothing comes back, and there is no way to tell what to change. One put it
 * plainly — rejected "without any solid reason". Another said the "lack of
 * feedback after assessments and interviews makes it even harder to improve".
 *
 * Employers will not fix that. But a candidate's own application history holds
 * the answer, and we are the only party that sees all of it. With enough rows we
 * can say things no recruiter will: which role families actually respond to
 * them, which channels are wasting their time, and whether they are losing at
 * the resume screen or in the interview loop — because those need opposite fixes.
 *
 * Deliberately arithmetic, not AI. It is cheap, it is explainable, it cites the
 * user's own numbers back to them, and it cannot hallucinate a pattern that
 * isn't in the data.
 */
class ApplicationAutopsyService
{
    /** Below this, percentages are noise and we say so instead of inventing trends. */
    public const MIN_SAMPLE = 8;

    /** Silence past this many days counts as a rejection, because it is one. */
    public const GHOST_AFTER_DAYS = 21;

    /**
     * Stages ordered from earliest to latest. Where someone dies tells you what
     * is broken far more precisely than the fact that they died.
     */
    private const STAGE_ORDER = [
        'no_response'       => 0,
        'screening'         => 1,
        'oa'                => 2,
        'technical_round'   => 3,
        'onsite'            => 4,
        'hiring_manager'    => 5,
        'final'             => 6,
        'offer_declined'    => 7,
    ];

    public function build(int $userId): array
    {
        $applications = ApplicationTracker::where('user_id', $userId)
            ->orderBy('applied_at', 'desc')
            ->get();

        $total = $applications->count();

        // Fold silence into a real outcome before counting anything.
        $applications = $applications->map(function ($app) {
            $app->effective_status = $this->effectiveStatus($app);
            return $app;
        });

        $funnel      = $this->funnel($applications);
        $hasEnough   = $total >= self::MIN_SAMPLE;

        return [
            'total_applications'  => $total,
            'has_enough_data'     => $hasEnough,
            'min_sample'          => self::MIN_SAMPLE,
            'ghost_after_days'    => self::GHOST_AFTER_DAYS,
            'funnel'              => $funnel,
            'response_rate'       => $funnel['response_rate'],
            'by_role_family'      => $hasEnough ? $this->byRoleFamily($applications) : [],
            'by_source'           => $hasEnough ? $this->bySource($applications) : [],
            'stage_breakdown'     => $this->stageBreakdown($applications),
            'bottleneck'          => $hasEnough ? $this->bottleneck($applications, $funnel) : null,
            'findings'            => $hasEnough
                ? $this->findings($applications, $funnel)
                : $this->earlyGuidance($total),
            'stale_applications'  => $this->staleApplications($applications),
        ];
    }

    /**
     * An application still marked 'applied' weeks later is not pending, it is
     * ghosted. Treating it as pending is what lets a tracker quietly lie about
     * how badly things are going.
     */
    private function effectiveStatus(ApplicationTracker $app): string
    {
        if ($app->status !== 'applied') {
            return $app->status;
        }

        if ($app->first_response_at !== null) {
            return 'applied';
        }

        $appliedAt = $app->applied_at ?? $app->created_at;
        if ($appliedAt === null) {
            return 'applied';
        }

        return Carbon::parse($appliedAt)->diffInDays(now()) >= self::GHOST_AFTER_DAYS
            ? 'ghosted'
            : 'applied';
    }

    private function funnel(Collection $applications): array
    {
        $total = $applications->count();

        // "Responded" means a human engaged: they interviewed, offered, or gave
        // an actual rejection. Silence is not a response.
        $responded = $applications->filter(function ($a) {
            return in_array($a->effective_status, ['interviewing', 'offered', 'rejected'], true)
                || $a->first_response_at !== null;
        })->count();

        $interviewed = $applications->whereIn('effective_status', ['interviewing', 'offered'])->count();
        $offered     = $applications->where('effective_status', 'offered')->count();
        $ghosted     = $applications->where('effective_status', 'ghosted')->count();
        $pending     = $applications->where('effective_status', 'applied')->count();

        return [
            'applied'           => $total,
            'responded'         => $responded,
            'interviewed'       => $interviewed,
            'offered'           => $offered,
            'ghosted'           => $ghosted,
            'pending'           => $pending,
            'response_rate'     => $this->pct($responded, $total),
            'interview_rate'    => $this->pct($interviewed, $total),
            'offer_rate'        => $this->pct($offered, $total),
            // Of the people who did reply, how many took it to an interview.
            'response_to_interview_rate' => $this->pct($interviewed, $responded),
        ];
    }

    /**
     * Groups applications by the kind of role, so we can surface the single most
     * actionable pattern: you are spending effort on a family that never replies.
     */
    private function byRoleFamily(Collection $applications): array
    {
        $groups = $applications->groupBy(fn ($a) => $this->roleFamily($a->job_title));

        return $groups->map(function (Collection $group, string $family) {
            $count     = $group->count();
            $responded = $group->filter(fn ($a) => in_array(
                $a->effective_status, ['interviewing', 'offered', 'rejected'], true
            ))->count();
            $interviewed = $group->whereIn('effective_status', ['interviewing', 'offered'])->count();

            return [
                'family'         => $family,
                'applied'        => $count,
                'responded'      => $responded,
                'interviewed'    => $interviewed,
                'response_rate'  => $this->pct($responded, $count),
                'interview_rate' => $this->pct($interviewed, $count),
                // Under 3 tries, a 0% or 100% rate means nothing.
                'reliable'       => $count >= 3,
            ];
        })
        ->sortByDesc('response_rate')
        ->values()
        ->all();
    }

    private function bySource(Collection $applications): array
    {
        $groups = $applications->groupBy(fn ($a) => $a->source ?: 'unspecified');

        return $groups->map(function (Collection $group, string $source) {
            $count     = $group->count();
            $responded = $group->filter(fn ($a) => in_array(
                $a->effective_status, ['interviewing', 'offered', 'rejected'], true
            ))->count();

            return [
                'source'        => $source,
                'applied'       => $count,
                'responded'     => $responded,
                'response_rate' => $this->pct($responded, $count),
                'reliable'      => $count >= 3,
            ];
        })
        ->sortByDesc('response_rate')
        ->values()
        ->all();
    }

    private function stageBreakdown(Collection $applications): array
    {
        $ended = $applications->whereIn('effective_status', ['rejected', 'ghosted']);
        $counts = [];

        foreach ($ended as $app) {
            $stage = $app->rejection_stage
                ?: ($app->effective_status === 'ghosted' ? 'no_response' : 'unspecified');
            $counts[$stage] = ($counts[$stage] ?? 0) + 1;
        }

        $out = [];
        foreach ($counts as $stage => $count) {
            $out[] = [
                'stage' => $stage,
                'label' => $this->stageLabel($stage),
                'count' => $count,
                'share' => $this->pct($count, $ended->count()),
            ];
        }

        usort($out, fn ($a, $b) => ($b['count'] <=> $a['count']));
        return $out;
    }

    /**
     * The headline verdict: is the resume failing, or the interview?
     *
     * These have opposite remedies, and getting it backwards wastes months.
     * Somebody being ghosted at 95% needs their resume and targeting fixed.
     * Somebody who interviews constantly and never closes needs the opposite —
     * exactly the case one interviewee described, getting calls but no offers.
     */
    private function bottleneck(Collection $applications, array $funnel): array
    {
        $total = $funnel['applied'];

        if ($funnel['response_rate'] < 10) {
            return [
                'id'       => 'resume_screen',
                'title'    => 'Your applications are dying before a human reads them',
                'severity' => 'critical',
                'evidence' => sprintf(
                    '%d of your %d applications (%s%%) got no response at all.',
                    $funnel['ghosted'], $total, $funnel['response_rate'] === null ? '0' : (100 - $funnel['response_rate'])
                ),
                'meaning'  => 'This is a targeting and resume problem, not an interview problem. '
                    . 'More applications at this rate will not fix it — the same resume will fail the same filter.',
                'do_next'  => [
                    'Run a Resume Health audit and fix every Critical finding before applying again.',
                    'Check your response rate by role family below — stop applying to the families that never reply.',
                    'Prefer verified direct postings; applications through aggregators are more likely to vanish.',
                ],
            ];
        }

        if ($funnel['interviewed'] >= 3 && $funnel['offer_rate'] !== null && $funnel['offer_rate'] < 15) {
            return [
                'id'       => 'interview_conversion',
                'title'    => 'You get interviews — you lose them in the loop',
                'severity' => 'high',
                'evidence' => sprintf(
                    'You reached interviews %d times out of %d applications (%s%%), but converted %d offer(s).',
                    $funnel['interviewed'], $total, $funnel['interview_rate'], $funnel['offered']
                ),
                'meaning'  => 'Your resume works. Effort spent rewriting it is wasted effort. '
                    . 'The gap is in the rounds themselves, and each company weights them differently.',
                'do_next'  => [
                    'Log which round you lost in — the stage breakdown tells you what to drill.',
                    'Check Company Intel for your target companies before the next loop.',
                    'Prepare depth, not breadth: the stage you fail most is the one to rehearse.',
                ],
            ];
        }

        if ($funnel['response_rate'] !== null && $funnel['response_rate'] >= 10 && $funnel['interviewed'] < 2) {
            return [
                'id'       => 'screening_call',
                'title'    => 'Companies reply, then you stall at screening',
                'severity' => 'high',
                'evidence' => sprintf(
                    '%d companies responded but only %d reached an interview.',
                    $funnel['responded'], $funnel['interviewed']
                ),
                'meaning'  => 'Your resume gets attention but the first conversation is not converting. '
                    . 'Usually a mismatch between what the resume promises and what you can evidence.',
                'do_next'  => [
                    'Rehearse a 90-second walkthrough of your strongest project, with numbers.',
                    'Re-read your own resume bullets and make sure you can defend every claim in depth.',
                ],
            ];
        }

        return [
            'id'       => 'healthy',
            'title'    => 'Your funnel is working — keep the volume steady',
            'severity' => 'ok',
            'evidence' => sprintf(
                '%s%% response rate across %d applications, %d interview(s), %d offer(s).',
                $funnel['response_rate'], $total, $funnel['interviewed'], $funnel['offered']
            ),
            'meaning'  => 'Nothing structural is broken. The remaining variable is volume and timing.',
            'do_next'  => [
                'Maintain a consistent weekly application count.',
                'Keep logging outcomes — the patterns sharpen with every entry.',
            ],
        ];
    }

    /**
     * Specific, cited observations. Each one must point at real counts the user
     * can verify in their own list, because an unexplained claim is the thing
     * they already distrust about hiring.
     */
    private function findings(Collection $applications, array $funnel): array
    {
        $findings = [];

        // Role families that are burning effort.
        $families = collect($this->byRoleFamily($applications))->filter(fn ($f) => $f['reliable']);
        if ($families->count() >= 2) {
            $best  = $families->sortByDesc('response_rate')->first();
            $worst = $families->sortBy('response_rate')->first();

            if ($best['family'] !== $worst['family']
                && $best['response_rate'] - $worst['response_rate'] >= 25) {
                $findings[] = [
                    'type'    => 'targeting',
                    'title'   => 'Your response rate is lopsided across role types',
                    'detail'  => sprintf(
                        '%s replies at %s%% (%d/%d). %s replies at %s%% (%d/%d). '
                        . 'You are spending the same effort for very different returns.',
                        $best['family'], $best['response_rate'], $best['responded'], $best['applied'],
                        $worst['family'], $worst['response_rate'], $worst['responded'], $worst['applied']
                    ),
                    'action'  => sprintf('Shift your volume toward %s and cut %s unless you fix the profile gap for it.',
                        $best['family'], $worst['family']),
                ];
            }
        }

        // Channel quality.
        $sources = collect($this->bySource($applications))
            ->filter(fn ($s) => $s['reliable'] && $s['source'] !== 'unspecified');
        if ($sources->count() >= 2) {
            $bestSource  = $sources->sortByDesc('response_rate')->first();
            $worstSource = $sources->sortBy('response_rate')->first();
            if ($bestSource['response_rate'] - $worstSource['response_rate'] >= 20) {
                $findings[] = [
                    'type'   => 'channel',
                    'title'  => 'One application channel is clearly outperforming',
                    'detail' => sprintf(
                        '%s: %s%% response (%d/%d). %s: %s%% (%d/%d).',
                        $bestSource['source'], $bestSource['response_rate'],
                        $bestSource['responded'], $bestSource['applied'],
                        $worstSource['source'], $worstSource['response_rate'],
                        $worstSource['responded'], $worstSource['applied']
                    ),
                    'action' => sprintf('Move your effort to %s.', $bestSource['source']),
                ];
            }
        }

        // Ghost load.
        if ($funnel['ghosted'] >= 5 && $funnel['applied'] > 0) {
            $ghostShare = $this->pct($funnel['ghosted'], $funnel['applied']);
            $findings[] = [
                'type'   => 'ghosting',
                'title'  => sprintf('%s%% of your applications went unanswered', $ghostShare),
                'detail' => sprintf(
                    '%d of %d applications passed %d days with no reply. That is the single '
                    . 'largest category of outcome in your pipeline.',
                    $funnel['ghosted'], $funnel['applied'], self::GHOST_AFTER_DAYS
                ),
                'action' => 'Silence is data. Treat these as rejections, close them out, and '
                    . 'stop waiting on them — the pattern below tells you what to change.',
            ];
        }

        // Where the losses cluster.
        $stages = collect($this->stageBreakdown($applications))
            ->filter(fn ($s) => $s['stage'] !== 'no_response' && $s['stage'] !== 'unspecified');
        if ($stages->isNotEmpty()) {
            $top = $stages->first();
            if ($top['count'] >= 2) {
                $findings[] = [
                    'type'   => 'stage',
                    'title'  => sprintf('Most of your losses happen at: %s', $top['label']),
                    'detail' => sprintf('%d of your closed applications ended there.', $top['count']),
                    'action' => $this->stageAdvice($top['stage']),
                ];
            }
        }

        if (empty($findings)) {
            $findings[] = [
                'type'   => 'insufficient_pattern',
                'title'  => 'No strong pattern yet',
                'detail' => 'Your outcomes are spread evenly — nothing stands out as the single '
                    . 'thing to fix. Keep logging, including the stage where each one ended.',
                'action' => 'Record the rejection stage on closed applications to sharpen this.',
            ];
        }

        return $findings;
    }

    /**
     * Honest empty state. Never fabricate a trend from three data points —
     * that is exactly the unexplained, unearned verdict our users resent.
     */
    private function earlyGuidance(int $total): array
    {
        $needed = max(0, self::MIN_SAMPLE - $total);

        return [[
            'type'   => 'needs_data',
            'title'  => sprintf('Log %d more application%s to unlock your autopsy',
                $needed, $needed === 1 ? '' : 's'),
            'detail' => sprintf(
                'You have %d tracked. Below %d, any percentage is noise — one lucky reply '
                . 'would read as a 33%% response rate. We would rather show you nothing '
                . 'than a number that is wrong.',
                $total, self::MIN_SAMPLE
            ),
            'action' => 'Add every application, including the ones you never hear back from. '
                . 'The silent ones carry the most signal.',
        ]];
    }

    /** Applications that need the user to close the loop before analysis improves. */
    private function staleApplications(Collection $applications): array
    {
        return $applications
            ->where('effective_status', 'ghosted')
            ->where('status', 'applied')
            ->take(20)
            ->map(fn ($a) => [
                'id'           => $a->id,
                'company_name' => $a->company_name,
                'job_title'    => $a->job_title,
                'applied_at'   => optional($a->applied_at)->toDateString(),
                'days_silent'  => $a->applied_at
                    ? (int) Carbon::parse($a->applied_at)->diffInDays(now())
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Buckets a free-text job title into a family. Deliberately coarse — the
     * point is comparing "backend" against "data", not exact title matching.
     */
    private function roleFamily(?string $title): string
    {
        $t = strtolower((string) $title);

        $map = [
            'Data / ML'        => ['data scientist', 'machine learning', 'ml engineer', 'data analyst', 'ai engineer', 'nlp', 'data engineer'],
            'Frontend'         => ['frontend', 'front-end', 'front end', 'react', 'ui engineer', 'web developer'],
            'Backend'          => ['backend', 'back-end', 'back end', 'api engineer', 'java developer', 'python developer', 'node'],
            'Full Stack'       => ['full stack', 'fullstack', 'full-stack', 'mern', 'mean'],
            'DevOps / Cloud'   => ['devops', 'sre', 'site reliability', 'cloud engineer', 'platform engineer', 'infrastructure'],
            'Mobile'           => ['android', 'ios', 'mobile', 'flutter', 'react native'],
            'QA / Testing'     => ['qa', 'test engineer', 'automation test', 'sdet', 'quality'],
            'Security'         => ['security', 'cyber', 'appsec', 'infosec'],
            'Support / IT'     => ['support', 'it executive', 'helpdesk', 'system admin', 'network'],
            'Product / PM'     => ['product manager', 'product owner', 'associate product'],
        ];

        foreach ($map as $family => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($t, $needle)) {
                    return $family;
                }
            }
        }

        // Generic engineering titles land here rather than being forced into a
        // specialism we cannot actually infer.
        if (str_contains($t, 'software') || str_contains($t, 'engineer') || str_contains($t, 'developer')) {
            return 'Software Engineering (general)';
        }

        return 'Other';
    }

    private function stageLabel(string $stage): string
    {
        return [
            'no_response'     => 'No response at all',
            'screening'       => 'Resume / recruiter screen',
            'oa'              => 'Online assessment',
            'technical_round' => 'Technical interview',
            'onsite'          => 'Onsite / final rounds',
            'hiring_manager'  => 'Hiring manager round',
            'final'           => 'Final round',
            'offer_declined'  => 'Offer stage',
            'unspecified'     => 'Stage not recorded',
        ][$stage] ?? ucfirst(str_replace('_', ' ', $stage));
    }

    private function stageAdvice(string $stage): string
    {
        return [
            'screening'       => 'This is a resume and targeting fix. Run a Resume Health audit and match keywords to the JD before applying.',
            'oa'              => 'Drill timed problem solving. Online assessments reward speed and edge-case handling more than elegance.',
            'technical_round' => 'Go deeper on fundamentals — databases, APIs, debugging and scalability, not just whether the code runs.',
            'onsite'          => 'Practise explaining trade-offs out loud. At this stage they are assessing judgement, not syntax.',
            'hiring_manager'  => 'Prepare impact stories with numbers, and questions that show you understand their product.',
            'final'           => 'Almost there. Focus on communication and culture fit signals rather than more technical prep.',
            'offer_declined'  => 'Review your compensation benchmarks before the next negotiation.',
        ][$stage] ?? 'Record more detail on closed applications so we can localise the problem.';
    }

    /** Returns a whole-number percentage, or null when the denominator is zero. */
    private function pct(int $part, int $whole): ?int
    {
        if ($whole <= 0) {
            return null;
        }

        return (int) round(($part / $whole) * 100);
    }
}
