<?php

use App\Http\Controllers\Admin\AdminActivityController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminJobController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AiMatchController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CandidateController;
use App\Http\Controllers\Categories;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\CompanyIntelController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SkillPrevalenceController;
use App\Http\Controllers\TrackerController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PaymentController;



/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/




Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});


// Public Routes
Route::post('/register/candidate', [AuthController::class, 'registerCandidate']);
Route::post('/register/employer', [AuthController::class, 'registerEmployer']);
Route::post('/login', [AuthController::class, 'login']);
// Protected Routes (Requires a valid token)
// 'active'   — a suspended account is rejected even if it still holds a token
// 'activity' — records meaningful actions to the per-user audit trail
Route::middleware(['auth:sanctum', 'active', 'activity'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // Future expansion:
    Route::get('/candidate/profile', [CandidateController::class, 'profile']);
    Route::put('/candidate/profile', [CandidateController::class, 'updateProfile']);
    Route::post('/candidate/profile/image', [CandidateController::class, 'updateProfileImage']);
    Route::post('/candidate/profile/resume', [CandidateController::class, 'updateResume']);

    // Saved Jobs Routes
    Route::get('/candidate/saved-jobs', [CandidateController::class, 'getSavedJobs']);
    Route::post('/candidate/jobs/{id}/save', [CandidateController::class, 'saveJob']);
    Route::delete('/candidate/jobs/{id}/save', [CandidateController::class, 'unsaveJob']);



    // AI Match Route 
    Route::post('/candidate/generate-match', [AiMatchController::class, 'generateMatch']);
    Route::get('/candidate/my-ai-matches', [AiMatchController::class, 'myMatches']);
    Route::post('/candidate/resume-health', [AiMatchController::class, 'resumeHealth']);
    Route::get('/candidate/resume-health/latest', [AiMatchController::class, 'getLatestResumeHealth']);

    // Application Tracker Routes
    // Declared before the apiResource so the literal segments are not swallowed
    // by the {tracker} wildcard.
    Route::get('tracker-autopsy', [TrackerController::class, 'autopsy']);
    Route::get('tracker/{id}/rounds', [TrackerController::class, 'rounds']);
    Route::post('tracker/{id}/rounds', [TrackerController::class, 'storeRound']);
    Route::delete('tracker/{id}/rounds/{roundId}', [TrackerController::class, 'destroyRound']);
    Route::get('tracker/{id}/ai-insights', [TrackerController::class, 'getAiInsights']);
    Route::apiResource('tracker', TrackerController::class);

    Route::post('/payments/create-order', [PaymentController::class, 'createOrder']);
    Route::post('/payments/verify', [PaymentController::class, 'verifyPayment']);
});


// Forgot / Reset Password (public — no token needed)
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password',  [AuthController::class, 'resetPassword']);

// Webhook Route (Open to public, verified by signature)
Route::post('/webhooks/razorpay', [PaymentController::class, 'webhook']);


// Company interview intelligence — public read, so candidates can check a
// company before a loop without having to sign up first.
Route::get('company-intel', [CompanyIntelController::class, 'directory']);
Route::get('company-intel/{company}', [CompanyIntelController::class, 'show']);

// Measured skill demand, computed from indexed postings.
Route::get('skill-prevalence', [SkillPrevalenceController::class, 'index']);

Route::get('getAllJobs', [ClientController::class, 'index']);
Route::post('contactus', [ClientController::class, 'contactUs']);
Route::get('jobs-search', [ClientController::class, 'search']);
Route::post('/jobs/filter', [ClientController::class, 'filter']);
Route::get('sitemap.xml', [SitemapController::class, 'generateSitemap']);

// Public: a single job by id, used by the job detail page.
Route::get('job/{id}', [AdminController::class, 'jobsbyId']);

/*
 * Destructive and PII-exposing operations. These were previously public — any
 * unauthenticated caller could delete every job or download the full contact
 * list. They now require an authenticated admin, matching the /api/admin/*
 * group below.
 *
 * `adminlogin` (AdminController@login) has been removed entirely: it compared
 * passwords in plaintext and returned the whole admin row as a "token".
 * Use POST /api/admin/login, which hashes and issues a real Sanctum token.
 */
Route::middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::post('job', [AdminController::class, 'insertJobs']);
    Route::delete('deletejob/{id}', [AdminController::class, 'deleteJob']);
    Route::delete('deleteFeedback/{id}', [AdminController::class, 'deleteUserFeedback']);
    Route::post('updateJob/{id}', [AdminController::class, 'updateJob']);
    Route::get('getContacts', [AdminController::class, 'getContactUs']);
    Route::delete('deletePost/{id}', [AdminController::class, 'deletePost']);
});

