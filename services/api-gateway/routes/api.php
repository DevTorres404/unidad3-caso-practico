<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{AuthController, ProxyController};
Route::get('/health', fn () => response()->json(['service' => 'api-gateway', 'status' => 'ok']));
Route::prefix('v1')->middleware(['simulated.auth','block.internal'])->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::any('/{path}', ProxyController::class)->where('path', '.*');
});
