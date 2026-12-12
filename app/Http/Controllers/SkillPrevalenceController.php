<?php

namespace App\Http\Controllers;

use App\Console\Commands\ComputeSkillPrevalence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Serves measured skill demand so the frontend can stop displaying
 * hand-authored percentages as though they were data.
 *
 * Every figure ships with the sample it came from. Where the sample is too
 * small to publish, `measured` is false and the frontend must say so rather
 * than silently falling back to a curated number dressed up as a measurement.
 */
class SkillPrevalenceController extends Controller
{
    public function index(Request $request)
    {
        $roleId = $request->query('role');

        $query = DB::table('skill_prevalence');
        if ($roleId) {
            $query->where('role_id', $roleId);
        }

        $rows = $query->orderBy('role_id')->orderByDesc('prevalence')->get();

        $byRole = [];
        foreach ($rows as $row) {
            $measured = $row->sample_size >= ComputeSkillPrevalence::MIN_SAMPLE;

            $byRole[$row->role_id]['skills'][] = [
                'skill_name'       => $row->skill_name,
                'prevalence'       => (int) $row->prevalence,
                'matched_postings' => (int) $row->matched_postings,
                'sample_size'      => (int) $row->sample_size,
                'measured'         => $measured,
            ];

            $byRole[$row->role_id]['sample_size']  = (int) $row->sample_size;
            $byRole[$row->role_id]['measured']     = $measured;
            $byRole[$row->role_id]['computed_at']  = $row->computed_at;
        }

        return response()->json([
            'success'     => true,
            'min_sample'  => ComputeSkillPrevalence::MIN_SAMPLE,
            // Stated precisely on purpose. We measure what postings *say*, which
            // is not the same as what roles require — widely assumed tools like
            // Git are under-mentioned. The UI must not round this off into
            // "required by N%".
            'methodology' => 'Percentage of indexed job postings for this role family whose '
                . 'description text mentions the skill. Measures what postings state, not what '
                . 'employers assume — ubiquitous tools are under-mentioned.',
            'data'        => $byRole,
        ]);
    }
}
