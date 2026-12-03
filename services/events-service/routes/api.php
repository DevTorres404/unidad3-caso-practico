<?php

use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\SectionController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'events-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    Route::get('/events', [EventController::class, 'index']);
    Route::post('/events', [EventController::class, 'store']);
    Route::get('/events/{eventId}', [EventController::class, 'show'])->whereUuid('eventId');
    Route::put('/events/{eventId}', [EventController::class, 'update'])->whereUuid('eventId');
    Route::delete('/events/{eventId}', [EventController::class, 'destroy'])->whereUuid('eventId');

    Route::get('/events/{eventId}/sections', [SectionController::class, 'index'])->whereUuid('eventId');
    Route::post('/events/{eventId}/sections', [SectionController::class, 'store'])->whereUuid('eventId');
    Route::put('/events/{eventId}/sections/{sectionId}', [SectionController::class, 'update'])
        ->whereUuid(['eventId', 'sectionId']);
    Route::delete('/events/{eventId}/sections/{sectionId}', [SectionController::class, 'destroy'])
        ->whereUuid(['eventId', 'sectionId']);
});
