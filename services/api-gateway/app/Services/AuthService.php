<?php
namespace App\Services;
use App\Exceptions\DomainException;
use Illuminate\Support\Facades\{Cache, Hash};
class AuthService {
    public function login(string $email, string $password): array {
        $record = Cache::get('gateway:user:'.strtolower($email));
        if (! is_array($record) || ! Hash::check($password, $record['password_hash'])) throw new DomainException('Credenciales inválidas.', 401);
        unset($record['password_hash']);
        $token = bin2hex(random_bytes(32));
        $ttl = (int) config('gateway.token_ttl', 3600);
        Cache::put('gateway:token:'.hash('sha256', $token), $record, $ttl);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'user' => $record];
    }
    public function user(?string $token): array {
        $record = $token ? Cache::get('gateway:token:'.hash('sha256', $token)) : null;
        if (! is_array($record)) throw new DomainException('Sesión ausente, inválida o vencida.', 401);
        return $record;
    }
}
