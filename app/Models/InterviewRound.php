<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class InterviewRound extends Model
{
    use HasFactory;

    protected $table = 'interview_rounds';

    protected $fillable = [
        'user_id',
        'application_id',
        'company_key',
        'company_name',
        'job_title',
        'round_number',
        'round_type',
        'outcome',
        'difficulty',
        'topics',
        'notes',
        'occurred_at',
    ];

    protected $casts = [
        'occurred_at'  => 'datetime',
        'round_number' => 'integer',
        'difficulty'   => 'integer',
    ];

    public const ROUND_TYPES = [
        'aptitude', 'oa', 'dsa', 'fundamentals', 'system_design',
        'project_deep_dive', 'take_home', 'behavioural', 'hiring_manager',
        'hr', 'other',
    ];

    public const OUTCOMES = ['passed', 'failed', 'pending', 'withdrew'];

    public static function roundTypeLabel(string $type): string
    {
        return [
            'aptitude'          => 'Aptitude test',
            'oa'                => 'Online assessment',
            'dsa'               => 'DSA / coding round',
            'fundamentals'      => 'CS fundamentals',
            'system_design'     => 'System design',
            'project_deep_dive' => 'Project deep dive',
            'take_home'         => 'Take-home assignment',
            'behavioural'       => 'Behavioural',
            'hiring_manager'    => 'Hiring manager',
            'hr'                => 'HR / culture fit',
            'other'             => 'Other',
        ][$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * Normalises a company name into a grouping key so "Zoho", "ZOHO " and
     * "Zoho Corporation" aggregate into one profile.
     */
    public static function normaliseCompany(string $name): string
    {
        $key = strtolower(trim($name));
        $key = preg_replace('/\b(pvt|private|ltd|limited|inc|incorporated|llp|llc|corp|corporation|technologies|technology|labs|india)\b/i', '', $key);
        $key = preg_replace('/[^a-z0-9]+/', ' ', $key);

        return Str::limit(trim(preg_replace('/\s+/', ' ', $key)), 140, '');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function application()
    {
        return $this->belongsTo(ApplicationTracker::class, 'application_id');
    }
}
