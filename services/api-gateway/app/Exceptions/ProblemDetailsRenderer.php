<?php

namespace App\Exceptions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ProblemDetailsRenderer
{
    public static function render(Throwable $e, Request $request): JsonResponse
    {
        $correlationId = (string) ($request->attributes->get('correlation_id')
            ?: $request->header('X-Correlation-Id')
            ?: Str::uuid());

        if ($e instanceof ValidationException) {
            return self::problem(
                status: 422,
                type: 'https://ticketing.local/errors/validation-failed',
                title: 'Validation Failed',
                detail: $e->getMessage(),
                instance: $request->getRequestUri(),
                correlationId: $correlationId,
                errors: $e->errors(),
            );
        }

        if ($e instanceof DomainException) {
            return self::problem(
                status: $e->statusCode,
                type: $e->errorType,
                title: $e->title,
                detail: $e->getMessage(),
                instance: $request->getRequestUri(),
                correlationId: $correlationId,
                errors: $e->errors,
                extraHeaders: $e->headers,
            );
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return self::problem(
                status: 404,
                type: 'https://ticketing.local/errors/resource-not-found',
                title: 'Resource Not Found',
                detail: 'The requested resource was not found.',
                instance: $request->getRequestUri(),
                correlationId: $correlationId,
            );
        }

        if ($e instanceof HttpExceptionInterface) {
            return self::problem(
                status: $e->getStatusCode(),
                type: 'https://ticketing.local/errors/http-error',
                title: 'HTTP Error',
                detail: $e->getMessage() ?: 'HTTP request failed.',
                instance: $request->getRequestUri(),
                correlationId: $correlationId,
            );
        }

        return self::problem(
            status: 500,
            type: 'https://ticketing.local/errors/internal-error',
            title: 'Internal Server Error',
            detail: config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.',
            instance: $request->getRequestUri(),
            correlationId: $correlationId,
        );
    }

    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, string>  $extraHeaders
     */
    private static function problem(
        int $status,
        string $type,
        string $title,
        string $detail,
        string $instance,
        string $correlationId,
        array $errors = [],
        array $extraHeaders = [],
    ): JsonResponse {
        $payload = [
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'instance' => $instance,
            'correlation_id' => $correlationId,
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        return response()->json(
            $payload,
            $status,
            array_merge($extraHeaders, [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => $correlationId,
            ]),
        );
    }
}
