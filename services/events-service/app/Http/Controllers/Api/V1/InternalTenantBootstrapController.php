<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrganizerResource;
use App\Models\Organizer;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternalTenantBootstrapController extends Controller
{
    public function bootstrap(Request $request, TenantContext $tenantContext): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'contact_email' => ['required', 'email', 'max:180'],
        ]);

        $tenantId = $tenantContext->idOrFail();
        $name = trim((string) $validated['name']);
        $contactEmail = strtolower(trim((string) $validated['contact_email']));

        $existing = Organizer::query()
            ->where('contact_email', $contactEmail)
            ->first()
            ?? Organizer::query()->orderBy('created_at')->orderBy('id')->first();

        if ($existing !== null) {
            return (new OrganizerResource($existing))
                ->response()
                ->setStatusCode(200);
        }

        try {
            $organizer = Organizer::query()->create([
                'tenant_id' => $tenantId,
                'name' => $name,
                'contact_email' => $contactEmail,
            ]);
        } catch (QueryException $exception) {
            $existing = Organizer::query()
                ->where('contact_email', $contactEmail)
                ->first()
                ?? Organizer::query()->orderBy('created_at')->orderBy('id')->first();

            if ($existing !== null) {
                return (new OrganizerResource($existing))
                    ->response()
                    ->setStatusCode(200);
            }

            throw $exception;
        }

        return (new OrganizerResource($organizer))
            ->response()
            ->setStatusCode(201);
    }
}
