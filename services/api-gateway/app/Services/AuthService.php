<?php
namespace App\Services;
use App\Exceptions\DomainException;
use Illuminate\Support\Facades\{Cache, Hash};
use Illuminate\Support\Str;
class AuthService {
    private const USER_TTL_SECONDS = 315360000;

    public function login(string $email, string $password): array {
        $record = Cache::get('gateway:user:'.strtolower(trim($email)));
        if (! is_array($record) || ! Hash::check($password, $record['password_hash'])) throw new DomainException('Credenciales inválidas.', 401);
        return $this->issueToken($record);
    }

    public function register(string $name, string $email, string $password): array {
        $normalizedEmail = strtolower(trim($email));
        $record = [
            'id' => (string) Str::uuid(),
            'name' => trim($name),
            'email' => $normalizedEmail,
            'role' => 'USER',
            'password_hash' => Hash::make($password),
        ];
        if (! Cache::add('gateway:user:'.$normalizedEmail, $record, self::USER_TTL_SECONDS)) {
            throw new DomainException('Ya existe una cuenta registrada con este correo.', 409);
        }
        return $this->issueToken($record);
    }

    public function user(?string $token): array {
        $record = $token ? Cache::get('gateway:token:'.hash('sha256', $token)) : null;
        if (! is_array($record)) throw new DomainException('Sesión ausente, inválida o vencida.', 401);
        return $record;
    }

    private function issueToken(array $record): array {
        unset($record['password_hash']);
        $token = bin2hex(random_bytes(32));
        $ttl = (int) config('gateway.token_ttl', 3600);
        Cache::put('gateway:token:'.hash('sha256', $token), $record, $ttl);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'user' => $record];
    }
}
