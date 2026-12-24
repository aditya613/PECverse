<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\TimetableController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\NoteController;
use App\Http\Controllers\Api\DataController;
use App\Http\Controllers\Api\LostAndFoundController;

// Public Routes
Route::post('/auth/google', [AuthController::class, 'googleLogin']);
Route::post('/auth/guest', [AuthController::class, 'guestLogin'])->middleware('throttle:reviewer-login');
Route::post('/log-error', function (\Illuminate\Http\Request $request) {
    \Illuminate\Support\Facades\Log::error('Mobile App Crash:', $request->all());
    return response()->json(['message' => 'Error logged']);
});
Route::get('/app-version', function () {
    return response()->json([
        'min_ios' => env('MIN_APP_VERSION_IOS', '1.0.0'),
        'min_android' => env('MIN_APP_VERSION_ANDROID', '1.0.0'),
        'reviewer_login' => \App\Services\ReviewerAccess::enabled(),
    ]);
});
Route::get('/datesheet', [\App\Http\Controllers\Api\DatesheetController::class, 'index']);

// Analytics & Telemetry (Public batch ingestion with throttling)
Route::post('/analytics/events', [\App\Http\Controllers\Api\AnalyticsController::class, 'storeBatch'])->middleware('throttle:120,1');
Route::get('/analytics/summary', [\App\Http\Controllers\Api\AnalyticsController::class, 'summary']);

// Fresher Portal Routes (No Auth Required, uses device_id)
Route::middleware(['throttle:10,1', \App\Http\Middleware\FresherAuthMiddleware::class])->group(function () {
    Route::post('/wall', [\App\Http\Controllers\Api\WallController::class, 'store']);
    Route::delete('/wall/{id}', [\App\Http\Controllers\Api\WallController::class, 'destroy']);
    Route::post('/wall/{id}/like', [\App\Http\Controllers\Api\WallController::class, 'toggleLike']);
    Route::post('/wall/{id}/comments', [\App\Http\Controllers\Api\WallController::class, 'storeComment']);
    Route::delete('/wall/comments/{id}', [\App\Http\Controllers\Api\WallController::class, 'destroyComment']);
    Route::post('/wall/{id}/report', [\App\Http\Controllers\Api\WallController::class, 'reportPost']);
    Route::post('/wall/{id}/block', [\App\Http\Controllers\Api\WallController::class, 'blockUser']);
    
    Route::post('/senior-advice/questions', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'askQuestion']);
    Route::delete('/senior-advice/questions/{id}', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'deleteQuestion']);
});

// Fresher registration shouldn't require auth token
Route::post('/freshers/register', [\App\Http\Controllers\Api\FresherController::class, 'register'])->middleware('throttle:10,1');
Route::get('/freshers/profile/{device_id}', [\App\Http\Controllers\Api\FresherController::class, 'profile']);
Route::get('/freshers/stats', [\App\Http\Controllers\Api\FresherController::class, 'stats']);
Route::post('/freshers/push-token', [\App\Http\Controllers\Api\FresherController::class, 'updatePushToken'])->middleware('throttle:10,1', \App\Http\Middleware\FresherAuthMiddleware::class);
Route::get('/wall', [\App\Http\Controllers\Api\WallController::class, 'index']);
Route::get('/wall/{id}/comments', [\App\Http\Controllers\Api\WallController::class, 'getComments']);

// Clubs / Squads & Communities (Works for both freshers and logged-in students)
Route::get('/clubs', [\App\Http\Controllers\Api\ClubController::class, 'index']);
Route::post('/clubs/{id}/toggle-join', [\App\Http\Controllers\Api\ClubController::class, 'toggleJoin'])->middleware('throttle:10,1');

// Senior Advice & Survival Guides
Route::get('/senior-advice', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'index']);
Route::post('/senior-advice/{id}/like', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'like'])->middleware('throttle:10,1');
Route::get('/senior-advice/questions', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'getQuestions']);

// Venue Occupancy & Vacant Classrooms
Route::get('/venues/occupancy', [\App\Http\Controllers\Api\VenueOccupancyController::class, 'index']);
Route::get('/venues/matrix', [\App\Http\Controllers\Api\VenueOccupancyController::class, 'matrix']);

