<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Api\AssignmentAttachmentController;
use App\Http\Controllers\Api\SubmissionReportController;
use App\Http\Controllers\Api\Student\AssignmentController;
use App\Http\Controllers\Api\Student\AssessmentController;
use App\Http\Controllers\Api\Student\AttemptController;
use App\Http\Controllers\Api\Student\GroupController;
use App\Http\Controllers\Api\Student\MasteryController as StudentMasteryController;
use App\Http\Controllers\Api\Student\ProfileController;
use App\Http\Controllers\Api\Student\RevisionPlanController;
use App\Http\Controllers\Api\Student\DailyPlanController as StudentDailyPlanController;
use App\Http\Controllers\Api\Instructor\InstructorDailyPlanController;
use App\Http\Controllers\Api\Student\SubmissionController;
use App\Http\Controllers\Api\Instructor\SessionController;
use App\Http\Controllers\Api\Instructor\MasteryController as InstructorMasteryController;
use App\Http\Controllers\Api\Instructor\GradeProposalController;
use App\Http\Controllers\Api\Instructor\GradingController;
use App\Http\Controllers\Api\Instructor\AssessmentReleaseController;
use App\Http\Controllers\Api\Instructor\SmartGroupController;
use App\Http\Controllers\Api\AcademicSmartGroupController;
use App\Http\Controllers\Api\AI\AiSmartGroupController;
use App\Http\Controllers\Api\Student\SmartGroupController as StudentSmartGroupController;
use App\Http\Controllers\Api\Student\SmartGroupPracticeExamController as StudentSmartGroupPracticeExamController;
use App\Http\Controllers\Api\AcademicStructureController;
use App\Http\Controllers\Api\AcademicGroupController;
use App\Http\Controllers\Api\AcademicModuleController;
use App\Http\Controllers\Api\AiQuestionGenerationController;
use App\Http\Controllers\Api\AllocateMarksController;
use App\Http\Controllers\Api\AssessmentAiGenerationController;
use App\Http\Controllers\Api\DirectQuestionGenerationController;
use App\Http\Controllers\Api\AssessmentAssemblyController;
use App\Http\Controllers\Api\AssessmentBlueprintController;
use App\Http\Controllers\Api\AssessmentCoverageController;
use App\Http\Controllers\Api\AssessmentManagementController;
use App\Http\Controllers\Api\Instructor\AssignmentManagementController;
use App\Http\Controllers\Api\LearningMaterialController;
use App\Http\Controllers\Api\QuestionController;
use App\Http\Controllers\Api\QuestionReviewController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SystemHealthController;
use App\Http\Controllers\Api\TopicController;
use App\Http\Controllers\Api\WorkPlacementController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PlatformSettingController;
use App\Http\Controllers\Api\ProfileController as AccountProfileController;
use App\Http\Controllers\Api\Student\PracticeQuestionController;
use App\Http\Controllers\Api\Admin\InstructorScopeController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Instructor\InstructorGroupSessionController;
use App\Http\Controllers\Api\Student\StudentLearningPathController;
use App\Http\Controllers\Api\PlaylistController;
use App\Http\Controllers\ChatController;
use App\Enums\RoleEnum;

use Illuminate\Support\Facades\Route;

$staffRoles = implode('|', [
    RoleEnum::INSTRUCTOR->value,
    RoleEnum::CONTENT_REVIEWER->value,
    RoleEnum::ACADEMIC_ADMINISTRATOR->value,
    RoleEnum::SYSTEM_ADMINISTRATOR->value,
]);

$academicStaffRoles = implode('|', [
    RoleEnum::INSTRUCTOR->value,
    RoleEnum::ACADEMIC_ADMINISTRATOR->value,
    RoleEnum::SYSTEM_ADMINISTRATOR->value,
]);

Route::post('/chat', [ChatController::class, 'store'])
    ->middleware('auth:sanctum')
    ->name('chat.store');
Route::get('/chat/history', [ChatController::class, 'history'])
    ->middleware('auth:sanctum')
    ->name('chat.history');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::patch('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::patch('notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::delete('notifications', [NotificationController::class, 'clear']);
    Route::get('notification-preferences', [NotificationController::class, 'preferences']);
    Route::put('notification-preferences', [NotificationController::class, 'updatePreferences']);
    Route::get('materials/{material}/download', [LearningMaterialController::class, 'download']);
    Route::get('assignment-attachments/{attachment}/download', [AssignmentAttachmentController::class, 'download'])->name('assignment-attachments.download');
    Route::get('submissions/{submission}/report/download', [SubmissionReportController::class, 'download'])->name('submissions.report.download');
});

