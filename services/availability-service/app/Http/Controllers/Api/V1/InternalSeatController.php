<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmSeatsRequest;
use App\Http\Requests\ReleaseSeatsRequest;
use App\Http\Requests\ReserveSeatsRequest;
use App\Http\Resources\SeatResource;
use App\Services\SeatAvailabilityService;
use Illuminate\Http\JsonResponse;

class InternalSeatController extends Controller
{
    public function __construct(private readonly SeatAvailabilityService $availabilityService) {}

    public function reserve(ReserveSeatsRequest $request): JsonResponse
    {
        $seats = $this->availabilityService->reserve(
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return SeatResource::collection($seats)->response();
    }

    public function confirm(ConfirmSeatsRequest $request): JsonResponse
    {
        $seats = $this->availabilityService->confirm(
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return SeatResource::collection($seats)->response();
    }

    public function release(ReleaseSeatsRequest $request): JsonResponse
    {
        $seats = $this->availabilityService->release(
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return SeatResource::collection($seats)->response();
    }
}
