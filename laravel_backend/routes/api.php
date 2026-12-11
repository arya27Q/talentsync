<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Admin\AdminPortalController;
use App\Http\Controllers\Api\Mentor\MentorCatalogController;
use App\Http\Controllers\Api\Mentor\MentorDashboardController;
use App\Http\Controllers\Api\Mentor\MentoringAssignmentController;
use App\Http\Controllers\Api\Mentor\MentoringClassController;
use App\Http\Controllers\Api\Mentor\MentoringEnrollmentController;
use App\Http\Controllers\Api\Mentor\MentoringMessageController;
use App\Http\Controllers\Api\Mentor\MentorPremiumSubscriptionController;
use App\Http\Controllers\Api\Mentor\MentorProfileController;
use App\Http\Controllers\Api\Msme\MsmeApplicantController;
use App\Http\Controllers\Api\Msme\MsmeDashboardController;
use App\Http\Controllers\Api\Msme\MsmeFinanceController;
use App\Http\Controllers\Api\Msme\MsmeProfileController;
use App\Http\Controllers\Api\Msme\MsmeProjectController;
use App\Http\Controllers\Api\Msme\MsmeSubmissionController;
use App\Http\Controllers\Api\Shared\AuthController;
use App\Http\Controllers\Api\Shared\DisputeController;
use App\Http\Controllers\Api\Shared\InboxController;
use App\Http\Controllers\Api\Shared\MediaProxyController;
use App\Http\Controllers\Api\Shared\NotificationController;
use App\Http\Controllers\Api\Shared\PasswordResetController;
use App\Http\Controllers\Api\Shared\WalletController;
use App\Http\Controllers\Api\Student\PortfolioController;
use App\Http\Controllers\Api\Student\ProjectController;
use App\Http\Controllers\Api\Student\StudentDashboardController;
use App\Http\Controllers\Api\Student\StudentProfileController;
use App\Http\Controllers\Api\Student\StudentProjectController;
use App\Http\Controllers\Api\Student\WorkspaceMessageController;
use App\Http\Controllers\Api\Student\WorkspaceTaskController;

Route::get('/', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'TalentSync RESTful API',
        'version' => '1.0.0',
        'health_check' => url('/up'),
        'admin_portal' => 'https://talentsync-admin.vercel.app',
        'endpoints' => [
            'auth_login' => '/api/auth/login',
            'student_dashboard' => '/api/student/dashboard',
            'msme_dashboard' => '/api/msme/dashboard',
            'mentor_dashboard' => '/api/mentoring/mentor/dashboard',
            'admin_dashboard' => '/api/admin/dashboard',
        ],
    ]);
});

Route::get('/media/file', [MediaProxyController::class, 'show'])->middleware('throttle:120,1');

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/register-mentor', [AuthController::class, 'registerMentor'])->middleware('throttle:5,1');
    Route::post('/password-reset/request', [PasswordResetController::class, 'submitRequest'])->middleware('throttle:5,1');
    Route::post('/password-reset/confirm', [PasswordResetController::class, 'confirmReset'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::middleware('not_suspended')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/switch-role', [AuthController::class, 'switchRole']);
            Route::get('/sessions', [AuthController::class, 'sessions']);
            Route::delete('/sessions/others', [AuthController::class, 'revokeOtherSessions']);
        });
    });
});

Route::middleware(['auth:sanctum', 'role:student'])->prefix('student')->group(function () {
    Route::get('/dashboard', [StudentDashboardController::class, 'index']);
    Route::get('/profile', [StudentProfileController::class, 'show']);
    Route::match(['put', 'post'], '/profile', [StudentProfileController::class, 'update']);
    Route::get('/settings/privacy', [StudentProfileController::class, 'privacy']);
    Route::patch('/settings/privacy', [StudentProfileController::class, 'updatePrivacy']);
    Route::put('/security/pin', [StudentProfileController::class, 'updatePin'])->middleware('throttle:10,1');
    Route::post('/skills/{skill}/verify', [StudentProfileController::class, 'verifySkill']);
    Route::post('/portfolio/github/sync', [StudentProfileController::class, 'githubSync']);
    Route::delete('/portfolio/github', [StudentProfileController::class, 'githubDisconnect']);
    Route::get('/mentor-eligibility', [StudentProfileController::class, 'mentorEligibility']);
    Route::post('/switch-to-mentor', [StudentProfileController::class, 'switchToMentor']);
    Route::delete('/account', [StudentProfileController::class, 'destroyAccount']);
    Route::get('/projects', [StudentProjectController::class, 'index']);
    Route::get('/portfolio', [PortfolioController::class, 'index']);
    Route::get('/certificates', [PortfolioController::class, 'certificates']);
});