Route::get('/sanctum/csrf-cookie', [\Laravel\Sanctum\Http\Controllers\CsrfCookieController::class, 'show'])->name('sanctum.csrf-cookie.api');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->name('register');
    Route::post('/login', [AuthController::class, 'login'])->name('login');
    Route::post('/refresh', [AuthController::class, 'refresh'])->name('refresh');
    Route::post('/mfa/verify', [AuthController::class, 'verifyMfa'])->name('mfa.verify');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->name('forgot-password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('reset-password');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::get('/permissions', [AuthController::class, 'permissions'])->name('permissions');
        Route::get('/profile', [AccountProfileController::class, 'show'])->name('profile.show');
        Route::patch('/profile', [AccountProfileController::class, 'update'])->name('profile.update');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    });
});

Route::middleware([
    'auth:sanctum',
    'role:'.RoleEnum::STUDENT->value,
])->prefix('student')->name('student.')->group(function () {
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('/groups', [GroupController::class, 'index'])->name('groups.index');
    Route::get('/groups/{group}', [GroupController::class, 'show'])->name('groups.show');
    Route::get('/groups/{group}/learning-path', [StudentLearningPathController::class, 'learningPath'])->name('groups.learning-path');
    Route::get('/groups/{group}/current-position', [StudentLearningPathController::class, 'currentPosition'])->name('groups.current-position');
    Route::get('/groups/{group}/sessions/{session}', [StudentLearningPathController::class, 'showSession'])->name('groups.sessions.show');
    Route::get('/groups/{group}/sessions/{session}/video', [StudentLearningPathController::class, 'video'])->name('groups.sessions.video');
    Route::post('/groups/{group}/sessions/{session}/progress', [StudentLearningPathController::class, 'updateProgress'])->name('groups.sessions.progress');
    Route::post('/groups/{group}/sessions/{session}/complete', [StudentLearningPathController::class, 'completeSession'])->name('groups.sessions.complete');
    Route::get('/smart-groups', [StudentSmartGroupController::class, 'index'])->name('smart-groups.index');
    Route::post('/smart-groups/{group}/sessions/{session}/complete', [StudentSmartGroupController::class, 'toggleSessionComplete'])->name('smart-groups.sessions.complete');

    // The practice papers an AI proposed for the student's Smart Groups. Held
    // apart from /practice/questions because these are authorised by group
    // membership, not by a question's standing in the shared bank.
    Route::get('/smart-group-practice-exams', [StudentSmartGroupPracticeExamController::class, 'index'])->name('smart-group-practice-exams.index');
    Route::get('/smart-group-practice-exams/{practiceExam}', [StudentSmartGroupPracticeExamController::class, 'show'])->name('smart-group-practice-exams.show');
    Route::get('/smart-group-practice-exams/{practiceExam}/questions/{question}/reveal', [StudentSmartGroupPracticeExamController::class, 'reveal'])->name('smart-group-practice-exams.reveal');

    Route::get('/mastery', [StudentMasteryController::class, 'index'])->name('mastery.index');
    Route::get('/mastery/{topic}', [StudentMasteryController::class, 'show'])->name('mastery.show');
    Route::get('/mastery/{topicId}/explanation', [StudentMasteryController::class, 'explanation'])->name('mastery.explanation');

    Route::get('/revision-plan', [RevisionPlanController::class, 'index'])->name('revision-plan.index');
    Route::post('/revision-plan/items', [RevisionPlanController::class, 'storeItem'])->name('revision-plan.items.store');
    Route::get('/revision-plan/{plan}', [RevisionPlanController::class, 'show'])->name('revision-plan.show');

    Route::get('/daily-plan', [StudentDailyPlanController::class, 'index'])->name('daily-plan.index');
    Route::post('/daily-plan/generate', [StudentDailyPlanController::class, 'generate'])->name('daily-plan.generate');
    Route::get('/daily-plan/availability', [StudentDailyPlanController::class, 'getAvailability'])->name('daily-plan.availability.get');
    Route::put('/daily-plan/availability', [StudentDailyPlanController::class, 'updateAvailability'])->name('daily-plan.availability.update');
    Route::patch('/daily-plan/items/{item}/done', [StudentDailyPlanController::class, 'done'])->name('daily-plan.items.done');
    Route::patch('/daily-plan/items/{item}/skip', [StudentDailyPlanController::class, 'skip'])->name('daily-plan.items.skip');
    Route::patch('/daily-plan/items/{item}/shift', [StudentDailyPlanController::class, 'shift'])->name('daily-plan.items.shift');
    Route::delete('/daily-plan/items/{item}', [StudentDailyPlanController::class, 'destroy'])->name('daily-plan.items.destroy');
    Route::get('/practice/questions', [PracticeQuestionController::class, 'index'])->name('practice.questions');
    // Integration-audit Step 5: the correct answer is only ever returned from
    // this per-question reveal route (called after the student has already
    // answered), never from the list above.
    Route::get('/practice/questions/{question}/reveal', [PracticeQuestionController::class, 'reveal'])->name('practice.questions.reveal');

    Route::get('/assignments', [AssignmentController::class, 'index'])->name('assignments.index');
    Route::get('/assignments/{assignment}', [AssignmentController::class, 'show'])->name('assignments.show');
    Route::post('/assignments/{assignment}/submit', [SubmissionController::class, 'store'])->name('assignments.submit');

    Route::get('/submissions/{submission}', [SubmissionController::class, 'show'])->name('submissions.show');

    Route::get('/assessments', [AssessmentController::class, 'index'])->name('assessments.index');
    Route::get('/assessments/{assessment}', [AssessmentController::class, 'show'])->name('assessments.show');
    Route::post('/assessments/{assessment}/attempts', [AttemptController::class, 'store'])->name('attempts.store');

    Route::get('/attempts', [AttemptController::class, 'index'])->name('attempts.index');
    Route::get('/results', [AttemptController::class, 'results'])->name('results.index');
    Route::get('/attempts/{attempt}', [AttemptController::class, 'show'])->name('attempts.show');
    Route::post('/attempts/{attempt}/answers', [AttemptController::class, 'answer'])->name('attempts.answer');
    Route::post('/attempts/{attempt}/submit', [AttemptController::class, 'submit'])->name('attempts.submit');
    Route::post('/attempts/{attempt}/violations', [AttemptController::class, 'violations'])->name('attempts.violations');
});

