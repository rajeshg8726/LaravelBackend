<?php

namespace App\Http\Controllers;

use App\Services\CompanyIntelService;
use Illuminate\Http\Request;

/**
 * Serves crowdsourced interview intelligence.
 *
 * Read endpoints are public on purpose: this is the thing candidates most need
 * before a loop, and gating it behind signup would defeat the point of building
 * it. Writing rounds requires auth and happens through the tracker.
 */
class CompanyIntelController extends Controller
{
    public function show(Request $request, CompanyIntelService $intel, string $company)
    {
        $company = trim(urldecode($company));

        if ($company === '' || mb_strlen($company) > 150) {
            return response()->json([
                'success' => false,
                'message' => 'Provide a company name.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data'    => $intel->forCompany($company),
        ]);
    }

    /** Companies with enough reports to show a pattern. */
    public function directory(Request $request, CompanyIntelService $intel)
    {
        $limit = min((int) $request->query('limit', 40), 100);

        return response()->json([
            'success' => true,
            'data'    => $intel->directory($limit),
        ]);
    }
}
