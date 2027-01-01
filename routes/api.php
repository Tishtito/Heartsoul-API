<?php

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\CampusController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\LearnerController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\RegisterController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SchoolClassController;
use App\Http\Controllers\Api\SchoolController;
use App\Http\Controllers\Api\TeacherController;
use App\Http\Controllers\Api\TeamMemberController;
use App\Http\Controllers\Api\WebsiteController;
use App\Models\SiteContent;
use Illuminate\Support\Facades\Route;

/*
| All routes here are prefixed with /api.
| Admin app (Super Admin, Admin) and teacher portal sign in with a bearer token.
*/

// Public
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:5,1');
Route::get('website', [WebsiteController::class, 'show'])->middleware('throttle:60,1');

// Accounts on a temporary password can only use auth/me, auth/logout and auth/change-password.
Route::middleware(['auth:sanctum', 'password.changed'])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);

    Route::get('lookups', [LookupController::class, 'index']);

    // Registers: opened by the class teacher or an Admin of the school (checked in the controller).
    Route::get('classes/{class}/register', [RegisterController::class, 'show']);
    Route::get('reports/classes/{class}', [ReportController::class, 'classReport']);

    // Class teachers
    Route::middleware('role:teacher')->group(function () {
        Route::get('my/classes', [RegisterController::class, 'myClasses']);
        Route::put('classes/{class}/register', [RegisterController::class, 'save']);
        Route::post('classes/{class}/register/sign', [RegisterController::class, 'sign']);
    });

    // Super Admin and Admin (Admins only reach the schools or campuses assigned to them)
    Route::middleware('role:super_admin,admin')->group(function () {
        Route::get('schools', [SchoolController::class, 'index']);
        Route::post('schools', [SchoolController::class, 'store']);
        Route::get('schools/{school}', [SchoolController::class, 'show']);
        Route::put('schools/{school}', [SchoolController::class, 'update']);
        Route::post('schools/{school}/logo', [SchoolController::class, 'uploadLogo']);
        Route::patch('schools/{school}/active', [SchoolController::class, 'setActive']);
        Route::get('schools/{school}/today', [SchoolController::class, 'today']);

        Route::get('schools/{school}/campuses', [CampusController::class, 'index']);
        Route::post('schools/{school}/campuses', [CampusController::class, 'store']);
        Route::put('campuses/{campus}', [CampusController::class, 'update']);
        Route::delete('campuses/{campus}', [CampusController::class, 'destroy']);

        Route::get('schools/{school}/classes', [SchoolClassController::class, 'index']);
        Route::post('schools/{school}/classes', [SchoolClassController::class, 'store']);
        Route::put('classes/{class}', [SchoolClassController::class, 'update']);
        Route::post('classes/{class}/promote', [SchoolClassController::class, 'promote']);

        Route::get('schools/{school}/teachers', [TeacherController::class, 'index']);
        Route::post('schools/{school}/teachers', [TeacherController::class, 'store']);
        Route::put('teachers/{teacher}', [TeacherController::class, 'update']);
        Route::post('teachers/{teacher}/reset-password', [TeacherController::class, 'resetPassword']);

        Route::get('schools/{school}/learners', [LearnerController::class, 'index']);
        Route::post('schools/{school}/learners', [LearnerController::class, 'store']);
        Route::get('learners/{learner}', [LearnerController::class, 'show']);
        Route::put('learners/{learner}', [LearnerController::class, 'update']);
        Route::post('learners/{learner}/transfer', [LearnerController::class, 'transfer']);
        Route::post('learners/{learner}/left', [LearnerController::class, 'markLeft']);

        Route::get('imports/templates/{type}', [ImportController::class, 'template'])->whereIn('type', ['learners', 'teachers']);
        Route::get('schools/{school}/imports', [ImportController::class, 'history']);
        Route::post('schools/{school}/imports/{type}', [ImportController::class, 'store'])->whereIn('type', ['learners', 'teachers']);

        Route::post('registers/{register}/unlock', [RegisterController::class, 'unlock']);

        Route::get('reports/schools/{school}', [ReportController::class, 'schoolReport']);
        Route::get('reports/schools/{school}/frequent-absence', [ReportController::class, 'frequentAbsence']);
        Route::get('reports/learners/{learner}', [ReportController::class, 'learnerReport']);

        Route::post('grades', [LookupController::class, 'storeGrade']);
        Route::get('calendar', [CalendarController::class, 'index']);
        Route::post('holidays', [CalendarController::class, 'storeHoliday']);
        Route::delete('holidays/{holiday}', [CalendarController::class, 'destroyHoliday']);
    });

    // Super Admin only
    Route::middleware('role:super_admin')->group(function () {
        Route::get('admins', [AdminUserController::class, 'index']);
        Route::post('admins', [AdminUserController::class, 'store']);
        Route::put('admins/{user}', [AdminUserController::class, 'update']);
        Route::post('admins/{user}/reset-password', [AdminUserController::class, 'resetPassword']);

        Route::post('curricula', [LookupController::class, 'storeCurriculum']);
        Route::post('levels', [LookupController::class, 'storeLevel']);

        Route::post('academic-years', [CalendarController::class, 'storeYear']);
        Route::put('academic-years/{year}', [CalendarController::class, 'updateYear']);
        Route::post('academic-years/{year}/terms', [CalendarController::class, 'storeTerm']);
        Route::put('terms/{term}', [CalendarController::class, 'updateTerm']);
        Route::delete('terms/{term}', [CalendarController::class, 'destroyTerm']);

        Route::get('audit-logs', [AuditLogController::class, 'index']);

        // Company website content (contract: frontend/docs/website-api.md)
        Route::get('website/slides', [WebsiteController::class, 'slides']);
        Route::post('website/slides', [WebsiteController::class, 'storeSlide']);
        Route::post('website/slides/order', [WebsiteController::class, 'orderSlides']);
        Route::put('website/slides/{slide}', [WebsiteController::class, 'updateSlide']);
        Route::delete('website/slides/{slide}', [WebsiteController::class, 'destroySlide']);
        Route::get('website/team-members', [TeamMemberController::class, 'index']);
        Route::post('website/team-members', [TeamMemberController::class, 'store']);
        Route::post('website/team-members/order', [TeamMemberController::class, 'order']);
        Route::put('website/team-members/{member}', [TeamMemberController::class, 'update']);
        Route::delete('website/team-members/{member}', [TeamMemberController::class, 'destroy']);
        Route::post('website/team-members/{member}/photo', [TeamMemberController::class, 'storePhoto']);
        Route::delete('website/team-members/{member}/photo', [TeamMemberController::class, 'destroyPhoto']);
        Route::put('website/{key}', [WebsiteController::class, 'update'])->whereIn('key', SiteContent::KEYS);
    });
});
