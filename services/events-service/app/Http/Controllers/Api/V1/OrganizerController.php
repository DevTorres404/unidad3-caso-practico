<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrganizerResource;
use App\Models\Organizer;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizerController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $organizers = Organizer::query()
            ->orderBy('name')
            ->get();

        return OrganizerResource::collection($organizers);
    }
}