Route::middleware(['auth:sanctum', 'not_suspended'])->group(function () {
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::get('/projects/{project}', [ProjectController::class, 'show']);
    Route::post('/projects/{project}/bookmark', [ProjectController::class, 'toggleBookmark'])
        ->middleware('role:student');
    Route::get('/projects/{project}/apply-context', [ProjectController::class, 'applyContext'])
        ->middleware('role:student');
    Route::post('/projects/{project}/apply', [ProjectController::class, 'apply'])
        ->middleware('role:student');

    Route::get('/projects/{project}/milestones', [StudentProjectController::class, 'milestones'])
        ->middleware('role:student');
    Route::post('/projects/{project}/milestones', [StudentProjectController::class, 'addMilestone'])
        ->middleware('role:student');
    Route::post('/milestones/{milestone}/submissions', [StudentProjectController::class, 'submitDeliverable'])
        ->middleware('role:student');
    Route::get('/projects/{project}/completion-summary', [StudentProjectController::class, 'completionSummary'])
        ->middleware('role:student');
    Route::post('/projects/{project}/review-client', [StudentProjectController::class, 'reviewClient'])
        ->middleware('role:student');

    Route::get('/projects/{project}/tasks', [WorkspaceTaskController::class, 'index'])
        ->middleware('role:student|msme');
    Route::post('/projects/{project}/tasks', [WorkspaceTaskController::class, 'store'])
        ->middleware('role:student');
    Route::patch('/tasks/{task}', [WorkspaceTaskController::class, 'update'])
        ->middleware('role:student');
    Route::delete('/tasks/{task}', [WorkspaceTaskController::class, 'destroy'])
        ->middleware('role:student');

    Route::get('/projects/{project}/messages', [WorkspaceMessageController::class, 'index'])
        ->middleware('role:student|msme');
    Route::post('/projects/{project}/messages', [WorkspaceMessageController::class, 'store'])
        ->middleware('role:student|msme');

    Route::get('/portfolio/case-studies/{portfolio}', [PortfolioController::class, 'caseStudy']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);

    Route::get('/inbox', [InboxController::class, 'index'])->middleware('role:student|msme');
    Route::post('/disputes', [DisputeController::class, 'store'])->middleware(['not_suspended', 'throttle:5,1']);
});

