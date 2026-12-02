<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\ContractorController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\BarangayController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\InspectionController;
use App\Http\Controllers\Api\LandfillDeliveryController;
use App\Http\Controllers\Api\TruckController;
use App\Http\Controllers\Api\TruckLocationController;
use App\Http\Controllers\Api\CollectionRouteController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\ClenroPileupReportController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ViolationController;
use App\Http\Controllers\Api\CollectionLogController;
use App\Http\Controllers\Api\DispatchDecisionController;
use App\Http\Controllers\Api\OverviewController;

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\SuperAdminMiddleware;


/*
|--------------------------------------------------------------------------
| PUBLIC AUTHENTICATION & HEALTH
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:15,1');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'app' => config('app.name'),
        'timestamp' => now()->toIso8601String(),
    ]);
});


/*
|--------------------------------------------------------------------------
| PUBLIC READ-ONLY CIVIC ENDPOINTS (Schedules, Barangays, Sanitized Vendors)
|--------------------------------------------------------------------------
*/

Route::get('/barangays', [BarangayController::class, 'index']);
Route::get('/public/barangays/1-to-40', [CollectionLogController::class, 'barangays1to40']);

Route::get('/schedules', [ScheduleController::class, 'index']);
Route::get('/schedules/next', [ScheduleController::class, 'next']);
Route::get('/schedules/{id}', [ScheduleController::class, 'show']);

// Sanitized Resident Public Vendor Information & QR Lookup (read-only)
Route::get('/resident/vendors', [VendorController::class, 'residentIndex']);
Route::post('/resident/vendors/scan-qr', [VendorController::class, 'residentScanQr'])->middleware('throttle:30,1');
Route::get('/resident/vendors/{idOrCode}', [VendorController::class, 'residentShow']);