Route::get('getAllBatches', [AdminController::class, 'getAllBatches']);
Route::get('getAllRoles', [AdminController::class, 'getAllRoles']);
Route::get('getAllDomains', [AdminController::class, 'getAllDomains']);
Route::get('getAllCompaniTypes', [AdminController::class, 'getAllCompaniTypes']);
Route::get('getAllLocations', [AdminController::class, 'getAllLocations']);
Route::get('getAllPayRanges', [AdminController::class, 'getAllPayRanges']);
Route::get('getAllLocations', [AdminController::class, 'getAllLocations']);

// Getting Jobs Routes by Experience Level
Route::get('getInternJobs', [AdminController::class, 'getInternJobs']);
Route::get('getFreshersJobs', [AdminController::class, 'getFreshersJobs']);
Route::get('get01YearsJobs', [AdminController::class, 'get01YearsJobs']);
Route::get('get13YearsJobs', [AdminController::class, 'get13YearsJobs']);
Route::get('get35YearsJobs', [AdminController::class, 'get35YearsJobs']);
Route::get('getSeniorRolesJobs', [AdminController::class, 'getSeniorRolesJobs']);
Route::get('getMagerialOrLeadershipJobs', [AdminController::class, 'getMagerialOrLeadershipJobs']);

// Getting Jobs Routes by Domain Wise
Route::get('getAIMLNLPJobs', [AdminController::class, 'getAIMLNLPJobs']);
Route::get('getBigDataJobs', [AdminController::class, 'getBigDataJobs']);
Route::get('getBlockchainJobs', [AdminController::class, 'getBlockchainJobs']);
Route::get('getCloudComputingJobs', [AdminController::class, 'getCloudComputingJobs']);
Route::get('getGameDevelopmentJobs', [AdminController::class, 'getGameDevelopmentJobs']);
Route::get('getAppDevelopmentJobs', [AdminController::class, 'getAppDevelopmentJobs']);
Route::get('getWebDevelopmentJobs', [AdminController::class, 'getWebDevelopmentJobs']);
Route::get('getARVRJobs', [AdminController::class, 'getARVRJobs']);
Route::get('getOpenSourceHackathonJobs', [AdminController::class, 'getOpenSourceHackathonJobs']);

// Getting Jobs Routes by Location
Route::get('getBengaluruJobs', [AdminController::class, 'getBengaluruJobs']);
Route::get('getGurgaonJobs', [AdminController::class, 'getGurgaonJobs']);
Route::get('getHyderabadJobs', [AdminController::class, 'getHyderabadJobs']);
Route::get('getRemoteJobs', [AdminController::class, 'getRemoteJobs']);
Route::get('getPuneJobs', [AdminController::class, 'getPuneJobs']);
Route::get('getNoidaJobs', [AdminController::class, 'getNoidaJobs']);
Route::get('getChennaiJobs', [AdminController::class, 'getChennaiJobs']);
Route::get('getOutsideIndiaJobs', [AdminController::class, 'getOutsideIndiaJobs']);

// Getting Jobs Routes by Industry types
Route::get('getProductBasedJobs', [AdminController::class, 'getProductBasedJobs']);
Route::get('getServiceBasedJobs', [AdminController::class, 'getServiceBasedJobs']);
Route::get('getStartupsBasedJobs', [AdminController::class, 'getStartupsBasedJobs']);
Route::get('getMNCBasedJobs', [AdminController::class, 'getMNCBasedJobs']);
Route::get('getRemoteBasedJobs', [AdminController::class, 'getRemoteBasedJobs']);


// Getting Jobs Routes by Jobs Roles
Route::get('getSoftwareEngineerOrDeveloperJobs', [AdminController::class, 'getSoftwareEngineerOrDeveloperJobs']);
Route::get('getDataScientistJobs', [AdminController::class, 'getDataScientistJobs']);
Route::get('getDataAnalystJobs', [AdminController::class, 'getDataAnalystJobs']);
Route::get('getDevOpsEngineerJobs', [AdminController::class, 'getDevOpsEngineerJobs']);
Route::get('getCyberSecurityJobs', [AdminController::class, 'getCyberSecurityJobs']);
Route::get('getUIUXDesignerJobs', [AdminController::class, 'getUIUXDesignerJobs']);
Route::get('getFrontendDeveloperJobs', [AdminController::class, 'getFrontendDeveloperJobs']);
Route::get('getBackendDeveloperJobs', [AdminController::class, 'getBackendDeveloperJobs']);
Route::get('getFullStackDeveloperJobs', [AdminController::class, 'getFullStackDeveloperJobs']);
Route::get('getQAAutomationTesterJobs', [AdminController::class, 'getQAAutomationTesterJobs']);
Route::get('getTechnicalSupportJobs', [AdminController::class, 'getTechicalSupportEngineerJobs']);
Route::get('getCloudEngineerJobs', [AdminController::class, 'getCloudEngineerJobs']);
Route::get('getMachineLearningEngineerJobs', [AdminController::class, 'getMachineLearningEngineerJobs']);