Route::middleware(['auth:sanctum', 'not_suspended'])->prefix('mentoring')->group(function () {
    Route::get('/mentors', [MentorCatalogController::class, 'mentors']);
    Route::get('/mentors/{mentor}', [MentorCatalogController::class, 'showMentor']);
    Route::post('/mentors/{mentor}/bookmark', [MentorCatalogController::class, 'toggleMentorBookmark'])
        ->middleware('role:student');
    Route::get('/classes', [MentorCatalogController::class, 'classes']);
    Route::get('/classes/{mentoringClass}', [MentorCatalogController::class, 'showClass']);
    Route::post('/classes/{mentoringClass}/book', [MentoringEnrollmentController::class, 'book'])
        ->middleware('role:student');

    Route::get('/student/mentors', [MentoringEnrollmentController::class, 'studentMentors'])
        ->middleware('role:student');
    Route::get('/enrollments/mine', [MentoringEnrollmentController::class, 'studentIndex'])
        ->middleware('role:student');
    Route::get('/enrollments/{enrollment}', [MentoringEnrollmentController::class, 'show'])
        ->middleware('role:student|mentor');
    Route::get('/enrollments/{enrollment}/materials', [MentoringEnrollmentController::class, 'materials']);
    Route::get('/enrollments/{enrollment}/student-overview', [MentoringEnrollmentController::class, 'studentOverview']);
    Route::patch('/enrollments/{enrollment}/action-items/{item}', [MentoringEnrollmentController::class, 'toggleActionItem'])
        ->middleware('role:student');
    Route::patch('/enrollments/{enrollment}/attendance', [MentoringEnrollmentController::class, 'attendance'])
        ->middleware('role:mentor');
    Route::patch('/enrollments/{enrollment}/decision', [MentoringEnrollmentController::class, 'decide'])
        ->middleware('role:mentor');
    Route::post('/enrollments/{enrollment}/assessment', [MentoringEnrollmentController::class, 'assess'])
        ->middleware('role:mentor');
    Route::post('/enrollments/{enrollment}/endorse', [MentoringEnrollmentController::class, 'endorse'])
        ->middleware('role:mentor');
    Route::post('/enrollments/{enrollment}/confirm-completion', [MentoringEnrollmentController::class, 'confirmCompletion'])
        ->middleware('role:student');
    Route::get('/enrollments/{enrollment}/messages', [MentoringMessageController::class, 'index']);
    Route::post('/enrollments/{enrollment}/messages', [MentoringMessageController::class, 'store']);
    Route::get('/enrollments/{enrollment}/assignments', [MentoringAssignmentController::class, 'index']);
    Route::post('/assignments/{assignment}/submissions', [MentoringAssignmentController::class, 'submit'])
        ->middleware('role:student');
    Route::patch('/submissions/{submission}/review', [MentoringAssignmentController::class, 'review'])
        ->middleware('role:mentor');

    Route::middleware('role:mentor')->prefix('mentor')->group(function () {
        Route::get('/profile', [MentorProfileController::class, 'show']);
        Route::match(['put', 'post'], '/profile', [MentorProfileController::class, 'update']);
        Route::delete('/account', [MentorProfileController::class, 'destroyAccount']);
        Route::get('/dashboard', [MentorDashboardController::class, 'index']);
        Route::get('/classes', [MentoringClassController::class, 'index']);
        Route::post('/classes', [MentoringClassController::class, 'store']);
        Route::post('/classes/{mentoringClass}/assignments', [MentoringAssignmentController::class, 'store']);
        Route::post('/classes/{mentoringClass}/materials', [MentoringEnrollmentController::class, 'storeMaterial']);
        Route::put('/classes/{mentoringClass}', [MentoringClassController::class, 'update']);
        Route::delete('/classes/{mentoringClass}', [MentoringClassController::class, 'destroy']);
        Route::get('/enrollments', [MentoringEnrollmentController::class, 'mentorIndex']);
        Route::post('/premium-subscriptions', [MentorPremiumSubscriptionController::class, 'store']);
        Route::get('/premium-subscriptions', [MentorPremiumSubscriptionController::class, 'index']);
    });
});

Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/dashboard', [AdminPortalController::class, 'dashboard']);
    Route::get('/users', [AdminPortalController::class, 'users']);
    Route::patch('/users/{user}/verification', [AdminPortalController::class, 'updateUserVerification']);
    Route::patch('/users/{user}/suspension', [AdminPortalController::class, 'updateUserSuspension'])->middleware('throttle:15,1');
    Route::post('/users/{user}/force-logout', [AdminPortalController::class, 'forceLogoutUser']);
    Route::post('/users/{user}/wallet-adjustment', [AdminPortalController::class, 'adjustUserWallet'])->middleware('throttle:10,1');
    Route::get('/disputes', [AdminPortalController::class, 'disputes']);
    Route::patch('/disputes/{dispute}', [AdminPortalController::class, 'resolveDispute']);
    Route::get('/projects', [AdminPortalController::class, 'projects']);
    Route::patch('/projects/{project}/status', [AdminPortalController::class, 'updateProjectStatus']);
    Route::get('/mentoring-classes', [AdminPortalController::class, 'mentoringClasses']);
    Route::patch('/mentoring-classes/{mentoringClass}/status', [AdminPortalController::class, 'updateMentoringClassStatus']);
    Route::get('/rewards', [AdminPortalController::class, 'rewards']);
    Route::post('/rewards', [AdminPortalController::class, 'storeReward']);
    Route::patch('/rewards/{reward}', [AdminPortalController::class, 'updateReward']);
    Route::get('/transactions', [AdminPortalController::class, 'transactions']);
    Route::get('/audit-logs', [AdminPortalController::class, 'auditLogs']);
    Route::get('/export/{resource}', [AdminPortalController::class, 'exportCsv']);
    Route::get('/security/anomalies', [AdminPortalController::class, 'securityAnomalies']);
    Route::post('/security/confirm-password', [AdminPortalController::class, 'confirmPassword'])->middleware('throttle:10,1');
    Route::post('/announcements/broadcast', [AdminPortalController::class, 'broadcastAnnouncement']);
    Route::get('/subscriptions', [AdminPortalController::class, 'subscriptions']);
    Route::patch('/subscriptions/{role}/{id}/revoke', [AdminPortalController::class, 'revokeSubscription'])->middleware('throttle:15,1');
    Route::get('/top-ups', [AdminPortalController::class, 'topUps']);
    Route::get('/cash-outs/pending', [WalletController::class, 'pendingCashOuts']);
    Route::get('/password-reset-requests', [PasswordResetController::class, 'adminIndex']);
    Route::post('/password-reset-requests/{passwordResetRequest}/issue-code', [PasswordResetController::class, 'adminIssueCode'])->middleware('throttle:20,1');
    Route::post('/password-reset-requests/{passwordResetRequest}/reject', [PasswordResetController::class, 'adminReject'])->middleware('throttle:20,1');
});

