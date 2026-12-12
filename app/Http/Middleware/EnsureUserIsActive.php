<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ActivityRecorder;
use Closure;
use Illuminate\Http\Request;

/**
 * Enforces suspension on every authenticated request.
 *
 * Without this, suspending a user only stopped new logins — any token they
 * already held kept working indefinitely, which made "suspend" useless against
 * exactly the account you most want to stop. Tokens are also revoked at the
 * moment of suspension; this middleware is the second line of defence for any
 * token issued before that, or restored from a stale client.
 */
class EnsureUserIsActive
{
    public function __construct(private ActivityRecorder $recorder)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user instanceof User && $user->isSuspended()) {
            // Revoke on sight so the next request does not even reach here.
            try {
                $user->tokens()->delete();
            } catch (\Throwable) {
                // Non-fatal: the 403 below still blocks the request.
            }

            $this->recorder->record($user->id, 'auth.blocked', $request, [
                'reason' => $user->suspended_reason,
            ], 403);

            return response()->json([
                'success'   => false,
                'suspended' => true,
                'message'   => $user->suspended_reason
                    ? "Your account has been suspended: {$user->suspended_reason}"
                    : 'Your account has been suspended. Contact support if you believe this is a mistake.',
            ], 403);
        }

        return $next($request);
    }
}
