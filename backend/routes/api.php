<?php

use App\Http\Controllers\AcademicStaffController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CourseGroupController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\ExamExtensionController;
use App\Http\Controllers\ExamAccessController;
use App\Http\Controllers\ExamStudentObservationController;
use App\Http\Controllers\ExceptionalEntryController;
use App\Http\Controllers\ExamStudentExpulsionController;
use App\Http\Controllers\DuringExamController;
use App\Http\Controllers\StudentRosterController;
use App\Http\Controllers\TeacherCourseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AcademicUserController;
use App\Http\Controllers\CourseStudentController;
use App\Http\Controllers\ProcessedRosterController;
use App\Http\Controllers\StudentStatusController;
use App\Http\Controllers\StudentCourseGroupController;
use App\Http\Controllers\ExamInvitationController;
use App\Http\Controllers\SharedExamController;
use App\Http\Controllers\BlackListController;
use App\Http\Controllers\ExamReportController;
use App\Http\Controllers\DetailedExamReportController;
use App\Http\Controllers\ExamControlPointSessionController;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'message' => 'Exam Access Control API is running',
        'timestamp' => now()->toIso8601String()
    ]);
});

Route::post('/auth/login', [AuthController::class, 'login']);
// rehacer
Route::post('/student-roster/import', [StudentRosterController::class, 'import']);

Route::get('/student-roster/template', [StudentRosterController::class, 'template']);

Route::middleware('auth.jwt')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::put('/academic-users/me', [AcademicUserController::class, 'updatePersonalData']);
    Route::put('/academic-users/{userId}/roles', [AcademicUserController::class, 'updateUserRoles'])
        ->where('userId', '[0-9]+');
    Route::post('/academic-users', [AcademicUserController::class, 'store']);
    Route::get('/blacklist', [BlackListController::class, 'index']);
    Route::get('/blacklist/{userId}', [BlackListController::class, 'show'])
        ->where('userId', '[0-9]+');
    Route::get('/exam-reports/assigned-exams', [ExamController::class, 'assignedForReports']);
    Route::post('/exams/{examId}/reports', [ExamReportController::class, 'store'])
        ->where('examId', '[0-9]+');
    Route::get('/exams/{examId}/reports', [ExamReportController::class, 'index'])
        ->where('examId', '[0-9]+');
    Route::get('/exams/{examId}/reports/{reportId}/pdf', [ExamReportController::class, 'download'])
        ->where(['examId' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('/detailed-exam-reports/finished-exams', [DetailedExamReportController::class, 'finishedExams']);
    Route::get('/detailed-exam-reports/{examId}', [DetailedExamReportController::class, 'show'])
        ->where('examId', '[0-9]+');
    Route::post('/detailed-exam-reports/{examId}/generate', [DetailedExamReportController::class, 'generate'])
        ->where('examId', '[0-9]+');
    Route::get('/detailed-exam-reports/{examId}/{reportId}/pdf', [DetailedExamReportController::class, 'downloadPdf'])
        ->where(['examId' => '[0-9]+', 'reportId' => '[0-9]+']);
});

Route::get('/academic-staff', [AcademicStaffController::class, 'list']);

Route::middleware('auth.jwt')->group(function () {
    Route::get('/teachers/{teacherId}/courses', [TeacherCourseController::class, 'index'])
        ->where('teacherId', '[0-9]+');
    Route::get('/processed-rosters', [ProcessedRosterController::class, 'index']);
    Route::get('/processed-rosters/{courseGroupId}', [ProcessedRosterController::class, 'show'])
        ->where('courseGroupId', '[0-9]+');
    Route::get('/courses/{courseGroupId}/students', [CourseStudentController::class, 'index'])
        ->where('courseGroupId', '[0-9]+');
    Route::get('/rooms/available', [ExamController::class, 'availableRooms']);
    Route::get('/exams', [ExamController::class, 'all']);
    Route::post('/exams/{examId}/control-points/{roomId}/claim', [ExamControlPointSessionController::class, 'claim'])
        ->where(['examId' => '[0-9]+', 'roomId' => '[0-9]+']);
    Route::post('/exams/{examId}/control-points/{roomId}/release', [ExamControlPointSessionController::class, 'release'])
        ->where(['examId' => '[0-9]+', 'roomId' => '[0-9]+']);
    Route::get('/exams/{examId}/control-point-timer', [ExamExtensionController::class, 'timer'])
        ->where('examId', '[0-9]+');
    Route::post('/exams/{examId}/extend', [ExamExtensionController::class, 'extend'])
        ->where('examId', '[0-9]+');
    Route::post('/exam-access/check', [ExamAccessController::class, 'check']);
    Route::post('/exam-access/observations', [ExamStudentObservationController::class, 'store']);
    Route::post('/exam-access/exceptional-entry', [ExceptionalEntryController::class, 'store']);
    Route::post('/exam-access/expulsion', [ExamStudentExpulsionController::class, 'store']);
    Route::post('/exam-access/during-exam/check', [DuringExamController::class, 'check']);
    Route::get('/course-groups', [CourseGroupController::class, 'index']);
    Route::get('/courses/{courseGroupId}/exams', [ExamController::class, 'index'])
        ->where('courseGroupId', '[0-9]+');
    Route::post('/courses/{courseGroupId}/exams', [ExamController::class, 'store'])
        ->where('courseGroupId', '[0-9]+');
    Route::put('/courses/{courseGroupId}/students/{userId}/status', [StudentStatusController::class, 'update'])
        ->where('courseGroupId', '[0-9]+')
        ->where('userId', '[0-9]+');
    Route::get('/courses/{courseGroupId}/check-enrollment', [StudentCourseGroupController::class, 'checkEnrollment'])
        ->where('courseGroupId', '[0-9]+');

    // Exam invitations and shared exams
    Route::post('/exams/{exam}/invitations', [ExamInvitationController::class, 'store'])
        ->where('exam', '[0-9]+');
    Route::get('/shared-exams', [SharedExamController::class, 'index']);
    Route::get('/shared-exams/{sharedExamId}/available-rooms', [SharedExamController::class, 'availableRooms'])
        ->where('sharedExamId', '[0-9]+');
    Route::put('/shared-exams/{sharedExamId}/allocation', [SharedExamController::class, 'updateAllocation'])
        ->where('sharedExamId', '[0-9]+');
    Route::get('/shared-exams/invitations', [SharedExamController::class, 'invitations']);
    Route::get('/shared-exams/invitations/{invitationId}/available-rooms', [SharedExamController::class, 'availableRooms'])
        ->where('invitationId', '[0-9]+');
    Route::post('/shared-exams/invitations/{invitationId}/accept', [SharedExamController::class, 'accept'])
        ->where('invitationId', '[0-9]+');
});

/**
 * Catalog/Lookup tables endpoints for select inputs
 */
Route::prefix('catalog')->group(function () {
    Route::get('/roles', [CatalogController::class, 'roles']);
    Route::get('/exam-student-statuses', [CatalogController::class, 'examStudentStatuses']);
    Route::get('/enrollment-statuses', [CatalogController::class, 'enrollmentStatuses']);
    Route::get('/exam-types', [CatalogController::class, 'examTypes']);
    Route::get('/rooms', [CatalogController::class, 'rooms']);
    Route::get('/courses', [CatalogController::class, 'courses']);
    Route::get('/course-groups', [CatalogController::class, 'courseGroups']);
    Route::get('/functions', [CatalogController::class, 'functions']);
    Route::get('/emails', [CatalogController::class, 'emails']);
    Route::get('/user-roles', [CatalogController::class, 'userRoles']);
});