Route::middleware([
    'auth:sanctum',
    'role:'.$academicStaffRoles,
])
    ->prefix('instructor')
    ->group(function () {
        Route::get(
            'sessions/{session}',
            [SessionController::class, 'show']
        );

        Route::patch(
            'sessions/{session}',
            [SessionController::class, 'update']
        );

        Route::put(
            'sessions/{session}/topics',
            [SessionController::class, 'topics']
        );

        Route::post(
            'sessions/{session}/publish',
            [SessionController::class, 'publish']
        );

        Route::get(
            'mastery/weakness-map',
            [InstructorMasteryController::class, 'weaknessMap']
        );

        Route::get('grading-queue', [GradingController::class, 'queue']);
        Route::get('students/{student}/attempts', [GradingController::class, 'studentAttempts']);

        Route::get('grade-proposals', [GradeProposalController::class, 'index']);
        Route::get('grade-proposals/{proposal}', [GradeProposalController::class, 'show']);
        Route::post('grade-proposals/{proposal}/accept', [GradeProposalController::class, 'accept']);
        Route::post('grade-proposals/{proposal}/adjust', [GradeProposalController::class, 'adjust']);
        Route::post('grade-proposals/{proposal}/reject', [GradeProposalController::class, 'reject']);

        Route::post('attempt-answers/{answer}/grade', [GradingController::class, 'grade']);
        Route::post('attempt-answers/{answer}/correct', [GradingController::class, 'correct']);
        Route::post('attempt-answers/{answer}/request-ai-proposal', [GradingController::class, 'requestAiProposal']);

        Route::post('assessments/{assessment}/release-results', [AssessmentReleaseController::class, 'release']);
        Route::post('assessments/{assessment}/schedule-release', [AssessmentReleaseController::class, 'schedule']);

        Route::post('assignments', [AssignmentManagementController::class, 'store']);
        Route::get('assignments/{assignment}/submissions', [AssignmentManagementController::class, 'submissions']);
        Route::post('submissions/{submission}/grade', [AssignmentManagementController::class, 'grade']);

        Route::get('groups', [InstructorGroupSessionController::class, 'groups']);
        Route::get('groups/{group}/students', [InstructorGroupSessionController::class, 'students']);
        Route::get('groups/{group}/sessions', [InstructorGroupSessionController::class, 'index']);
        Route::post('groups/{group}/sessions/{session}/end', [InstructorGroupSessionController::class, 'endSession']);

        Route::get('smart-groups', [SmartGroupController::class, 'index']);
        Route::post('smart-groups', [SmartGroupController::class, 'store']);
        Route::get('smart-groups/students', [SmartGroupController::class, 'scopeStudents']);
        Route::post('smart-groups/preview', [SmartGroupController::class, 'preview']);
        Route::get('smart-groups/{group}', [SmartGroupController::class, 'show']);
        Route::patch('smart-groups/{group}', [SmartGroupController::class, 'update']);
        Route::delete('smart-groups/{group}', [SmartGroupController::class, 'destroy']);
        Route::post('smart-groups/{group}/members', [SmartGroupController::class, 'members']);
        Route::post('smart-groups/{group}/evaluate', [SmartGroupController::class, 'evaluate']);
        Route::post('smart-groups/generate-ai', [SmartGroupController::class, 'generateAi'])->name('smart-groups.generate-ai');
        Route::post('smart-groups/{group}/generate-practice-exam', [SmartGroupController::class, 'generatePracticeExam'])->name('smart-groups.generate-practice-exam');

        Route::post('daily-plan/items/{item}/pin', [InstructorDailyPlanController::class, 'pin']);
        Route::post('daily-plan/items/{item}/unpin', [InstructorDailyPlanController::class, 'unpin']);
    });