/*
|--------------------------------------------------------------------------
| STRICT SUPER ADMIN ROUTES (CLENRO Central Exclusive)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', SuperAdminMiddleware::class])->group(function () {
    // Employees
    Route::get('/employees', [EmployeeController::class, 'index']);
    Route::post('/employees', [EmployeeController::class, 'store']);
    Route::get('/employees/{id}', [EmployeeController::class, 'show']);
    Route::put('/employees/{id}', [EmployeeController::class, 'update']);
    Route::patch('/employees/{id}/archive', [EmployeeController::class, 'toggleArchive']);
    Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);

    // Contractors (Mutations Super Admin exclusive; read-only list in AdminMiddleware)
    Route::post('/contractors', [ContractorController::class, 'store']);
    Route::get('/contractors/{id}', [ContractorController::class, 'show']);
    Route::put('/contractors/{id}', [ContractorController::class, 'update']);
    Route::delete('/contractors/{id}', [ContractorController::class, 'destroy']);

    // System Audit Activity Logs (Super Admin only)
    Route::get('/activity-logs', [ActivityLogController::class, 'index']);

    // Permanent User Account Deletion (Super Admin only)
    Route::delete('/users/bulk', [UserController::class, 'bulkDestroy']);
    Route::post('/users/bulk-delete', [UserController::class, 'bulkDestroy']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);

    // Report Resolution & Deletion (CLENRO Super Admin exclusive)
    Route::put('/reports/{id}/status', [ReportController::class, 'updateStatus']);
    Route::delete('/reports/{id}', [ReportController::class, 'destroy']);

    // Vendor Signed QR Regeneration (Super Admin exclusive)
    Route::post('/vendors/{id}/regenerate-qr', [VendorController::class, 'regenerateQr']);

    // Barangay Permanent Deletion (Super Admin exclusive)
    Route::delete('/barangays/{id}', [BarangayController::class, 'destroy']);
});


/*
|--------------------------------------------------------------------------
| ADMINISTRATIVE ROUTES (Super Admin + Barangay Admin)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', AdminMiddleware::class])->group(function () {
    // User Management (Super Admin hierarchy enforced in UserController)
    Route::patch('/users/bulk-archive', [UserController::class, 'bulkArchive']);
    Route::post('/users/bulk-archive', [UserController::class, 'bulkArchive']);
    Route::patch('/users/bulk-restore', [UserController::class, 'bulkRestore']);
    Route::post('/users/bulk-restore', [UserController::class, 'bulkRestore']);
    Route::patch('/users/bulk-role', [UserController::class, 'bulkUpdateRole']);
    Route::post('/users/bulk-role', [UserController::class, 'bulkUpdateRole']);
    Route::patch('/users/{id}/archive', [UserController::class, 'archive']);
    Route::post('/users/{id}/archive', [UserController::class, 'archive']);
    Route::patch('/users/{id}/restore', [UserController::class, 'restore']);
    Route::post('/users/{id}/restore', [UserController::class, 'restore']);
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::put('/users/{id}/roles', [UserController::class, 'updateRoles']);
    Route::get('/roles', [RoleController::class, 'index']);

    // Barangay Administration (Add / Edit / Activate-Deactivate)
    Route::post('/barangays', [BarangayController::class, 'store']);
    Route::put('/barangays/{id}', [BarangayController::class, 'update']);
    Route::patch('/barangays/{id}/toggle-active', [BarangayController::class, 'toggleActive']);
    Route::post('/barangays/{id}/toggle-active', [BarangayController::class, 'toggleActive']);

    // Vendor Administration
    Route::post('/vendors', [VendorController::class, 'store']);
    Route::put('/vendors/{id}', [VendorController::class, 'update']);
    Route::put('/vendors/{id}/status', [VendorController::class, 'updateStatus']);
    Route::delete('/vendors/{id}', [VendorController::class, 'destroy']);

    // Attendance Administration
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::patch('/attendance/bulk-archive', [AttendanceController::class, 'bulkArchive']);
    Route::post('/attendance/bulk-archive', [AttendanceController::class, 'bulkArchive']);
    Route::patch('/attendance/bulk-restore', [AttendanceController::class, 'bulkRestore']);
    Route::post('/attendance/bulk-restore', [AttendanceController::class, 'bulkRestore']);
    Route::patch('/attendance/{id}/archive', [AttendanceController::class, 'archive']);
    Route::post('/attendance/{id}/archive', [AttendanceController::class, 'archive']);
    Route::patch('/attendance/{id}/restore', [AttendanceController::class, 'restore']);
    Route::post('/attendance/{id}/restore', [AttendanceController::class, 'restore']);
    Route::post('/attendance', [AttendanceController::class, 'store']);
    Route::get('/attendance/{id}', [AttendanceController::class, 'show']);
    Route::put('/attendance/{id}', [AttendanceController::class, 'update']);
    Route::put('/attendance/{id}/status', [AttendanceController::class, 'updateStatus']);
    Route::delete('/attendance/{id}', [AttendanceController::class, 'destroy']);

    // Schedule Administration
    Route::post('/schedules', [ScheduleController::class, 'store']);
    Route::put('/schedules/{id}', [ScheduleController::class, 'update']);
    Route::post('/schedules/{id}/complete', [ScheduleController::class, 'complete']);
    Route::delete('/schedules/{id}', [ScheduleController::class, 'destroy']);

    // Inspection Approvals & Deletions
    Route::post('/inspections/{id}/accept-change', [InspectionController::class, 'acceptChange']);
    Route::post('/inspections/{id}/reject-change', [InspectionController::class, 'rejectChange']);
    Route::put('/inspections/{id}/decision', [InspectionController::class, 'decision']);
    Route::delete('/inspections/{id}', [InspectionController::class, 'destroy']);

    // Fleet Administration
    Route::get('/contractors', [ContractorController::class, 'index']);
    Route::get('/trucks/weights', [TruckController::class, 'listWeights']);
    Route::post('/trucks', [TruckController::class, 'store']);
    Route::put('/trucks/{id}', [TruckController::class, 'update']);
    Route::put('/trucks/{id}/status', [TruckController::class, 'updateStatus']);
    Route::post('/trucks/weights', [TruckController::class, 'storeWeight']);
    Route::post('/trucks/{id}/weights', [TruckController::class, 'storeWeight']);
    Route::put('/trucks/weights/{logId}', [TruckController::class, 'updateWeight']);
    Route::delete('/trucks/weights/{logId}', [TruckController::class, 'destroyWeight']);
    Route::post('/trucks/{id}/complete-collection', [TruckController::class, 'completeDriverCollection']);
    Route::delete('/trucks/{id}', [TruckController::class, 'destroy']);

    // Collection Route Administration & Dispatch Decision Support
    Route::get('/dispatch/recommendations', [DispatchDecisionController::class, 'recommendations']);
    Route::get('/collection-routes/options', [CollectionRouteController::class, 'options']);
    Route::post('/collection-routes', [CollectionRouteController::class, 'store']);
    Route::put('/collection-routes/{id}', [CollectionRouteController::class, 'update']);
    Route::post('/collection-routes/{id}/reschedule', [CollectionRouteController::class, 'reschedule']);
    Route::post('/collection-routes/{id}/reassign-driver', [CollectionRouteController::class, 'reassignDriver']);
    Route::post('/collection-routes/{id}/dispatch-next-cycle', [CollectionRouteController::class, 'dispatchNextCycle']);
    Route::delete('/collection-routes/{id}', [CollectionRouteController::class, 'destroy']);
    Route::get('/admin/collection-logs', [CollectionLogController::class, 'index']);
    Route::put('/admin/collection-logs/{id}/verify', [CollectionLogController::class, 'verify']);

    // Landfill Delivery Monitoring & Reconciliation
    Route::get('/landfill-deliveries/reconciliation', [LandfillDeliveryController::class, 'reconciliation']);
    Route::get('/landfill-deliveries', [LandfillDeliveryController::class, 'index']);
    Route::post('/landfill-deliveries', [LandfillDeliveryController::class, 'store']);
    Route::put('/landfill-deliveries/{id}', [LandfillDeliveryController::class, 'update']);
    Route::delete('/landfill-deliveries/{id}', [LandfillDeliveryController::class, 'destroy']);

    // Administrative Broadcasts & Scheduled Pickup Triggers
    Route::post('/notifications/broadcast', [NotificationController::class, 'broadcast']);
    Route::post('/schedules/check-notifications', [NotificationController::class, 'checkScheduledPickups']);

    // Analytics, Overview & CLENRO Decision Support
    Route::get('/analytics/overview', [AnalyticsController::class, 'overview']);
    Route::get('/analytics/barangay-stats', [AnalyticsController::class, 'barangayAnalytics']);
    Route::get('/analytics/weight-comparison', [AnalyticsController::class, 'weightComparison']);
    Route::get('/overview/summary', [OverviewController::class, 'summary']);
    Route::get('/clenro/pileup-reports', [ClenroPileupReportController::class, 'index']);
    Route::post('/clenro/pileup-reports', [ClenroPileupReportController::class, 'store']);
    Route::get('/clenro/pileup-reports/{id}', [ClenroPileupReportController::class, 'show']);
    Route::get('/clenro/pileup-reports-analytics', [ClenroPileupReportController::class, 'analytics']);
    Route::get('/clenro/pileup-reports-export', [ClenroPileupReportController::class, 'exportCsv']);
});


/*
|--------------------------------------------------------------------------
| INSPECTOR & ADMIN COMPLIANCE ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'role:super_admin,admin,barangay_admin,inspector'])->group(function () {
    Route::get('/vendors', [VendorController::class, 'index']);
    Route::get('/vendors/{id}', [VendorController::class, 'show']);

    Route::get('/inspections', [InspectionController::class, 'index']);
    Route::post('/inspections', [InspectionController::class, 'store']);
    Route::get('/inspections/{id}', [InspectionController::class, 'show']);
    Route::put('/inspections/{id}', [InspectionController::class, 'update']);

    Route::post('/inspector/verify-vendor-qr', [InspectionController::class, 'verifyVendorQr']);
    Route::get('/inspector/stats', [InspectionController::class, 'getInspectorStats']);
});


/*
|--------------------------------------------------------------------------
| DRIVER & OPERATIONS ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'role:driver,super_admin,admin,barangay_admin'])->group(function () {
    Route::post('/driver/location', [TruckLocationController::class, 'recordDriverLocation']);
    Route::post('/driver/current-location', [TruckController::class, 'updateDriverCurrentLocation']);
    Route::post('/driver/complete-collection', [TruckController::class, 'completeDriverCollection']);
    Route::post('/trucks/{id}/locations', [TruckLocationController::class, 'store']);
    Route::post('/driver/truck-status', [TruckController::class, 'updateDriverTruckStatus']);
    Route::post('/driver/status', [TruckController::class, 'updateDriverTruckStatus']);
    Route::get('/driver/status', [TruckController::class, 'getDriverStatus']);
    Route::get('/driver/schedules', [CollectionRouteController::class, 'driverAssignedSchedules']);
    Route::get('/driver/vehicles', [TruckController::class, 'availableVehiclesForDriver']);
    Route::post('/driver/select-vehicle', [TruckController::class, 'selectDriverVehicle']);
    Route::match(['POST', 'PUT'], '/driver/garbage-capacity', [TruckController::class, 'updateDriverGarbageCapacity']);

    Route::post('/driver/collection-routes', [CollectionRouteController::class, 'store']);
    Route::put('/driver/collection-routes/{id}', [CollectionRouteController::class, 'update']);
    Route::post('/collection-routes/{id}/progress', [CollectionRouteController::class, 'progress']);
    Route::patch('/collection-routes/{id}/progress', [CollectionRouteController::class, 'progress']);
    Route::post('/collection-routes/{id}/scan-qr', [CollectionRouteController::class, 'scanQr']);
    Route::post('/collection-routes/{id}/emergency', [CollectionRouteController::class, 'reportEmergency']);

    Route::get('/driver/collection-logs', [CollectionLogController::class, 'index']);
    Route::post('/driver/collection-logs', [CollectionLogController::class, 'store']);
    Route::get('/driver/collection-logs/{id}', [CollectionLogController::class, 'show']);
    Route::put('/driver/collection-logs/{id}', [CollectionLogController::class, 'update']);
    Route::post('/driver/collection-logs/{id}/finalize', [CollectionLogController::class, 'finalize']);
    Route::get('/driver/attendance', [AttendanceController::class, 'myAttendance']);
});


/*
|--------------------------------------------------------------------------
| AUTHENTICATED USER ROUTES (All Roles)
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {
    // Session & Account Settings
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::match(['PUT', 'POST'], '/profile', [AuthController::class, 'updateProfile']);
    Route::post('/profile/avatar', [AuthController::class, 'updateProfile']);
    Route::put('/change-password', [AuthController::class, 'changePassword']);

    // Reports
    Route::get('/reports', [ReportController::class, 'index']);
    Route::post('/reports', [ReportController::class, 'store']);
    Route::get('/reports/{id}', [ReportController::class, 'show']);

    // Self Check-In / Check-Out
    Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn']);
    Route::post('/attendance/check-out', [AttendanceController::class, 'checkOut']);

    // Feedback & Violations
    Route::get('/feedback', [FeedbackController::class, 'index']);
    Route::post('/feedback', [FeedbackController::class, 'store']);
    Route::put('/feedback/{id}', [FeedbackController::class, 'respond']);
    Route::get('/violations', [ViolationController::class, 'index']);
    Route::post('/violations', [ViolationController::class, 'store']);
    Route::put('/violations/{id}/resolve', [ViolationController::class, 'resolve']);
    Route::put('/violations/{id}/status', [ViolationController::class, 'resolve']);

    // Vendor Self-Evaluation (Strictly Authenticated — Fixes Cross-Tenant Leak)
    Route::get('/vendor/evaluation', [InspectionController::class, 'vendorEvaluation']);
    Route::get('/vendor/inspections', [InspectionController::class, 'vendorInspections']);

    // Authenticated Read-Only Fleet & Route Tracking
    Route::get('/trucks', [TruckController::class, 'index']);
    Route::get('/trucks/live-tracking', [TruckLocationController::class, 'liveTracking']);
    Route::get('/trucks/routes-map', [TruckLocationController::class, 'routesMap']);
    Route::get('/trucks/{id}', [TruckController::class, 'show']);
    Route::get('/trucks/{id}/locations', [TruckLocationController::class, 'index']);
    Route::get('/collection-routes', [CollectionRouteController::class, 'index']);
    Route::get('/collection-routes/{id}', [CollectionRouteController::class, 'show']);
    Route::get('/barangays/1-to-40', [CollectionLogController::class, 'barangays1to40']);

    // Authenticated Personal Notifications & Push Token Registration
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/latest', [NotificationController::class, 'latest']);
    Route::get('/notifications/latest-broadcast', [NotificationController::class, 'latest']);
    Route::put('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    Route::put('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::put('/notifications/{id}/unread', [NotificationController::class, 'markAsUnread']);
    Route::post('/notifications/{id}/unread', [NotificationController::class, 'markAsUnread']);
    Route::post('/notifications/{id}/toggle-read', [NotificationController::class, 'toggleRead']);
    Route::post('/notifications/device-token', [NotificationController::class, 'registerToken']);
    Route::delete('/notifications/device-token', [NotificationController::class, 'removeToken']);
    Route::post('/notifications/token', [NotificationController::class, 'registerToken']);
    Route::delete('/notifications/token', [NotificationController::class, 'removeToken']);
});