Route::middleware(['auth:sanctum', 'not_suspended'])->prefix('wallet')->group(function () {
    Route::get('/summary', [WalletController::class, 'summary']);
    Route::get('/transactions', [WalletController::class, 'transactions']);
    Route::post('/top-up', [WalletController::class, 'topUp'])->middleware('throttle:10,1');
    Route::get('/recipients', [WalletController::class, 'recipients']);
    Route::post('/transfer', [WalletController::class, 'transfer'])->middleware('throttle:10,1');
    Route::get('/bank-accounts', [WalletController::class, 'bankAccounts']);
    Route::post('/bank-accounts', [WalletController::class, 'storeBankAccount']);
    Route::get('/rewards', [WalletController::class, 'rewards']);
    Route::post('/rewards/{reward}/redeem', [WalletController::class, 'redeemReward']);
    Route::post('/cash-out', [WalletController::class, 'requestCashOut'])
        ->middleware(['role:student|mentor', 'throttle:5,1']);
    Route::get('/cash-outs', [WalletController::class, 'cashOutHistory'])
        ->middleware('role:student|mentor');
    Route::patch('/cash-outs/{cashOutRequest}', [WalletController::class, 'resolveCashOut'])
        ->middleware('role:admin');
});

Route::middleware(['auth:sanctum', 'role:msme'])->prefix('msme')->group(function () {
    Route::get('/dashboard', [MsmeDashboardController::class, 'index']);
    Route::get('/profile', [MsmeProfileController::class, 'show']);
    Route::match(['put', 'post'], '/profile', [MsmeProfileController::class, 'update']);
    Route::delete('/account', [MsmeProfileController::class, 'destroyAccount']);
    Route::get('/projects', [MsmeProjectController::class, 'index']);
    Route::post('/projects', [MsmeProjectController::class, 'store']);
    Route::get('/projects/{project}', [MsmeProjectController::class, 'show']);
    Route::match(['put', 'patch'], '/projects/{project}', [MsmeProjectController::class, 'update']);
    Route::delete('/projects/{project}', [MsmeProjectController::class, 'destroy']);
    Route::get('/applicants', [MsmeApplicantController::class, 'index']);
    Route::get('/projects/{project}/applicants', [MsmeApplicantController::class, 'index']);
    Route::get('/applicants/{application}', [MsmeApplicantController::class, 'show']);
    Route::post('/applications/{application}/accept', [MsmeApplicantController::class, 'accept']);
    Route::post('/applications/{application}/reject-to-mentor', [MsmeApplicantController::class, 'rejectToMentor']);
    Route::get('/submissions', [MsmeSubmissionController::class, 'index']);
    Route::post('/milestones/{milestone}/revision', [MsmeSubmissionController::class, 'requestRevision']);
    Route::post('/milestones/{milestone}/approve', [MsmeSubmissionController::class, 'approve']);
    Route::get('/barters', [MsmeFinanceController::class, 'barters']);
    Route::post('/barters', [MsmeFinanceController::class, 'storeBarter']);
    Route::post('/top-up', [MsmeFinanceController::class, 'topUp']);
    Route::get('/transactions', [MsmeFinanceController::class, 'transactions']);
    Route::get('/subscription', [MsmeFinanceController::class, 'subscription']);
    Route::post('/subscription', [MsmeFinanceController::class, 'subscribe']);
});
