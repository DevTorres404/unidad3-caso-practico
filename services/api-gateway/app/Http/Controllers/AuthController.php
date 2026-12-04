<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function login(Request $request, AuthService $auth): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $tenant = $this->resolvedTenant($request);

        return response()->json($auth->loginForTenant($tenant, $input['email'], $input['password']));
    }

    public function register(Request $request, AuthService $auth): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        $tenant = $this->resolvedTenant($request);

        return response()->json(
            $auth->registerForTenant($tenant, $input['name'], $input['email'], $input['password']),
            201,
        );
    }

    public function platformLogin(Request $request, AuthService $auth): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        return response()->json($auth->loginPlatform($input['email'], $input['password']));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->attributes->get('auth_user'));
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedTenant(Request $request): array
    {
        $tenant = $request->attributes->get('resolved_tenant');
        if (! is_array($tenant) || empty($tenant['id']) || empty($tenant['slug'])) {
            throw new DomainException(
                message: 'A valid tenant must be specified via X-Tenant-Slug header or host subdomain.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        return $tenant;
    }
}
