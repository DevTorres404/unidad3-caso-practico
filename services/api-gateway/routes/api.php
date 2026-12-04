<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\PlatformMetricsController;
use App\Http\Controllers\PlatformTenantController;
use App\Http\Controllers\ProxyController;
use App\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'api-gateway', 'status' => 'ok']));

Route::prefix('v1')->middleware(['block.internal', 'tenant.resolve', 'simulated.auth'])->group(function (): void {
    // Public tenant discovery endpoints (exempt from tenant.resolve & simulated.auth)
    Route::get('/tenants', [TenantController::class, 'index']);
    Route::get('/tenants/{slug}', [TenantController::class, 'show']);

    // Unified authentication (USER global, ADMIN tenant-bound, SUPER_ADMIN platform)
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::get('/auth/me', [AuthController::class, 'me']);

    // Unified marketplace catalog & cross-tenant buyer booking history
    Route::match(['GET', 'HEAD'], '/events', [MarketplaceController::class, 'events']);
    Route::get('/users/{userId}/bookings', [MarketplaceController::class, 'userBookings'])->whereUuid('userId');

    // Platform SUPER_ADMIN endpoints (exempt from tenant.resolve)
    Route::post('/platform/auth/login', [AuthController::class, 'platformLogin']);
    Route::get('/platform/tenants', [PlatformTenantController::class, 'index']);
    Route::post('/platform/tenants', [PlatformTenantController::class, 'store']);
    Route::patch('/platform/tenants/{tenantId}', [PlatformTenantController::class, 'update']);
    Route::get('/platform/tenants/{tenantId}/admins', [PlatformTenantController::class, 'admins'])->whereUuid('tenantId');
    Route::post('/platform/tenants/{tenantId}/admins', [PlatformTenantController::class, 'storeAdmin'])->whereUuid('tenantId');
    Route::get('/platform/metrics/overview', [PlatformMetricsController::class, 'overview']);
    Route::get('/platform/tenants/{tenantId}/metrics', [PlatformMetricsController::class, 'tenant']);

    // Tenant ADMIN organizer directory
    Route::match(['GET', 'HEAD'], '/organizers', [ProxyController::class, 'proxyOrganizers']);

    // Purchase mutations guarded by role.customer
    Route::post('/bookings', [ProxyController::class, 'proxyBookings'])
        ->middleware('role.customer');
    Route::post('/bookings/{bookingId}/cancel', [ProxyController::class, 'proxyBookingCancel'])
        ->whereUuid('bookingId')
        ->middleware('role.customer');
    Route::post('/payments', [ProxyController::class, 'proxyPayments'])
        ->middleware('role.customer');

    // Catch-all tenant-scoped proxy (excludes OPTIONS so non-preflight OPTIONS are not proxied)
    Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], '/{path}', ProxyController::class)->where('path', '.*');
});