// Interview Blog Posts Routes — public reads
Route::post('subscribeNewsletter', [ClientController::class, 'userSubscribeForEmailNotify']);
Route::get('getAllBlogPosts', [ClientController::class, 'getAllBlogPosts']);
Route::get('getBlogPostsByID/{id}', [ClientController::class, 'getBlogPostsByID']);

// Categories — public reads, used to build the job filter UI.
Route::get('getCategory', [Categories::class, 'getCategory']);
Route::get('getRolesCat', [Categories::class, 'getRolesCat']);
Route::get('getCompanyCat', [Categories::class, 'getCompanyCat']);
Route::get('getCategories', [Categories::class, 'getCategories']);
Route::get('getDomainCat', [Categories::class, 'geDomainCat']);
Route::get('getExpLevelCat', [Categories::class, 'getExpLevelCat']);
Route::get('getLocationCat', [Categories::class, 'getLocationCat']);
Route::get('getPayCat', [Categories::class, 'getPayCat']);
Route::get('getBatchCat', [Categories::class, 'getBatchCat']);

/*
 * Content and taxonomy writes. Previously public, which let anyone insert
 * arbitrary blog posts and category rows, and read the full newsletter
 * subscriber list (PII).
 */
Route::middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::post('insertBlogPosts', [ClientController::class, 'insertBlogPosts']);
    Route::get('getAllUserSubscriberForEmailNotify', [ClientController::class, 'getAllUserSubscriberForEmailNotify']);

    Route::post('insertCategory', [Categories::class, 'addCategories']);
    Route::post('insertRoleCat', [Categories::class, 'insertRoleCat']);
    Route::post('insertCompanyCat', [Categories::class, 'insertCompanyCat']);
    Route::post('insertCategories', [Categories::class, 'insertCategories']);
    Route::post('insertDomainCat', [Categories::class, 'insertDomainCat']);
    Route::post('insertExpLevelCat', [Categories::class, 'insertExpLevelCat']);
    Route::post('insertLocationCat', [Categories::class, 'insertLocationCat']);
    Route::post('insertPayCat', [Categories::class, 'insertPayCat']);
    Route::post('insertBatchCat', [Categories::class, 'insertBatchCat']);
});



// ── Admin Routes ───────────────────────────────────────────────
Route::prefix('admin')->group(function () {
    // Public: no token required
    Route::post('/login',  [AdminAuthController::class, 'login']);
    // Protected: valid admin token required
    Route::middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        // Stats
        Route::get('/stats', [AdminJobController::class, 'stats']);
        // Jobs CRUD
        Route::get('/jobs',                    [AdminJobController::class, 'index']);
        Route::get('/jobs/{id}',               [AdminJobController::class, 'show']);
        Route::put('/jobs/{id}',               [AdminJobController::class, 'update']);
        Route::put('/jobs/{id}/publish',       [AdminJobController::class, 'publish']);
        Route::put('/jobs/{id}/toggle-featured',[AdminJobController::class, 'toggleFeatured']);
        Route::put('/jobs/{id}/toggle-urgent', [AdminJobController::class, 'toggleUrgent']);
        Route::delete('/jobs/{id}',            [AdminJobController::class, 'destroy']);
        Route::post('/jobs/{id}/logo',         [AdminJobController::class, 'uploadLogo']);
        // Users
        Route::get('/users',                        [AdminUserController::class, 'index']);

        // ── User oversight: activity trail, risk review, moderation ──
        // Declared before /users/{id} so the literal segments are not captured
        // by the wildcard.
        Route::get('/activity',                     [AdminActivityController::class, 'index']);
        Route::get('/risk-review',                  [AdminActivityController::class, 'riskReview']);
        Route::get('/users/{id}/activity',          [AdminActivityController::class, 'forUser']);
        Route::get('/users/{id}/deletion-preview',  [AdminActivityController::class, 'deletionPreview']);
        Route::put('/users/{id}/suspend',           [AdminActivityController::class, 'suspend']);
        Route::put('/users/{id}/reactivate',        [AdminActivityController::class, 'reactivate']);
        Route::delete('/users/{id}',                [AdminActivityController::class, 'destroy']);

        Route::get('/users/{id}',                   [AdminUserController::class, 'show']);
        Route::put('/users/{id}/toggle-status',     [AdminUserController::class, 'toggleStatus']);
        Route::put('/users/{id}/revoke-pro',        [AdminUserController::class, 'revokePro']);
        Route::get('/pro-subscribers',              [AdminUserController::class, 'proSubscribers']);
        Route::get('/ai-usage',                     [AdminUserController::class, 'aiUsage']);
        Route::get('/resume-checks',                [AdminUserController::class, 'resumeChecks']);
        Route::get('/transactions',                 [AdminUserController::class, 'transactions']);
        Route::get('/logs',                         [AdminUserController::class, 'getLogs']);
        Route::delete('/logs/clear',                [AdminUserController::class, 'clearLogs']);
    });
});