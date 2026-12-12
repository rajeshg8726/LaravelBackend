<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserActivity;
use Illuminate\Support\Facades\DB;

/**
 * Surfaces accounts worth a human look.
 *
 * This deliberately does not auto-ban anyone. Every signal here has an innocent
 * explanation — a college lab shares one IP, a student on mobile data changes
 * IP hourly, an engaged user legitimately runs many analyses the day before a
 * deadline. Automating punishment on these would lock out real candidates, and
 * a false suspension is far more damaging to a product built on trust than a
 * missed abuser.
 *
 * So it scores, explains its reasoning in plain language, and leaves the
 * decision to the admin.
 */
class UserRiskScorer
{
    /** Risk bands. */
    public const LEVEL_OK     = 'ok';
    public const LEVEL_WATCH  = 'watch';
    public const LEVEL_REVIEW = 'review';

    /** Thresholds, kept here so they are tunable in one place. */
    private const FAILED_LOGIN_THRESHOLD   = 8;    // in 24h
    private const AI_BURST_THRESHOLD       = 12;   // AI actions in 1h
    private const SHARED_IP_THRESHOLD      = 4;    // distinct accounts on one IP
    private const DISTINCT_IP_THRESHOLD    = 5;    // distinct IPs for one account in 24h
    private const RAPID_SIGNUP_MINUTES     = 10;   // signup -> first paid action

    /**
     * @return array{score:int, level:string, signals:array<int,array{id:string,title:string,detail:string,weight:int}>}
     */
    public function score(User $user): array
    {
        $signals = [];

        foreach ([
            $this->failedLogins($user),
            $this->aiBurst($user),
            $this->sharedIp($user),
            $this->ipHopping($user),
            $this->creditDrain($user),
            $this->paymentFailures($user),
        ] as $signal) {
            if ($signal !== null) {
                $signals[] = $signal;
            }
        }

        $score = array_sum(array_column($signals, 'weight'));

        return [
            'score'   => $score,
            'level'   => $this->level($score),
            'signals' => $signals,
        ];
    }

    private function level(int $score): string
    {
        if ($score >= 50) return self::LEVEL_REVIEW;
        if ($score >= 20) return self::LEVEL_WATCH;
        return self::LEVEL_OK;
    }

    /** Repeated failed sign-ins: either a forgotten password or credential stuffing. */
    private function failedLogins(User $user): ?array
    {
        $count = UserActivity::where('user_id', $user->id)
            ->where('action', 'auth.login_failed')
            ->inLast(60 * 24)
            ->count();

        if ($count < self::FAILED_LOGIN_THRESHOLD) {
            return null;
        }

        return [
            'id'     => 'failed_logins',
            'title'  => "{$count} failed sign-ins in 24 hours",
            'detail' => 'Could be a forgotten password, or someone trying credentials against this account. '
                . 'Check whether the attempts come from the usual IP before acting.',
            'weight' => 25,
        ];
    }

    /** A burst of AI calls in a short window — the costly actions. */
    private function aiBurst(User $user): ?array
    {
        $count = UserActivity::where('user_id', $user->id)
            ->where('category', 'ai')
            ->inLast(60)
            ->count();

        if ($count < self::AI_BURST_THRESHOLD) {
            return null;
        }

        return [
            'id'     => 'ai_burst',
            'title'  => "{$count} AI analyses in the last hour",
            'detail' => 'Heavy use of the paid AI endpoints in a short window. Usually an engaged user '
                . 'before a deadline; occasionally automated abuse. Compare against their credit balance.',
            'weight' => 30,
        ];
    }

