<?php

use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Api\AuthController as ApiAuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DriverJourneyController;
use App\Http\Controllers\Api\DivisionController;
use App\Http\Controllers\Api\GeocodingController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\ShipmentArchiveController;
use App\Http\Controllers\Api\ShipmentController;
use App\Http\Controllers\Api\ShipmentPhotoController;
use App\Http\Controllers\Api\ShipmentProgressController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

// Authentication Routes (Public - tidak perlu token)
Route::post('/login', [AuthController::class, 'apiLogin']);

// Courier Tracking API Authentication
Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [ApiAuthController::class, 'login']);

    // Test token generation (development only)
    Route::post('/auth/generate-test-token', [ApiAuthController::class, 'generateTestToken']);
});

// Protected Routes (Perlu token)
Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/logout', [AuthController::class, 'apiLogout']);
    Route::get('/user', [AuthController::class, 'apiUser']);

    // Courier Tracking API Routes
    Route::prefix('v1')->group(function () {
        Route::post('/auth/logout', [ApiAuthController::class, 'logout']);
        Route::get('/auth/me', [ApiAuthController::class, 'me']);
        Route::post('/auth/update-profile', [ApiAuthController::class, 'updateProfile']);
        Route::post('/auth/change-password', [ApiAuthController::class, 'changePassword']);

        // Blog API Routes - Moved inside v1 prefix
        Route::middleware('permission:view blogs')->group(function () {
            Route::get('/blogs', [BlogController::class, 'apiIndex']);
            Route::get('/blogs/{blog}', [BlogController::class, 'apiShow']);
        });

        Route::middleware('permission:create blogs')->group(function () {
            Route::post('/blogs', [BlogController::class, 'apiStore']);
        });

        Route::middleware('permission:edit blogs')->group(function () {
            Route::put('/blogs/{blog}', [BlogController::class, 'apiUpdate']);
        });

        Route::middleware('permission:delete blogs')->group(function () {
            Route::delete('/blogs/{blog}', [BlogController::class, 'apiDestroy']);
        });

        // Project API Routes - Moved inside v1 prefix
        Route::middleware('permission:view projects')->group(function () {
            Route::get('/projects', [ProjectController::class, 'apiIndex']);
            Route::get('/projects/{project}', [ProjectController::class, 'apiShow']);
        });

        Route::middleware('permission:create projects')->group(function () {
            Route::post('/projects', [ProjectController::class, 'apiStore']);
        });

        Route::middleware('permission:edit projects')->group(function () {
            Route::put('/projects/{project}', [ProjectController::class, 'apiUpdate']);
        });

        Route::middleware('permission:delete projects')->group(function () {
            Route::delete('/projects/{project}', [ProjectController::class, 'apiDestroy']);
        });

        // Shipment Routes
        Route::get('/shipments', [ShipmentController::class, 'index']);
        Route::post('/shipments', [ShipmentController::class, 'store']);
        
        // Bulk assignment routes (harus sebelum {shipment} routes)
        Route::post('/shipments/bulk-assign-driver', [ShipmentController::class, 'bulkAssignDriver']);
        Route::post('/shipments/complete-shipments', [ShipmentController::class, 'completeShipments']);
        Route::get('/shipments/bulk-assignments', [ShipmentController::class, 'getBulkAssignmentHistory']);
        Route::get('/shipments/bulk-assignments/{bulkAssignmentId}', [ShipmentController::class, 'getBulkAssignmentDetail']);
        Route::get('/shipments/bulk-assignments/{bulkAssignmentId}/route-duration', [ShipmentProgressController::class, 'getAdminBulkAssignmentRouteDuration']);
        Route::get('/shipments/needs-review', [ShipmentController::class, 'getNeedsReview']);
        
        Route::get('/shipments/{shipment}', [ShipmentController::class, 'show']);
        Route::put('/shipments/{shipment}', [ShipmentController::class, 'update']);

        // Admin/Manager actions
        Route::post('/shipments/{shipment}/approve', [ShipmentController::class, 'approve']);
        Route::post('/shipments/{shipment}/assign-driver', [ShipmentController::class, 'assignDriver']);
        Route::post('/shipments/{shipment}/pending', [ShipmentController::class, 'pending']);
        Route::post('/shipments/{shipment}/reschedule', [ShipmentController::class, 'reschedule']);
        Route::patch('/shipments/{shipment}/deadline', [ShipmentController::class, 'updateDeadline']);
        Route::post('/shipments/{shipment}/cancel', [ShipmentController::class, 'cancel']);
        Route::post('/shipments/{shipment}/takeover', [ShipmentController::class, 'takeover']);
        Route::post('/shipments/{shipment}/reset-takeover-count', [ShipmentController::class, 'resetTakeoverCount']);
        Route::post('/shipments/{shipment}/approve-supervisor-review', [ShipmentController::class, 'approveSupervisorReview']);

        // Driver actions
        Route::post('/shipments/{shipment}/start-delivery', [ShipmentController::class, 'startDelivery']);

        // Driver bulk assignments (Kurir only)
        Route::get('/driver/bulk-assignments', [ShipmentController::class, 'getMyBulkAssignments']);
        Route::get('/driver/bulk-assignments/{bulkAssignmentId}', [ShipmentController::class, 'getMyBulkAssignmentDetail']);
        Route::get('/driver/bulk-assignments/{bulkAssignmentId}/route-duration', [ShipmentProgressController::class, 'getBulkAssignmentRouteDuration']);

        // Progress tracking
        Route::post('/shipments/{shipment}/destinations/{destination}/progress', [ShipmentProgressController::class, 'updateProgress']);
        Route::get('/shipments/{shipment}/progress', [ShipmentProgressController::class, 'getProgress']);
        Route::get('/shipments/{shipment}/destinations/{destination}/status-history', [ShipmentProgressController::class, 'getDestinationStatusHistory']);
        Route::get('/shipments/{shipment}/destinations/{destination}/status-duration', [ShipmentProgressController::class, 'getStatusDuration']);
        Route::get('/shipments/{shipment}/destinations/{destination}/all-durations', [ShipmentProgressController::class, 'getAllStatusDurations']);
        Route::get('/driver/history', [ShipmentProgressController::class, 'getDriverHistory']);
        Route::get('/driver/performance-report', [ShipmentProgressController::class, 'getDriverPerformanceReport']);
        Route::get('/driver/route-report', [ShipmentProgressController::class, 'getDriverRouteReport']);
        Route::get('/driver/route-report-summary', [ShipmentProgressController::class, 'getDriverRouteReportSummary']);
        Route::get('/driver/timing-summary', [ShipmentProgressController::class, 'getDriverTimingSummary']);

        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/dashboard/driver-journey/top-drivers', [DriverJourneyController::class, 'getTopDrivers']);
        Route::get('/dashboard/driver-journey/analysis', [DriverJourneyController::class, 'getJourneyAnalysis']);
        Route::get('/dashboard/driver-journey/online-logs', [DriverJourneyController::class, 'getDriverOnlineLogs']);
        Route::get('/dashboard/chart', [DashboardController::class, 'getChartData']);
        Route::get('/dashboard/shipment-chart', [DashboardController::class, 'getShipmentChartData']);
        Route::get('/dashboard/shipping-service-report', [DashboardController::class, 'getShippingServiceReport']);
        Route::get('/dashboard/shipments-table', [DashboardController::class, 'getShipmentsTable']);
        Route::get('/dashboard/delivery-trend', [DashboardController::class, 'getDeliveryTrend']);
        Route::get('/dashboard/driver-accumulation', [DashboardController::class, 'getDriverAccumulation']);
        Route::get('/dashboard/user-request-analysis', [DashboardController::class, 'getUserRequestAnalysis']);
        Route::get('/dashboard/cancel-order-analysis', [DashboardController::class, 'getCancelOrderAnalysis']);
        Route::get('/dashboardDelivery', [DashboardController::class, 'dashboardDelivery']);
        Route::get('/dashboard/test', function() {
            return response()->json(['message' => 'Test endpoint works', 'time' => now()]);
        });

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'getUnreadCount']);
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
        Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);

        // Shipment photos
        Route::get('/shipments/{shipment}/photos', [ShipmentPhotoController::class, 'index']);
        Route::post('/shipments/{shipment}/photos/admin', [ShipmentPhotoController::class, 'uploadAdminPhotos']);
        Route::post('/shipments/{shipment}/photos/pickup', [ShipmentPhotoController::class, 'uploadPickupPhoto']);
        Route::post('/shipments/{shipment}/photos/delivery', [ShipmentPhotoController::class, 'uploadDeliveryPhoto']);
        Route::delete('/shipments/{shipment}/photos/{photo}', [ShipmentPhotoController::class, 'destroy']);

        // Geocoding Proxy (Reverse Geocoding for Driver Watermark & Tracking)
        Route::get('/geo/reverse', [GeocodingController::class, 'reverse']);

        // Master data
        Route::get('/divisions', [DivisionController::class, 'index']);
        Route::get('/drivers', [UserController::class, 'getDrivers']);
        Route::get('/drivers/standby', [UserController::class, 'getStandbyDrivers']);
        Route::get('/users', [UserController::class, 'getUsers']);

        // Customer Management (Super Admin, Admin, User - Driver excluded)
        Route::middleware('role:Super Admin|Admin|User')->group(function () {
            Route::get('/customers', [\App\Http\Controllers\Api\CustomerController::class, 'index']);
            Route::get('/customers/search', [\App\Http\Controllers\Api\CustomerController::class, 'search']);
            Route::get('/customers/companies', [\App\Http\Controllers\Api\CustomerController::class, 'companies']);
            Route::get('/customers/{customer}', [\App\Http\Controllers\Api\CustomerController::class, 'show']);
            Route::post('/customers', [\App\Http\Controllers\Api\CustomerController::class, 'store']);
            Route::put('/customers/{customer}', [\App\Http\Controllers\Api\CustomerController::class, 'update']);
            Route::delete('/customers/{customer}', [\App\Http\Controllers\Api\CustomerController::class, 'destroy']);
        });

        // Kurir self-service status toggle
        Route::post('/my-status/toggle', [UserController::class, 'toggleMyStatus']);
        Route::get('/my-status', [UserController::class, 'getMyStatus']);
        Route::get('/my-status/logs', [UserController::class, 'myStatusLogs']);

        // Admin: semua driver status logs
        Route::get('/admin/driver-status-logs', [UserController::class, 'allDriverStatusLogs']);

        // Shipment Categories (all users can view)
        Route::get('/shipment-categories', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'index']);
        Route::get('/shipment-categories/{shipmentCategory}', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'show']);

        // Shipment Categories CRUD (Admin & Super Admin)
        Route::middleware('role:Admin|Super Admin')->group(function () {
            Route::post('/shipment-categories', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'store']);
            Route::put('/shipment-categories/{shipmentCategory}', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'update']);
            Route::delete('/shipment-categories/{shipmentCategory}', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'destroy']);
            Route::patch('/shipment-categories/{shipmentCategory}/toggle', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'toggleActive']);
        });

        // Tugas Pengiriman (all users can view)
        Route::get('/tugas-pengiriman', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'index']);
        Route::get('/tugas-pengiriman/{tugasPengiriman}', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'show']);

        // Tugas Pengiriman CRUD (Admin & Super Admin)
        Route::middleware('role:Admin|Super Admin')->group(function () {
            Route::post('/tugas-pengiriman', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'store']);
            Route::put('/tugas-pengiriman/{tugasPengiriman}', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'update']);
            Route::delete('/tugas-pengiriman/{tugasPengiriman}', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'destroy']);
            Route::patch('/tugas-pengiriman/{tugasPengiriman}/toggle', [\App\Http\Controllers\Api\TugasPengirimanController::class, 'toggleActive']);
        });

        // Vehicle Types (all users can view)
        Route::get('/vehicle-types', [\App\Http\Controllers\Api\VehicleTypeController::class, 'index']);
        Route::get('/vehicle-types/{vehicleType}', [\App\Http\Controllers\Api\VehicleTypeController::class, 'show']);

        // Vehicle Types Management (Admin & Super Admin)
        Route::middleware('role:Admin|Super Admin')->group(function () {
            Route::post('/vehicle-types', [\App\Http\Controllers\Api\VehicleTypeController::class, 'store']);
            Route::put('/vehicle-types/{vehicleType}', [\App\Http\Controllers\Api\VehicleTypeController::class, 'update']);
        });

        Route::delete('/vehicle-types/{vehicleType}', [\App\Http\Controllers\Api\VehicleTypeController::class, 'destroy'])->middleware('role:Admin|Super Admin');

        // Role & Permission Management Routes (Admin & Super Admin)
        Route::middleware('role:Admin|Super Admin')->group(function () {
            // User Management
            Route::get('/users/{user}', [UserController::class, 'show']);
            Route::apiResource('users', UserController::class)->except(['index', 'show']);
            Route::post('/users/{user}/toggle-active', [UserController::class, 'toggleActive']);

            // Roles
            Route::apiResource('roles', RoleController::class);
            Route::post('/roles/{role}/assign-permissions', [RoleController::class, 'assignPermissions']);
            Route::post('/roles/{role}/remove-permissions', [RoleController::class, 'removePermissions']);

            // Permissions
            Route::apiResource('permissions', PermissionController::class);
            Route::get('/permissions-grouped', [PermissionController::class, 'getByGroup']);

            // Shipment Categories Management (Admin only)
            Route::post('/shipment-categories', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'store']);
            Route::put('/shipment-categories/{shipmentCategory}', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'update']);
            Route::delete('/shipment-categories/{shipmentCategory}', [\App\Http\Controllers\Api\ShipmentCategoryController::class, 'destroy']);



            // Division Management (Admin only for create/update/delete)
            Route::get('/divisions/{division}', [DivisionController::class, 'show']);
            Route::post('/divisions', [DivisionController::class, 'store']);
            Route::put('/divisions/{division}', [DivisionController::class, 'update']);
            Route::delete('/divisions/{division}', [DivisionController::class, 'destroy']);
        });

        // Shipment Archives (Super Admin only)
        Route::middleware('role:Super Admin')->prefix('archives')->group(function () {
            Route::get('/summary', [ShipmentArchiveController::class, 'summary']);
            Route::get('/', [ShipmentArchiveController::class, 'index']);
            Route::get('/{shipmentHistory}', [ShipmentArchiveController::class, 'show']);
        });
    });
});
