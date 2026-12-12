<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Writes the per-user audit trail the admin panel reads.
 *
 * Recording must never break the request it is recording. Every write is
 * wrapped so a logging failure degrades to a warning in the error log rather
 * than a 500 for the user — losing one audit row is always preferable to
 * losing the action itself.
 */
class ActivityRecorder
{
    /** Maps an action key to its coarse category for filtering. */
    private const CATEGORIES = [
        'auth'    => 'auth',
        'profile' => 'profile',
        'ai'      => 'ai',
        'tracker' => 'tracker',
        'job'     => 'job',
        'payment' => 'payment',
        'admin'   => 'admin',
    ];

    public function record(
        ?int $userId,
        string $action,
        ?Request $request = null,
        array $meta = [],
        ?int $statusCode = null
    ): void {
        if ($userId === null) {
            return;
        }

        try {
            $request ??= request();

            UserActivity::create([
                'user_id'     => $userId,
                'action'      => $action,
                'category'    => $this->categoryFor($action),
                'ip_address'  => $request?->ip(),
                'user_agent'  => $request ? substr((string) $request->userAgent(), 0, 255) : null,
                'route'       => $request ? substr($request->path(), 0, 120) : null,
                'method'      => $request?->method(),
                'status_code' => $statusCode,
                'meta'        => $meta ?: null,
                'created_at'  => now(),
            ]);

            // Cheap presence tracking so the admin list can show "last seen"
            // without scanning the activity table.
            User::where('id', $userId)->update([
                'last_seen_at' => now(),
                'last_ip'      => $request?->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('ActivityRecorder failed', [
                'action' => $action,
                'user'   => $userId,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    private function categoryFor(string $action): string
    {
        $prefix = explode('.', $action)[0] ?? 'other';
        return self::CATEGORIES[$prefix] ?? 'other';
    }
}
