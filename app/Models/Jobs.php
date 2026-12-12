<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Jobs extends Model
{
    

    protected $table = 'jobs'; 

    protected $fillable = [
        'title',
        'role',
        'pay',
        'location',
        'description',
        'eligibility',
        'rolesAndResponsibilities',
        'requirements',
        'niceToHave',
        'jobtype',
        'jobbyrole',
        'jobbycity',
        'batch1',
        'batch2',
        'batch3',
        'jobpayrange', // Optional field for job pay range
        'jobexplevel', // for job experience level like intern, fresher,
        'joblink',
        'batches',
        'image',
        'is_featured',
        'is_urgent',
        'status',
        'ats_source',
        'verification_tier',
        'experience_years_required',
        'is_fresher_friendly',
        'work_mode',
        'remote_restriction',
    ];

    protected $casts = [
        'is_fresher_friendly'       => 'boolean',
        'experience_years_required' => 'integer',
    ];

    /**
     * Ships the trust verdict with every job payload so the frontend never has
     * to guess at legitimacy — it previously invented a score client-side.
     */
    protected $appends = ['verification', 'work_mode_label'];

    public function getVerificationAttribute(): array
    {
        $verifier = app(\App\Services\JobVerificationService::class);
        $tier = $this->verification_tier ?: \App\Services\JobVerificationService::TIER_UNVERIFIED;

        return $verifier->explain($tier, $this->ats_source) + [
            'tier'       => $tier,
            'ats_source' => $this->ats_source,
        ];
    }

    /** Postings that demand no prior professional experience. */
    public function scopeFresherFriendly(\Illuminate\Database\Eloquent\Builder $query)
    {
        return $query->where('is_fresher_friendly', true);
    }

    /**
     * Roles a candidate can take from anywhere.
     *
     * Deliberately excludes remote_restricted: a posting locked to one country
     * is not an opportunity for a visitor outside it, and surfacing it as
     * "remote" wastes the application.
     */
    public function scopeRemoteGlobal(\Illuminate\Database\Eloquent\Builder $query)
    {
        return $query->where('work_mode', \App\Services\RemoteWorkClassifier::MODE_REMOTE_GLOBAL);
    }

    /** Any remote role, including region-restricted ones. */
    public function scopeAnyRemote(\Illuminate\Database\Eloquent\Builder $query)
    {
        return $query->whereIn('work_mode', [
            \App\Services\RemoteWorkClassifier::MODE_REMOTE_GLOBAL,
            \App\Services\RemoteWorkClassifier::MODE_REMOTE_RESTRICTED,
        ]);
    }

    /** Human-readable work mode, so the UI never renders a bare enum. */
    public function getWorkModeLabelAttribute(): string
    {
        return app(\App\Services\RemoteWorkClassifier::class)
            ->label($this->work_mode ?? 'onsite', $this->remote_restriction);
    }

    /** Postings we can prove are served by the employer themselves. */
    public function scopeVerified(\Illuminate\Database\Eloquent\Builder $query)
    {
        return $query->where('verification_tier', \App\Services\JobVerificationService::TIER_ATS);
    }

    /**
     * Hides roles that will auto-reject a candidate on years of experience.
     * Research finding: every interviewee complained that "fresher" roles demand
     * experience they cannot have. Showing those roles wastes their time.
     */
    public function scopeWithinExperience(\Illuminate\Database\Eloquent\Builder $query, ?int $years)
    {
        if ($years === null) {
            return $query;
        }

        return $query->where(function ($q) use ($years) {
            $q->whereNull('experience_years_required')
              ->orWhere('experience_years_required', '<=', $years);
        });
    }

    public function savedByUsers()
    {
        return $this->belongsToMany(User::class, 'saved_jobs', 'job_id', 'user_id');
    }

    /**
     * The "booted" method of the model.
     *
     * @return void
     */
    protected static function booted()
    {
        static::addGlobalScope('published', function (\Illuminate\Database\Eloquent\Builder $builder) {
            $builder->where('status', 'published');
        });
    }
}