    /** Several accounts operating from one address — the multi-account pattern. */
    private function sharedIp(User $user): ?array
    {
        if (empty($user->last_ip)) {
            return null;
        }

        $others = UserActivity::where('ip_address', $user->last_ip)
            ->where('user_id', '!=', $user->id)
            ->distinct()
            ->count('user_id');

        if ($others + 1 < self::SHARED_IP_THRESHOLD) {
            return null;
        }

        $total = $others + 1;

        return [
            'id'     => 'shared_ip',
            'title'  => "{$total} accounts seen from IP {$user->last_ip}",
            'detail' => 'Often a college lab, hostel or office on one public address — entirely normal. '
                . 'Worth a look only if those accounts also show credit farming.',
            'weight' => 20,
        ];
    }

    /** One account used from many addresses quickly — possible shared credentials. */
    private function ipHopping(User $user): ?array
    {
        $count = UserActivity::where('user_id', $user->id)
            ->inLast(60 * 24)
            ->whereNotNull('ip_address')
            ->distinct()
            ->count('ip_address');

        if ($count < self::DISTINCT_IP_THRESHOLD) {
            return null;
        }

        return [
            'id'     => 'ip_hopping',
            'title'  => "Signed in from {$count} different IPs in 24 hours",
            'detail' => 'Mobile data reassigns addresses frequently, so this alone is weak evidence. '
                . 'Stronger if paired with an AI burst — that pattern suggests a shared or sold login.',
            'weight' => 15,
        ];
    }

    /** New account that immediately consumes everything free. */
    private function creditDrain(User $user): ?array
    {
        if ($user->created_at === null) {
            return null;
        }

        $firstAi = UserActivity::where('user_id', $user->id)
            ->where('category', 'ai')
            ->orderBy('created_at')
            ->first();

        if ($firstAi === null) {
            return null;
        }

        $minutes = $user->created_at->diffInMinutes($firstAi->created_at);
        if ($minutes > self::RAPID_SIGNUP_MINUTES || (int) $user->ai_credits > 0) {
            return null;
        }

        return [
            'id'     => 'credit_drain',
            'title'  => 'Signed up and spent all free credits within minutes',
            'detail' => 'Consistent with disposable accounts created to farm the free tier. '
                . 'Check whether the email domain and IP match other recent signups.',
            'weight' => 25,
        ];
    }

    /** Repeated payment attempts that never complete. */
    private function paymentFailures(User $user): ?array
    {
        $orders = UserActivity::where('user_id', $user->id)
            ->where('action', 'payment.order')
            ->inLast(60 * 24)
            ->count();

        $verified = UserActivity::where('user_id', $user->id)
            ->where('action', 'payment.verify')
            ->inLast(60 * 24)
            ->count();

        if ($orders < 5 || $verified > 0) {
            return null;
        }

        return [
            'id'     => 'payment_retries',
            'title'  => "{$orders} payment attempts, none completed",
            'detail' => 'Usually a genuine payment problem worth helping with, not abuse. '
                . 'Occasionally card testing. Check the transactions tab before acting.',
            'weight' => 20,
        ];
    }

    /**
     * Cheap bulk pass for the review queue. Computes only the signals that can
     * be derived from aggregate queries, so listing hundreds of users does not
     * run six queries each.
     *
     * @return array<int,int> user_id => provisional score
     */
    public function bulkFlags(int $limit = 100): array
    {
        $scores = [];

        $burst = UserActivity::select('user_id', DB::raw('COUNT(*) as c'))
            ->where('category', 'ai')
            ->where('created_at', '>=', now()->subHour())
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) >= ?', [self::AI_BURST_THRESHOLD])
            ->limit($limit)
            ->pluck('c', 'user_id');

        foreach ($burst as $id => $c) {
            $scores[$id] = ($scores[$id] ?? 0) + 30;
        }

        $failed = UserActivity::select('user_id', DB::raw('COUNT(*) as c'))
            ->where('action', 'auth.login_failed')
            ->where('created_at', '>=', now()->subDay())
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) >= ?', [self::FAILED_LOGIN_THRESHOLD])
            ->limit($limit)
            ->pluck('c', 'user_id');

        foreach ($failed as $id => $c) {
            $scores[$id] = ($scores[$id] ?? 0) + 25;
        }

        arsort($scores);
        return $scores;
    }
}
