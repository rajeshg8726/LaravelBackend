<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ActivityRecorder;
use Closure;
use Illuminate\Http\Request;

/**
 * Records meaningful authenticated actions automatically.
 *
 * Deliberately selective. Logging every request would bury the signal under
 * polling noise (the dashboard alone fires several GETs per page view) and
 * grow the table without making anything easier to review. Only actions an
 * admin would actually investigate are mapped here; anything unmapped is
 * skipped rather than stored as 'other'.
 */
class RecordUserActivity
{
    public function __construct(private ActivityRecorder $recorder)
    {
    }

    /**
     * METHOD + path-suffix => action key.
     * Paths are matched after the leading "api/" segment.
     */
    private const MAP = [
        'PUT:candidate/profile'          => 'profile.update',
        'POST:candidate/profile/resume'  => 'profile.resume_upload',
        'POST:candidate/profile/image'   => 'profile.image_upload',
        'POST:candidate/generate-match'  => 'ai.match',
        'POST:candidate/resume-health'   => 'ai.resume_health',
        'POST:tracker'                   => 'tracker.create',
        'POST:payments/create-order'     => 'payment.order',
        'POST:payments/verify'           => 'payment.verify',
        'POST:logout'                    => 'auth.logout',
    ];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $user = $request->user();
        if (!$user instanceof User) {
            return $response;
        }

        $action = $this->resolveAction($request);
        if ($action === null) {
            return $response;
        }

        $this->recorder->record(
            $user->id,
            $action,
            $request,
            $this->metaFor($action, $request, $user),
            $response->getStatusCode()
        );

        return $response;
    }

    private function resolveAction(Request $request): ?string
    {
        $path = ltrim(str_replace('api/', '', $request->path()), '/');
        $key  = $request->method() . ':' . $path;

        if (isset(self::MAP[$key])) {
            return self::MAP[$key];
        }

        // Parameterised routes the static map cannot express.
        if ($request->isMethod('POST') && preg_match('#^candidate/jobs/\d+/save$#', $path)) {
            return 'job.save';
        }
        if ($request->isMethod('DELETE') && preg_match('#^candidate/jobs/\d+/save$#', $path)) {
            return 'job.unsave';
        }
        if ($request->isMethod('POST') && preg_match('#^tracker/\d+/rounds$#', $path)) {
            return 'tracker.round_log';
        }
        if ($request->isMethod('GET') && preg_match('#^tracker/\d+/ai-insights$#', $path)) {
            return 'ai.tracker_insight';
        }
        if (preg_match('#^tracker/\d+$#', $path)) {
            if ($request->isMethod('PUT') || $request->isMethod('PATCH')) return 'tracker.update';
            if ($request->isMethod('DELETE')) return 'tracker.delete';
        }

        return null;
    }

    /**
     * Small, targeted context. Never stores resume text, passwords or anything
     * else the admin does not need to make a moderation decision.
     */
    private function metaFor(string $action, Request $request, User $user): array
    {
        return match ($action) {
            'ai.match' => [
                'job_id'           => $request->input('job_id'),
                'credits_after'    => $user->fresh()?->ai_credits,
            ],
            'ai.resume_health' => [
                'credits_after'    => $user->fresh()?->ai_credits,
            ],
            'payment.order' => [
                'package_type'     => $request->input('package_type', 'PRO'),
            ],
            'payment.verify' => [
                'razorpay_order_id' => $request->input('razorpay_order_id'),
            ],
            'tracker.create' => [
                'company' => substr((string) $request->input('company_name'), 0, 80),
                'source'  => $request->input('source'),
            ],
            default => [],
        };
    }
}
