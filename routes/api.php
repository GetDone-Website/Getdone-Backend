<?php

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseScheduleController;
use App\Http\Controllers\Api\GoogleController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    try { DB::select('SELECT 1'); }
    catch (\Throwable $e) { return response()->json(['success' => false, 'message' => 'Database belum terhubung.'], 503); }
    return response()->json(['success' => true, 'message' => 'Laravel dan PostgreSQL terhubung.', 'data' => ['status' => 'ok']]);
});

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1');
    Route::get('/google/redirect', [GoogleController::class, 'authRedirect'])->middleware('throttle:20,1');
});

// Tujuan pengalihan OAuth Google: publik (identitas pengguna dibawa oleh `state` terenkripsi).
Route::get('/google/callback', [GoogleController::class, 'callback'])->middleware('throttle:30,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/users/me', [UserController::class, 'me']);
    Route::put('/users/profile', [UserController::class, 'updateProfile']);
    Route::put('/users/email', [UserController::class, 'updateEmail']);
    Route::post('/users/avatar', [UserController::class, 'uploadAvatar']);
    Route::post('/users/onboarding', [UserController::class, 'onboarding']);
    Route::apiResource('/courses', CourseController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::post('/courses/{course}/contract', [CourseController::class, 'uploadContract']);
    Route::get('/courses/{course}/contract', [CourseController::class, 'downloadContract']);
    Route::delete('/courses/{course}/contract', [CourseController::class, 'deleteContract']);
    Route::get('/schedules/week', [CourseScheduleController::class, 'week']);
    Route::apiResource('/schedules', CourseScheduleController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::get('/tasks/completed', [TaskController::class, 'completed']);
    Route::get('/tasks/trashed', [TaskController::class, 'trashed']);
    Route::post('/tasks/bulk-delete', [TaskController::class, 'bulkDestroy']);
    Route::post('/tasks/{task}/restore', [TaskController::class, 'restore']);
    Route::delete('/tasks/{task}/force', [TaskController::class, 'forceDestroy']);
    Route::apiResource('/tasks', TaskController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::get('/dashboard/summary', [AnalyticsController::class, 'dashboard']);
    Route::get('/analytics', [AnalyticsController::class, 'index']);
    Route::post('/analytics/focus-sessions', [AnalyticsController::class, 'storeFocus']);
    Route::get('/google/status', [GoogleController::class, 'status']);
    Route::post('/google/auth-url', [GoogleController::class, 'authUrl'])->middleware('throttle:20,1');
    Route::put('/google/course-schedule-sync', [GoogleController::class, 'updateCourseScheduleSync']);
    Route::post('/google/course-schedules/sync', [GoogleController::class, 'syncCourseSchedules'])->middleware('throttle:30,1');
    Route::post('/google/sync', [GoogleController::class, 'syncNow'])->middleware('throttle:30,1');
    Route::get('/google/events', [GoogleController::class, 'events'])->middleware('throttle:30,1');
    Route::post('/google/import', [GoogleController::class, 'import'])->middleware('throttle:20,1');
    Route::delete('/google/connection', [GoogleController::class, 'disconnect']);
});
