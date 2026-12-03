<?php
namespace App\Http\Controllers;
use App\Exceptions\DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
class ProxyController extends Controller {
    public function __invoke(Request $request, string $path) {
        $uuid = '[0-9a-fA-F-]{36}';
        $service = match (true) {
            (bool) preg_match('#^events/'.$uuid.'/(seats|availability/summary)$#D', $path) => 'availability',
            (bool) preg_match('#^events(?:/'.$uuid.'(?:/sections(?:/'.$uuid.')?)?)?$#D', $path) => 'events',
            (bool) preg_match('#^(payments(?:/'.$uuid.')?|bookings/'.$uuid.'/payments)$#D', $path) => 'payments',
            (bool) preg_match('#^(bookings(?:/'.$uuid.'(?:/(cancel|tickets))?)?|users/'.$uuid.'/bookings|tickets/TKT-[0-9]{4}-[A-Z0-9]{8})$#D', $path) => 'bookings',
            default => null,
        };
        if ($service === null) abort(404);
        $headers = ['Accept' => 'application/json', 'X-Correlation-Id' => $request->attributes->get('correlation_id')];
        foreach (['Content-Type','X-User-Id','X-User-Role','Idempotency-Key'] as $name) if ($request->headers->has($name)) $headers[$name] = $request->header($name);
        $url = rtrim(config('gateway.services.'.$service), '/').'/api/v1/'.$path;
        if ($request->getQueryString()) $url .= '?'.$request->getQueryString();
        try {
            $response = Http::connectTimeout(2)->timeout(15)->withoutRedirecting()->withHeaders($headers)->withBody($request->getContent(), $request->header('Content-Type', 'application/json'))->send($request->method(), $url);
        } catch (ConnectionException) { throw new DomainException('Servicio temporalmente no disponible.', 503, headers: ['Retry-After' => '2']); }
        $outgoing = ['Content-Type' => $response->header('Content-Type') ?: 'application/json'];
        if ($response->header('Retry-After')) $outgoing['Retry-After'] = $response->header('Retry-After');
        return response($response->body(), $response->status(), $outgoing);
    }
}
