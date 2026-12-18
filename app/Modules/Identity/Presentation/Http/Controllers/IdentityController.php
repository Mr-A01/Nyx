<?php
declare(strict_types=1);
namespace Nyx\Modules\Identity\Presentation\Http\Controllers;

use Nyx\Core\Http\Request;
use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\IdGenerator\UlidLikeId;
use Nyx\Shared\Infrastructure\Storage\FileStore;
use Nyx\Core\Security\Authentication\SessionAuthenticator;

final class IdentityController
{
    private function store(): FileStore
    {
        return new FileStore(defined('DATA_DIR') ? DATA_DIR : (defined('NYX_DATA_DIR') ? NYX_DATA_DIR : ''));
    }

    private function rateKey(string $action, string $ip): string
    {
        return 'rate/auth/' . $action . '/' . hash('sha256', $ip) . '.json';
    }

    private function checkRate(string $action, int $max = 20, int $windowSec = 300): bool
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0');
        $key = $this->rateKey($action, $ip);
        $s = $this->store();
        $row = $s->get($key);
        $now = time();
        if (!is_array($row) || (int)($row['reset'] ?? 0) < $now) {
            $s->put($key, ['count' => 1, 'reset' => $now + $windowSec]);
            return true;
        }
        $count = (int)($row['count'] ?? 0) + 1;
        if ($count > $max) {
            return false;
        }
        $s->put($key, ['count' => $count, 'reset' => (int)$row['reset']]);
        return true;
    }

    public function challenge(Request $r): JsonResponse
    {
        $n = bin2hex(random_bytes(16));
        $e = ApiEnvelope::nowMs() + 300000;
        $this->store()->put("identity/challenges/{$n}.json", ['nonce' => $n, 'expires_ms' => $e]);
        return ApiEnvelope::ok(['nonce' => $n, 'expires_ms' => $e, 'alg' => 'ed25519']);
    }

    public function register(Request $r): JsonResponse
    {
        if (!$this->checkRate('register', 10, 600)) {
            return ApiEnvelope::error('rate limit exceeded', 429);
        }
        $b = $r->json() ?? [];
        $u = strtolower(trim((string)($b['username'] ?? '')));
        $pw = (string)($b['password'] ?? '');
        $pk = (string)($b['public_key'] ?? $b['publicKey'] ?? '');

        if ($u === '' || !preg_match('/^[a-z0-9_]{3,32}$/', $u)) {
            return ApiEnvelope::error('invalid username (3-32 chars, a-z 0-9 _)', 422);
        }
        if (strlen($pw) < 10) {
            return ApiEnvelope::error('password must be at least 10 characters', 422);
        }
        if (strlen($pw) > 128) {
            return ApiEnvelope::error('password too long', 422);
        }
        $classes = 0;
        if (preg_match('/[a-z]/', $pw)) $classes++;
        if (preg_match('/[A-Z]/', $pw)) $classes++;
        if (preg_match('/[0-9]/', $pw)) $classes++;
        if (preg_match('/[^a-zA-Z0-9]/', $pw)) $classes++;
        if ($classes < 2) {
            return ApiEnvelope::error('password needs at least 2 of: lower, upper, digit, symbol', 422);
        }
        if ($this->store()->get("identity/usernames/{$u}.json")) {
            return ApiEnvelope::error('username taken', 409);
        }

        // Always server-generated identity — never trust client user_id (account takeover)
        $uid = UlidLikeId::generate();
        // Collision resistance: regenerate if rare collision
        for ($i = 0; $i < 5 && $this->store()->get("users/{$uid}.json"); $i++) {
            $uid = UlidLikeId::generate();
        }
        if ($this->store()->get("users/{$uid}.json")) {
            return ApiEnvelope::error('identity allocation failed', 500);
        }
        $ph = password_hash($pw, PASSWORD_DEFAULT);
        if ($ph === false) {
            return ApiEnvelope::error('password hashing failed', 500);
        }

        $rec = [
            'user_id' => $uid,
            'username' => $u,
            'public_key' => $pk,
            'display_name' => (string)($b['display_name'] ?? $b['displayName'] ?? $u),
            'email' => ($e = strtolower(trim((string)($b['email'] ?? '')))) !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null,
            'email_verified' => false,
            'fingerprint' => (string)($b['fingerprint'] ?? ''),
            'secondary_hash' => !empty($b['secondaryHash']) ? (string)$b['secondaryHash'] : null,
            'totp_secret' => null,
            'totp_enabled' => false,
            'password_hash' => $ph,
            'created_ms' => ApiEnvelope::nowMs(),
        ];
        // Username reservation first; user record second (no overwrite of existing uid)
        $this->store()->put("identity/usernames/{$u}.json", $rec);
        $this->store()->put("users/{$uid}.json", $rec);

        $token = bin2hex(random_bytes(24));
        $this->store()->put("sessions/{$token}.json", [
            'token' => $token,
            'user_id' => $uid,
            'username' => $u,
            'created_ms' => ApiEnvelope::nowMs(),
            'device_id' => strtolower(trim((string)($r->header('X-Device-Id') ?? (($b['device_id'] ?? '') )))),
            'expires_ms' => ApiEnvelope::nowMs() + 86400000 * 30,
        ]);

        return ApiEnvelope::ok([
            'user_id' => $uid,
            'username' => $u,
            'public_key' => $pk,
            'token' => $token,
            'session' => $token,
            'displayName' => $rec['display_name'],
        ]);
    }

    public function usernameLookup(Request $r): JsonResponse
    {
        $u = strtolower(trim((string)($r->query('username') ?? (($r->json() ?? [])['username'] ?? ''))));
        if ($u === '') {
            return ApiEnvelope::error('username required', 422);
        }
        $row = $this->store()->get("identity/usernames/{$u}.json");
        if (!$row) {
            return ApiEnvelope::error('not found', 404);
        }
        return ApiEnvelope::ok([
            'username' => $row['username'] ?? $u,
            'user_id' => $row['user_id'] ?? null,
            'public_key' => $row['public_key'] ?? null,
            'display_name' => $row['display_name'] ?? $u,
            'exists' => true,
        ]);
    }

    public function session(Request $r): JsonResponse
    {
        return $this->login($r);
    }

    public function login(Request $r): JsonResponse
    {
        if (!$this->checkRate('login', 30, 300)) {
            return ApiEnvelope::error('rate limit exceeded', 429);
        }

        $b = $r->json() ?? [];
        $u = strtolower(trim((string)($b['username'] ?? '')));
        $pw = (string)($b['password'] ?? '');

        if ($u === '') {
            return ApiEnvelope::error('username required', 422);
        }
        if ($pw === '') {
            return ApiEnvelope::error('password required', 401);
        }

        $lockKey = 'rate/auth/lock/' . hash('sha256', $u) . '.json';
        $lock = $this->store()->get($lockKey);
        $now = time();
        if (is_array($lock) && (int)($lock['until'] ?? 0) > $now) {
            $wait = (int)$lock['until'] - $now;
            return ApiEnvelope::error('account temporarily locked', 423, ['retry_after_sec' => $wait]);
        }

        $row = $this->store()->get("identity/usernames/{$u}.json");
        // Constant-time style: verify against a dummy bcrypt hash when the
        // account is missing so timing does not reveal whether it exists.
        $known = is_array($row) && !empty($row['password_hash']);
        $hash = $known
            ? (string)$row['password_hash']
            : '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUV';
        if (!password_verify($pw, $hash) || !$known) {
            $this->recordLoginFailure($lockKey, $now);
            return ApiEnvelope::error('invalid credentials', 401);
        }

        $this->store()->delete($lockKey);

        $mfaPending = !empty($row['totp_enabled']);
        $token = bin2hex(random_bytes(24));
        $this->store()->put("sessions/{$token}.json", [
            'token' => $token,
            'user_id' => $row['user_id'] ?? null,
            'username' => $u,
            'created_ms' => ApiEnvelope::nowMs(),
            'device_id' => strtolower(trim((string)($r->header('X-Device-Id') ?? (($b['device_id'] ?? '') )))),
            // Pending-MFA sessions live 10 minutes and can only call
            // auth/mfa/verify or auth/logout (SessionAuthenticator enforces).
            'mfa_pending' => $mfaPending,
            'expires_ms' => ApiEnvelope::nowMs() + ($mfaPending ? 600000 : 86400000 * 30),
        ]);

        return ApiEnvelope::ok([
            'token' => $token,
            'session' => $token,
            'username' => $u,
            'user_id' => $row['user_id'] ?? null,
            'displayName' => $row['display_name'] ?? $u,
            'display_name' => $row['display_name'] ?? $u,
            'mfaRequired' => !empty($row['totp_enabled']),
            'hasSecondary' => !empty($row['secondary_hash']),
            'email' => $row['email'] ?? null,
            'emailVerified' => !empty($row['email_verified']),
            'needEmailVerify' => !empty($row['email']) && empty($row['email_verified']),
        ]);
    }

    public function me(Request $r): JsonResponse
    {
        $auth = (new SessionAuthenticator($this->store()))->requireUser($r);
        if ($auth === false) {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $uid = (string)$auth['user_id'];
        $row = $this->store()->get("users/{$uid}.json");
        if (!$row) {
            $u = (string)($auth['username'] ?? '');
            $row = $u !== '' ? $this->store()->get("identity/usernames/{$u}.json") : null;
        }
        if (!$row) {
            return ApiEnvelope::error('user not found', 404);
        }
        return ApiEnvelope::ok([
            'user_id' => $row['user_id'] ?? $uid,
            'username' => $row['username'] ?? $auth['username'],
            'display_name' => $row['display_name'] ?? $row['username'] ?? '',
            'email' => $row['email'] ?? null,
            'email_verified' => !empty($row['email_verified']),
            'totp_enabled' => !empty($row['totp_enabled']),
            'public_key' => $row['public_key'] ?? '',
        ]);
    }

    public function logout(Request $r): JsonResponse
    {
        $auth = new SessionAuthenticator($this->store());
        $token = $auth->extractToken($r);
        if ($token) {
            $this->store()->delete("sessions/{$token}.json");
        }
        return ApiEnvelope::ok(['logged_out' => true]);
    }

    private function recordLoginFailure(string $lockKey, int $now): void
    {
        $row = $this->store()->get($lockKey);
        $fails = 1;
        if (is_array($row) && (int)($row['window'] ?? 0) > $now) {
            $fails = (int)($row['fails'] ?? 0) + 1;
        }
        $rec = ['fails' => $fails, 'window' => $now + 900, 'until' => 0];
        if ($fails >= 8) {
            $rec['until'] = $now + 900;
        }
        $this->store()->put($lockKey, $rec);
    }
}