Route::middleware(['auth:sanctum', \App\Http\Middleware\ConfineReviewer::class])->group(function () {
    // Senior Advice (Answering questions)
    Route::get('/senior-advice/questions/pending', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'getPendingQuestions']);
    Route::post('/senior-advice/questions/{id}/answer', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'answerQuestion']);
    Route::delete('/senior-advice/{id}', [\App\Http\Controllers\Api\SeniorAdviceController::class, 'deleteAdvice']);
    
    // Auth / Profile
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/user/profile', [AuthController::class, 'profile']);
    Route::put('/user/class', [AuthController::class, 'updateClass']);
    Route::post('/user/push-token', [AuthController::class, 'updatePushToken']);
    
    // Master Data & Class Roster
    Route::get('/branches', [DataController::class, 'getBranches']);
    Route::get('/classes', [DataController::class, 'getClasses']);
    Route::get('/class/members', [\App\Http\Controllers\Api\ClassMemberController::class, 'index']);

    // Timetables
    Route::get('/timetables', [TimetableController::class, 'index']);
    Route::post('/timetables', [TimetableController::class, 'store']);
    Route::put('/timetables/{timetable}', [TimetableController::class, 'update']);
    Route::delete('/timetables/{timetable}', [TimetableController::class, 'destroy']);
    Route::post('/timetables/exceptions', [TimetableController::class, 'storeException']);
    Route::post('/timetables/holiday', [TimetableController::class, 'declareHoliday']);
    Route::delete('/timetables/holiday/{id}', [TimetableController::class, 'destroyHoliday']);

    // Announcements
    Route::apiResource('announcements', AnnouncementController::class)->only(['index', 'store', 'destroy']);

    // Attendance Tracker API
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::post('/attendance', [AttendanceController::class, 'store']);
    Route::patch('/attendance/{id}', [AttendanceController::class, 'update']);
    Route::post('/attendance/{id}/reset', [AttendanceController::class, 'resetStats']);
    Route::patch('/attendance/{id}/log', [AttendanceController::class, 'updateLog']);
    Route::delete('/attendance/log/{logId}', [AttendanceController::class, 'destroyLog']);
    Route::delete('/attendance/{id}', [AttendanceController::class, 'destroy']);

    // Notes
    Route::get('/notes', [NoteController::class, 'index']);
    Route::post('/notes', [NoteController::class, 'store']);
    Route::post('/notes/{note}/download', [NoteController::class, 'incrementDownloads']);
    Route::delete('/notes/{note}', [NoteController::class, 'destroy']);
    // Mess Routes
    Route::get('/mess', [App\Http\Controllers\MessController::class, 'index']);
    Route::get('/mess/menu', [App\Http\Controllers\MessController::class, 'menu']);

    // Lost and Found Routes
    Route::get('/lost-and-found', [LostAndFoundController::class, 'index']);
    Route::post('/lost-and-found', [LostAndFoundController::class, 'store']);
    Route::get('/lost-and-found/{id}', [LostAndFoundController::class, 'show']);
    Route::put('/lost-and-found/{id}/resolve', [LostAndFoundController::class, 'resolve']);
    Route::delete('/lost-and-found/{id}', [LostAndFoundController::class, 'destroy']);
    Route::get('/lost-and-found/{id}/comments', [LostAndFoundController::class, 'getComments']);
    Route::post('/lost-and-found/{id}/comments', [LostAndFoundController::class, 'storeComment']);
    Route::delete('/lost-and-found/comments/{id}', [LostAndFoundController::class, 'destroyComment']);
    Route::post('/lost-and-found/{id}/report', [LostAndFoundController::class, 'reportItem']);

    // Campus Marketplace (Buy & Sell)
    Route::get('/marketplace', [\App\Http\Controllers\Api\MarketplaceController::class, 'index']);
    Route::post('/marketplace', [\App\Http\Controllers\Api\MarketplaceController::class, 'store']);
    Route::get('/marketplace/my-listings', [\App\Http\Controllers\Api\MarketplaceController::class, 'myListings']);
    Route::get('/marketplace/{id}', [\App\Http\Controllers\Api\MarketplaceController::class, 'show']);
    Route::patch('/marketplace/{id}/status', [\App\Http\Controllers\Api\MarketplaceController::class, 'updateStatus']);
    Route::delete('/marketplace/{id}', [\App\Http\Controllers\Api\MarketplaceController::class, 'destroy']);
    Route::post('/marketplace/{id}/report', [\App\Http\Controllers\Api\MarketplaceController::class, 'reportItem']);

    // Feedback
    Route::post('/feedback', [\App\Http\Controllers\FeedbackController::class, 'store']);
});
