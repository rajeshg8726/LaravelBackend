<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationTracker;
use App\Models\InterviewRound;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserActivity;
use App\Services\ActivityRecorder;
use App\Services\UserRiskScorer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Admin-side user oversight: activity trail, risk review, suspend and delete.
 *
 * Suspension is reversible and preferred. Deletion is not, so it is deliberately
 * harder to reach: it requires the account's own email as confirmation, refuses
 * accounts with successful payments unless explicitly forced, and always leaves
 * an audit record behind.
 */
class AdminActivityController extends Controller
{
    public function __construct(private ActivityRecorder $recorder)
    {
    }

    /** GET /api/admin/activity — global feed with filters */
    public function index(Request $request)
    {
        $perPage = min((int) $request->query('per_page', 30), 100);

        $query = UserActivity::query()
            ->join('users', 'user_activities.user_id', '=', 'users.id')
            ->select(
                'user_activities.*',
                'users.full_name as user_name',
                'users.email as user_email',
                'users.is_active as user_is_active'
            );

        if ($category = $request->query('category')) {
            $query->where('user_activities.category', $category);
        }

        if ($action = $request->query('action')) {
            $query->where('user_activities.action', $action);
        }

        if ($ip = $request->query('ip')) {
            $query->where('user_activities.ip_address', $ip);
        }

        if ($userId = $request->query('user_id')) {
            $query->where('user_activities.user_id', $userId);
        }

        if ($s = $request->query('search')) {
            $query->where(function ($q) use ($s) {
                $q->where('users.full_name', 'like', "%{$s}%")
                  ->orWhere('users.email', 'like', "%{$s}%");
            });
        }

        if ($since = $request->query('since_hours')) {
            $query->where('user_activities.created_at', '>=', now()->subHours((int) $since));
        }

        $paginated = $query->latest('user_activities.created_at')->paginate($perPage);

        $items = collect($paginated->items())->map(function ($row) {
            $row->action_label = UserActivity::label($row->action);
            return $row;
        });

        return response()->json([
            'success'    => true,
            'activities' => $items,
            'total'      => $paginated->total(),
            'totalPages' => $paginated->lastPage(),
            'page'       => $paginated->currentPage(),
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** GET /api/admin/users/{id}/activity — one user's trail plus their risk read */
    public function forUser(Request $request, UserRiskScorer $scorer, $id)
    {
        $user = User::findOrFail($id);
        $perPage = min((int) $request->query('per_page', 50), 200);

        $paginated = UserActivity::where('user_id', $user->id)
            ->latest('created_at')
            ->paginate($perPage);

        $items = collect($paginated->items())->map(function ($row) {
            $row->action_label = UserActivity::label($row->action);
            return $row;
        });

        // Counts by action over the last week, so an admin can see shape at a
        // glance without paging through every row.
        $summary = UserActivity::where('user_id', $user->id)
            ->where('created_at', '>=', now()->subWeek())
            ->select('action', DB::raw('COUNT(*) as count'))
            ->groupBy('action')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => [
                'action' => $r->action,
                'label'  => UserActivity::label($r->action),
                'count'  => (int) $r->count,
            ]);

        return response()->json([
            'success' => true,
            'user' => [
                'id'               => $user->id,
                'full_name'        => $user->full_name,
                'email'            => $user->email,
                'is_active'        => $user->is_active !== false,
                'suspended_at'     => $user->suspended_at,
                'suspended_reason' => $user->suspended_reason,
                'is_pro'           => (bool) $user->is_pro,
                'ai_credits'       => (int) $user->ai_credits,
                'last_seen_at'     => $user->last_seen_at,
                'last_ip'          => $user->last_ip,
                'created_at'       => $user->created_at,
            ],
            'risk'          => $scorer->score($user),
            'week_summary'  => $summary,
            'activities'    => $items,
            'total'         => $paginated->total(),
            'totalPages'    => $paginated->lastPage(),
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** GET /api/admin/risk-review — accounts worth a human look */
    public function riskReview(Request $request, UserRiskScorer $scorer)
    {
        $flags = $scorer->bulkFlags(100);

        if (empty($flags)) {
            return response()->json([
                'success' => true,
                'users'   => [],
                'message' => 'No accounts are showing unusual patterns right now.',
            ]);
        }

        $users = User::whereIn('id', array_keys($flags))->get();

        // Full scoring only for the shortlist, so the expensive per-user
        // signals never run across the whole table.
        $rows = $users->map(function ($u) use ($scorer) {
            $risk = $scorer->score($u);
            return [
                'id'           => $u->id,
                'full_name'    => $u->full_name,
                'email'        => $u->email,
                'is_active'    => $u->is_active !== false,
                'ai_credits'   => (int) $u->ai_credits,
                'is_pro'       => (bool) $u->is_pro,
                'last_seen_at' => $u->last_seen_at,
                'last_ip'      => $u->last_ip,
                'created_at'   => $u->created_at,
                'risk'         => $risk,
            ];
        })
        ->sortByDesc(fn ($r) => $r['risk']['score'])
        ->values();

        return response()->json([
            'success' => true,
            'users'   => $rows,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** PUT /api/admin/users/{id}/suspend */
    public function suspend(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:255',
        ]);

        $user = User::findOrFail($id);

        if ($user->isSuspended()) {
            return response()->json([
                'success' => false,
                'message' => 'This account is already suspended.',
            ], 409);
        }

        $user->forceFill([
            'is_active'        => false,
            'suspended_at'     => now(),
            'suspended_reason' => $validated['reason'],
            'suspended_by'     => optional($request->user())->id,
        ])->save();

        // Kill every live session immediately — otherwise suspension only
        // takes effect the next time they try to log in.
        $revoked = $user->tokens()->count();
        $user->tokens()->delete();

        $this->recorder->record($user->id, 'admin.suspend', $request, [
            'reason'         => $validated['reason'],
            'tokens_revoked' => $revoked,
            'by_admin'       => optional($request->user())->email,
        ], 200);

        return response()->json([
            'success' => true,
            'message' => "Account suspended and {$revoked} active session(s) revoked.",
            'user'    => $user->fresh(),
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** PUT /api/admin/users/{id}/reactivate */
    public function reactivate(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $user->forceFill([
            'is_active'        => true,
            'suspended_at'     => null,
            'suspended_reason' => null,
            'suspended_by'     => null,
        ])->save();

        $this->recorder->record($user->id, 'admin.reactivate', $request, [
            'by_admin' => optional($request->user())->email,
        ], 200);

        return response()->json([
            'success' => true,
            'message' => 'Account reactivated. The user can sign in again.',
            'user'    => $user->fresh(),
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * GET /api/admin/users/{id}/deletion-preview
     * Shows exactly what a delete would destroy, before anyone commits to it.
     */
    public function deletionPreview($id)
    {
        $user = User::findOrFail($id);

        $paidCount = Transaction::where('user_id', $user->id)
            ->where('status', 'SUCCESS')
            ->count();

        return response()->json([
            'success' => true,
            'user'    => [
                'id'        => $user->id,
                'full_name' => $user->full_name,
                'email'     => $user->email,
            ],
            'will_delete' => [
                'tracked_applications' => ApplicationTracker::where('user_id', $user->id)->count(),
                'interview_rounds'     => InterviewRound::where('user_id', $user->id)->count(),
                'activity_records'     => UserActivity::where('user_id', $user->id)->count(),
                'saved_jobs'           => DB::table('saved_jobs')->where('user_id', $user->id)->count(),
                'ai_matches'           => DB::table('job_matches')->where('user_id', $user->id)->count(),
                'resume_checks'        => DB::table('resume_health_checks')->where('user_id', $user->id)->count(),
                'uploaded_resume'      => $user->resume ? 1 : 0,
                'uploaded_image'       => $user->profile_image ? 1 : 0,
            ],
            'successful_payments' => $paidCount,
            'blocked'             => $paidCount > 0,
            'warning' => $paidCount > 0
                ? "This account has {$paidCount} successful payment(s). Deleting it destroys the financial "
                    . 'record tied to those transactions. Suspending is almost always the right choice instead. '
                    . 'Pass force=true only if you have a legal obligation to erase the account.'
                : 'Deletion is permanent and cannot be undone. Suspension is reversible — prefer it unless '
                    . 'you specifically need the data gone.',
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * DELETE /api/admin/users/{id}
     *
     * Requires the account's own email as confirmation, so a misplaced click
     * cannot erase somebody. Transactions are detached rather than deleted:
     * the payment record survives with a null user, because destroying
     * financial history to remove one account is rarely what anyone wants.
     */
    public function destroy(Request $request, $id)
    {
        $validated = $request->validate([
            'confirm_email' => 'required|string',
            'reason'        => 'nullable|string|max:255',
        ]);

        $user = User::findOrFail($id);

        if (strcasecmp(trim($validated['confirm_email']), (string) $user->email) !== 0) {
            return response()->json([
                'success' => false,
                'message' => 'Confirmation email does not match this account. Nothing was deleted.',
            ], 422);
        }

        $paidCount = Transaction::where('user_id', $user->id)
            ->where('status', 'SUCCESS')
            ->count();

        if ($paidCount > 0 && !$request->boolean('force')) {
            return response()->json([
                'success' => false,
                'message' => "This account has {$paidCount} successful payment(s). Deleting destroys that "
                    . 'financial record. Suspend instead, or resend with force=true if you must erase it.',
                'requires_force' => true,
            ], 409);
        }

        $snapshot = [
            'id'         => $user->id,
            'email'      => $user->email,
            'full_name'  => $user->full_name,
            'created_at' => (string) $user->created_at,
            'reason'     => $validated['reason'] ?? null,
            'by_admin'   => optional($request->user())->email,
            'paid_count' => $paidCount,
        ];

        DB::transaction(function () use ($user) {
            // Children without a cascading FK need clearing explicitly.
            DB::table('saved_jobs')->where('user_id', $user->id)->delete();
            DB::table('job_matches')->where('user_id', $user->id)->delete();
            DB::table('resume_health_checks')->where('user_id', $user->id)->delete();
            InterviewRound::where('user_id', $user->id)->delete();
            ApplicationTracker::where('user_id', $user->id)->delete();
            UserActivity::where('user_id', $user->id)->delete();

            // Keep the money trail, drop the link to the person.
            Transaction::where('user_id', $user->id)->update(['user_id' => null]);

            $user->tokens()->delete();
            $user->delete();
        });

        $this->deleteUploads($user);

        // Outside the user table on purpose — the audit must outlive the row.
        Log::warning('ADMIN DELETED USER', $snapshot);

        return response()->json([
            'success' => true,
            'message' => "Account {$snapshot['email']} permanently deleted.",
            'deleted' => $snapshot,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Removes files the account uploaded; failures must not fail the delete. */
    private function deleteUploads(User $user): void
    {
        foreach ([$user->resume, $user->profile_image] as $path) {
            if (empty($path)) {
                continue;
            }
            try {
                $relative = str_replace('storage/', '', $path);
                if (Storage::disk('public')->exists($relative)) {
                    Storage::disk('public')->delete($relative);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed deleting upload for removed user', [
                    'path'  => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
