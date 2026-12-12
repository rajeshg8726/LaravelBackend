<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserActivity extends Model
{
    use HasFactory;

    protected $table = 'user_activities';

    /** Rows are immutable facts; only created_at is meaningful. */
    public $timestamps = false;

    protected $fillable = [
        'user_id', 'action', 'category', 'ip_address', 'user_agent',
        'route', 'method', 'status_code', 'meta', 'created_at',
    ];

    protected $casts = [
        'meta'       => 'array',
        'created_at' => 'datetime',
    ];

    /** Human labels so the admin UI never renders a bare key. */
    public const LABELS = [
        'auth.login'            => 'Signed in',
        'auth.login_failed'     => 'Failed sign-in',
        'auth.register'         => 'Account created',
        'auth.logout'           => 'Signed out',
        'auth.blocked'          => 'Blocked (suspended account)',
        'auth.password_reset'   => 'Password reset',
        'profile.update'        => 'Updated profile',
        'profile.resume_upload' => 'Uploaded resume',
        'profile.image_upload'  => 'Uploaded profile image',
        'ai.match'              => 'Ran AI job match',
        'ai.resume_health'      => 'Ran resume health check',
        'ai.tracker_insight'    => 'Requested tracker AI insight',
        'tracker.create'        => 'Tracked an application',
        'tracker.update'        => 'Updated an application',
        'tracker.delete'        => 'Deleted an application',
        'tracker.round_log'     => 'Logged an interview round',
        'job.save'              => 'Saved a job',
        'job.unsave'            => 'Unsaved a job',
        'payment.order'         => 'Started a payment',
        'payment.verify'        => 'Completed a payment',
        'admin.suspend'         => 'Suspended by admin',
        'admin.reactivate'      => 'Reactivated by admin',
    ];

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? ucfirst(str_replace(['.', '_'], ' ', $action));
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeInLast($query, int $minutes)
    {
        return $query->where('created_at', '>=', now()->subMinutes($minutes));
    }
}