Route::middleware(['auth:sanctum', 'role:'.$academicStaffRoles])->group(function () {
    Route::get('academic/structure', [AcademicStructureController::class, 'index']);
    Route::get('instructor/scope', [AcademicStructureController::class, 'index']);
    Route::post('academic/structure', [AcademicStructureController::class, 'store']);
    Route::patch('academic/structure/{node}', [AcademicStructureController::class, 'update']);
    Route::delete('academic/structure/{node}', [AcademicStructureController::class, 'destroy']);
    Route::post('academic/structure/{node}/deletion-review', [AcademicStructureController::class, 'reviewDeletion']);

    Route::get('academic/diplomas', [AcademicGroupController::class, 'diplomas']);
    Route::get('academic/groups', [AcademicGroupController::class, 'index']);
    Route::post('academic/groups', [AcademicGroupController::class, 'store']);
    Route::patch('academic/groups/{group}', [AcademicGroupController::class, 'update']);
    Route::delete('academic/groups/{group}', [AcademicGroupController::class, 'destroy']);
    Route::get('academic/modules', [AcademicModuleController::class, 'index']);
    Route::post('academic/playlists/sync', [PlaylistController::class, 'sync']);

    Route::get('assessments', [AssessmentManagementController::class, 'index']);
    Route::get('assessments/manage', [AssessmentManagementController::class, 'index']);
    Route::post('assessments', [AssessmentManagementController::class, 'store']);
    Route::put('assessments/{assessment}', [AssessmentManagementController::class, 'update']);
    Route::post('assessments/{assessment}/submit-review', [AssessmentManagementController::class, 'submitForReview']);
    Route::post('assessments/{assessment}/review', [AssessmentManagementController::class, 'review']);
    Route::post('assessments/{assessment}/publish', [AssessmentManagementController::class, 'publish']);
    Route::get('assessments/{assessment}/blueprint', [AssessmentBlueprintController::class, 'show']);
    Route::put('assessments/{assessment}/blueprint', [AssessmentBlueprintController::class, 'update']);
    Route::get('assessments/{assessment}/coverage', [AssessmentCoverageController::class, 'show']);
    Route::get('assessments/{assessment}/forms', [AssessmentAssemblyController::class, 'index']);
    Route::post('assessments/{assessment}/assemble', [AssessmentAssemblyController::class, 'assemble']);
    Route::post('assessments/{assessment}/forms/assemble', [AssessmentAssemblyController::class, 'assemble']);
    Route::patch('assessments/{assessment}/forms/{form}/marks', [AssessmentAssemblyController::class, 'updateMarks']);
    Route::get('assessments/{assessment}/group-forms', [AssessmentAssemblyController::class, 'groupForms']);
    Route::put('assessments/{assessment}/group-forms', [AssessmentAssemblyController::class, 'updateGroupForms']);
    Route::post('assessments/{assessment}/generate-questions', [AiQuestionGenerationController::class, 'generate']);
    Route::post('assessments/{assessment}/ai-generation', [AssessmentAiGenerationController::class, 'start']);
    Route::get('assessments/{assessment}/ai-generation', [AssessmentAiGenerationController::class, 'show']);
    Route::post('assessments/{assessment}/ai-generation/cancel', [AssessmentAiGenerationController::class, 'cancel']);
    Route::get('bank/readiness', [AssessmentAssemblyController::class, 'readiness']);

    Route::get('work-placements', [WorkPlacementController::class, 'index']);
    Route::post('work-placements/nodes', [WorkPlacementController::class, 'createNode']);
    Route::post('work-placements/nodes/{node}/{kind}', [WorkPlacementController::class, 'attach']);
    Route::patch('work-placements/{placement}/status', [WorkPlacementController::class, 'updateStatus']);
    Route::post('work-placements/{placement}/submit-review', [WorkPlacementController::class, 'submitForReview']);
    Route::post('work-placements/{placement}/review', [WorkPlacementController::class, 'review']);
    Route::patch('work-placements/{placement}', [WorkPlacementController::class, 'update']);
    Route::delete('work-placements/{placement}', [WorkPlacementController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'role:'.RoleEnum::ACADEMIC_ADMINISTRATOR->value])
    ->prefix('academic/smart-groups')
    ->group(function () {
        Route::get('/', [AcademicSmartGroupController::class, 'index']);
        Route::patch('/{group}', [AcademicSmartGroupController::class, 'update']);
        Route::delete('/{group}', [AcademicSmartGroupController::class, 'destroy']);
        Route::post('/{group}/review', [AcademicSmartGroupController::class, 'review']);
    });

Route::middleware('auth:sanctum')->prefix('chatbot')->group(function () {
    Route::get('/telemetry', [\App\Http\Controllers\Api\Chatbot\ChatbotTelemetryController::class, 'index']);
    Route::post('/threads', [\App\Http\Controllers\Api\Chatbot\ChatbotThreadController::class, 'store']);
    Route::get('/threads', [\App\Http\Controllers\Api\Chatbot\ChatbotThreadController::class, 'index']);
    Route::get('/threads/{thread}', [\App\Http\Controllers\Api\Chatbot\ChatbotThreadController::class, 'show']);
    Route::post('/threads/{thread}/messages', [\App\Http\Controllers\Api\Chatbot\ChatbotController::class, 'store']);
    Route::get('/threads/{thread}/messages', [\App\Http\Controllers\Api\Chatbot\ChatbotController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'role:'.$staffRoles])->group(function () {
    Route::get('questions', [QuestionController::class, 'index']);
    Route::get('questions/ai-generation-quota', [DirectQuestionGenerationController::class, 'quota']);
    Route::post('questions/generate', [DirectQuestionGenerationController::class, 'generate']);
    Route::post('questions/generate-stream', [DirectQuestionGenerationController::class, 'stream']);
    Route::post('questions/allocate-marks', [AllocateMarksController::class, 'allocate']);
    Route::post('questions/bulk-retire', [QuestionController::class, 'bulkRetire']);
    Route::post('questions', [QuestionController::class, 'store']);
    Route::put('questions/{question}', [QuestionController::class, 'update']);
    Route::delete('questions/{question}', [QuestionController::class, 'destroy']);
    Route::post('questions/{question}/retire', [QuestionController::class, 'retire']);
    // Generation acceptance (draft -> in_review) — NOT governance approval.
    // See QuestionController::acceptGenerated()'s docblock.
    Route::post('questions/{question}/accept-generated', [QuestionController::class, 'acceptGenerated']);
    Route::post('questions/{question}/submit-review', [QuestionController::class, 'submitForReview']);
    Route::post('questions/{question}/review', [QuestionReviewController::class, 'decide']);
    Route::post('questions/{question}/reopen', [QuestionReviewController::class, 'reopen']);
    Route::get('question-reviews', [QuestionReviewController::class, 'index']);
    Route::post('question-reviews/bulk-decide', [QuestionReviewController::class, 'bulkDecide']);

    Route::get('topics', [TopicController::class, 'index']);
    Route::get('topics/{topic}/sessions', [TopicController::class, 'sessions']);
    Route::get('topics/taxonomy/{diploma}', [TopicController::class, 'taxonomy']);
    Route::post('topics', [TopicController::class, 'store']);
    Route::put('topics/reorder', [TopicController::class, 'reorder']);
    Route::patch('topics/reorder', [TopicController::class, 'reorder']);
    Route::patch('topics/{topic}', [TopicController::class, 'update']);
    Route::delete('topics/{topic}', [TopicController::class, 'destroy']);
    Route::post('topics/{topic}/retire', [TopicController::class, 'retire']);
    Route::post('topics/{topic}/reactivate', [TopicController::class, 'reactivate']);
    Route::post('topics/{topic}/activate', [TopicController::class, 'activate']);

    Route::get('materials', [LearningMaterialController::class, 'index']);
    Route::get('instructor/materials', [LearningMaterialController::class, 'index']);
    Route::post('materials', [LearningMaterialController::class, 'store']);
    Route::patch('materials/{material}', [LearningMaterialController::class, 'update']);
    Route::delete('materials/{material}', [LearningMaterialController::class, 'destroy']);
    Route::post('materials/bulk-delete', [LearningMaterialController::class, 'bulkDestroy']);
    Route::patch('materials/{material}/processing-status', [LearningMaterialController::class, 'updateProcessingStatus']);
    Route::post('materials/{material}/deletion-request', [LearningMaterialController::class, 'requestDeletion']);
    Route::post('materials/{material}/deletion-review', [LearningMaterialController::class, 'reviewDeletion']);
});

Route::middleware(['auth:sanctum', 'role:'.RoleEnum::SYSTEM_ADMINISTRATOR->value])->group(function () {
    Route::get('security/overview', [SecurityController::class, 'overview']);
    Route::get('security/audit', [SecurityController::class, 'audit']);
    Route::get('security/audit/export', [SecurityController::class, 'export']);
    Route::get('platform/settings', [PlatformSettingController::class, 'index']);
    Route::put('platform/settings', [PlatformSettingController::class, 'update']);
});

Route::middleware([
    'auth:sanctum',
    'role:'.RoleEnum::SYSTEM_ADMINISTRATOR->value,
])->group(function () {
    Route::get('system/health', [SystemHealthController::class, 'index']);
});

Route::middleware([
    'auth:sanctum',
    'role:'.implode('|', [
        RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        RoleEnum::SYSTEM_ADMINISTRATOR->value,
    ]),
])->group(function () {
    Route::get('academic/users', [AdminUserController::class, 'index'])->middleware('permission:users.view');
});

Route::middleware([
    'auth:sanctum',
    'role:'.implode('|', [
        RoleEnum::STUDENT->value,
        RoleEnum::INSTRUCTOR->value,
        RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        RoleEnum::SYSTEM_ADMINISTRATOR->value,
    ]),
])->get('student/practice-questions', [PracticeQuestionController::class, 'index']);

Route::middleware([
    'auth:sanctum',
    'role:'.implode('|', [
        RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        RoleEnum::SYSTEM_ADMINISTRATOR->value,
    ]),
])->prefix('admin')->group(function () {
    Route::get('users', [AdminUserController::class, 'index'])->middleware('permission:users.view');
    Route::post('users', [AdminUserController::class, 'store'])->middleware('permission:users.create');
    Route::post('users/import', [AdminUserController::class, 'import']);
    Route::put('users/{user}/role', [AdminUserController::class, 'updateRole'])->middleware('permission:users.update');
    Route::patch('users/{user}/status', [AdminUserController::class, 'updateStatus'])->middleware('permission:users.update');
    Route::patch('users/{user}/profile', [AdminUserController::class, 'updateProfile'])->middleware('permission:users.update');
    Route::delete('users/{user}', [AdminUserController::class, 'destroy'])->middleware('permission:users.delete');
    Route::get('scope-options', [AdminUserController::class, 'scopeOptions'])->middleware('permission:users.view');
    Route::put('users/{user}/academic-scope', [AdminUserController::class, 'updateAcademicScope'])->middleware('permission:users.update');

    // Which courses an instructor teaches. Read everywhere scope is enforced,
    // and until now written only by a seeder.
    Route::get('instructor-scopes', [InstructorScopeController::class, 'index'])->middleware('permission:users.view');
    Route::post('instructor-scopes', [InstructorScopeController::class, 'store'])->middleware('permission:users.update');
    Route::delete('instructor-scopes/{instructorScope}', [InstructorScopeController::class, 'destroy'])->middleware('permission:users.update');
});
