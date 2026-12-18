<?php
declare(strict_types=1);
namespace Nyx\Modules\Identity\Presentation\Http\Controllers;

use Nyx\Core\Http\Request;
use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Http\AuthContext;
use Nyx\Shared\Infrastructure\Storage\FileStore;

/**
 * Real backend for the auth operations the identity UI uses:
 * MFA (TOTP + recovery codes), email verification, password
 * change/reset, account security summary and settings.
 * Nothing here simulates success: when email delivery is not
 * configured the endpoint returns an explicit 501.
 */
final class AuthExtrasController
{
    private function store(): FileStore
    {
        return new FileStore(defined('DATA_DIR') ? DATA_DIR : (defined('NYX_DATA_DIR') ? NYX_DATA_DIR : ''));
    }

    /** @return array<string,mixed>|null user record by username */
    private function userByName(string $u): ?array
    {
        $row = $this->store()->get('identity/usernames/' . $u . '.json');
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $row */
    private function saveUser(array $row): void
    {
        $u = (string)($row['username'] ?? '');
        $uid = (string)($row['user_id'] ?? '');
        if ($u !== '') $this->store()->put("identity/usernames/{$u}.json", $row);
        if ($uid !== '') $this->store()->put("users/{$uid}.json", $row);
    }

    /** @return array<string,mixed>|null authenticated user record */
    private function authedUser(Request $r): ?array
    {
        $uid = AuthContext::userId($r);
        if ($uid === '') return null;
        $row = $this->store()->get("users/{$uid}.json");
        if (!is_array($row)) {
            $u = AuthContext::username();
            $row = $u !== '' ? $this->userByName(strtolower($u)) : null;
        }
        return is_array($row) ? $row : null;
    }

    /** Delete the caller's pending-MFA session once MFA succeeds. */
    private function consumePendingSession(Request $r, array $row): void
    {
        $token = AuthContext::bearerToken($r);
        if ($token === '' || !preg_match('/^[a-f0-9]{32,128}$/i', $token)) return;
        $sess = $this->store()->get("sessions/{$token}.json");
        if (is_array($sess) && !empty($sess['mfa_pending'])
            && strtolower((string)($sess['user_id'] ?? '')) === strtolower((string)($row['user_id'] ?? ''))) {
            $this->store()->delete("sessions/{$token}.json");
        }
    }

    private function issueSession(array $row): string
    {
        $token = bin2hex(random_bytes(24));
        $this->store()->put("sessions/{$token}.json", [
            'token' => $token,
            'user_id' => $row['user_id'] ?? null,
            'username' => $row['username'] ?? '',
            'created_ms' => ApiEnvelope::nowMs(),
            'expires_ms' => ApiEnvelope::nowMs() + 86400000 * 30,
        ]);
        return $token;
    }

    private function revokeAllSessions(string $uid, ?string $except = null): int
    {
        $n = 0;
        $root = $this->store()->root() . '/sessions';
        if (is_dir($root)) {
            foreach (glob($root . '/*.json') ?: [] as $f) {
                $rec = json_decode((string)@file_get_contents($f), true);
                if (!is_array($rec)) continue;
                if (strtolower((string)($rec['user_id'] ?? '')) !== strtolower($uid)) continue;
                $token = (string)($rec['token'] ?? basename($f, '.json'));
                if ($except !== null && hash_equals($except, $token)) continue;
                $this->store()->delete("sessions/{$token}.json");
                $n++;
            }
        }
        return $n;
    }

    // ---- TOTP (RFC 4226/6238, SHA1, 6 digits, 30s, ±1 step) ----
    private function totpVerify(string $secretB32, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) return false;
        $key = self::base32Decode(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secretB32) ?? ''));
        if ($key === '') return false;
        $counter = intdiv(time(), 30);
        for ($i = -1; $i <= 1; $i++) {
            $bin = pack('J', $counter + $i);
            $hash = hash_hmac('sha1', $bin, $key, true);
            $off = ord($hash[19]) & 0x0f;
            $otp = ((ord($hash[$off]) & 0x7f) << 24) | (ord($hash[$off + 1]) << 16)
                 | (ord($hash[$off + 2]) << 8) | ord($hash[$off + 3]);
            if (hash_equals(str_pad((string)($otp % 1000000), 6, '0', STR_PAD_LEFT), $code)) return true;
        }
        return false;
    }

    private static function base32Decode(string $s): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = 0; $value = 0; $out = '';
        foreach (str_split($s) as $c) {
            $pos = strpos($alphabet, $c);
            if ($pos === false) return '';
            $value = ($value << 5) | $pos; $bits += 5;
            if ($bits >= 8) { $bits -= 8; $out .= chr(($value >> $bits) & 0xff); }
        }
        return $out;
    }

    /** POST /api/v3/auth/mfa/enroll {secret, code} — authenticated. */
    public function mfaEnroll(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        $b = $r->json() ?? [];
        $secret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', (string)($b['secret'] ?? '')) ?? '');
        if (strlen($secret) < 16) return ApiEnvelope::error('invalid TOTP secret', 422);
        if (!$this->totpVerify($secret, (string)($b['code'] ?? ''))) {
            return ApiEnvelope::error('invalid authentication code', 401);
        }
        $row['totp_secret'] = $secret;
        $row['totp_enabled'] = true;
        $this->saveUser($row);
        return ApiEnvelope::ok(['totp_enabled' => true]);
    }

    /** POST /api/v3/auth/mfa/disable {password} — authenticated. */
    public function mfaDisable(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        $b = $r->json() ?? [];
        if (!password_verify((string)($b['password'] ?? ''), (string)($row['password_hash'] ?? ''))) {
            return ApiEnvelope::error('invalid credentials', 401);
        }
        $row['totp_secret'] = null;
        $row['totp_enabled'] = false;
        $this->saveUser($row);
        return ApiEnvelope::ok(['totp_enabled' => false]);
    }

    /** POST /api/v3/auth/mfa/verify {username, code|recoveryCode} */
    public function mfaVerify(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $u = strtolower(trim((string)($b['username'] ?? '')));
        $row = $u !== '' ? $this->userByName($u) : null;
        if ($row === null) return ApiEnvelope::error('invalid authentication code', 401);
        $recovery = trim((string)($b['recoveryCode'] ?? $b['recovery_code'] ?? ''));
        if ($recovery !== '') {
            $uid = strtolower((string)($row['user_id'] ?? ''));
            $rec = $this->store()->get("security/recovery/{$uid}.json");
            if (!is_array($rec)) return ApiEnvelope::error('invalid recovery code', 401);
            $h = hash('sha256', strtolower($recovery));
            $codes = $rec['codes'] ?? []; $used = $rec['used'] ?? [];
            if (!in_array($h, $codes, true) || in_array($h, $used, true)) {
                return ApiEnvelope::error('invalid recovery code', 401);
            }
            $used[] = $h; $rec['used'] = $used;
            $this->store()->put("security/recovery/{$uid}.json", $rec);
            $this->consumePendingSession($r, $row);
            $token = $this->issueSession($row);
            return ApiEnvelope::ok(['ok' => true, 'session' => $token, 'token' => $token,
                'remaining' => count($codes) - count($used)]);
        }
        if (empty($row['totp_enabled']) || empty($row['totp_secret'])) {
            return ApiEnvelope::error('second factor not configured', 401);
        }
        if (!$this->totpVerify((string)$row['totp_secret'], (string)($b['code'] ?? ''))) {
            return ApiEnvelope::error('invalid authentication code', 401);
        }
        $this->consumePendingSession($r, $row);
        $token = $this->issueSession($row);
        return ApiEnvelope::ok(['ok' => true, 'session' => $token, 'token' => $token]);
    }

    /** POST /api/v3/auth/recovery-codes/store {codes[]} — authenticated; hashes only. */
    public function recoveryCodesStore(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        $b = $r->json() ?? [];
        $codes = $b['codes'] ?? [];
        if (!is_array($codes) || count($codes) === 0 || count($codes) > 20) {
            return ApiEnvelope::error('codes required (1-20)', 422);
        }
        $hashes = [];
        foreach ($codes as $c) {
            $c = strtolower(trim((string)$c));
            if ($c === '') return ApiEnvelope::error('empty recovery code', 422);
            $hashes[] = hash('sha256', $c);
        }
        $uid = strtolower((string)($row['user_id'] ?? ''));
        $this->store()->put("security/recovery/{$uid}.json", [
            'user_id' => $uid, 'codes' => $hashes, 'used' => [],
            'created_ms' => ApiEnvelope::nowMs(),
        ]);
        return ApiEnvelope::ok(['stored' => count($hashes)]);
    }

    // ---- Email verification ----
    /** POST /api/v3/email/verify/start {username|email, purpose} */
    public function emailVerifyStart(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $purpose = in_array(($b['purpose'] ?? 'verify'), ['verify', 'recovery'], true)
            ? (string)$b['purpose'] : 'verify';
        $row = null;
        if (!empty($b['username'])) $row = $this->userByName(strtolower(trim((string)$b['username'])));
        if ($row === null && !empty($b['email'])) {
            $email = strtolower(trim((string)$b['email']));
            foreach (glob($this->store()->root() . '/identity/usernames/*.json') ?: [] as $f) {
                $rec = json_decode((string)@file_get_contents($f), true);
                if (is_array($rec) && strtolower((string)($rec['email'] ?? '')) === $email) { $row = $rec; break; }
            }
        }
        // Generic response shape either way; no account enumeration.
        $masked = null;
        if ($row !== null && !empty($row['email'])) {
            $email = strtolower((string)$row['email']);
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $this->store()->put('identity/email-codes/' . hash('sha256', $email) . '.json', [
                'email' => $email, 'username' => $row['username'] ?? '',
                'purpose' => $purpose,
                'code_hash' => hash('sha256', $code . '::' . $email),
                'expires_ms' => ApiEnvelope::nowMs() + 600000, 'attempts' => 0,
            ]);
            $parts = explode('@', $email);
            $masked = substr($parts[0], 0, 1) . '•••@' . ($parts[1] ?? '');
            $devCodes = filter_var(getenv('NYX_DEV_EMAIL_CODES') ?: 'false', FILTER_VALIDATE_BOOLEAN);
            $from = (string)(getenv('NYX_MAIL_FROM') ?: '');
            if ($devCodes) {
                // Explicit operator opt-in for development relays only.
                return ApiEnvelope::ok(['generic' => true, 'maskedTo' => $masked,
                    'expires_min' => 10, 'dev_code' => $code]);
            }
            if ($from === '') {
                return ApiEnvelope::error(
                    'email delivery is not configured on this relay (set NYX_MAIL_FROM)', 501);
            }
            $sent = @mail($email, 'NYX verification code',
                "Your NYX verification code is {$code}. It expires in 10 minutes.",
                'From: ' . $from);
            if (!$sent) return ApiEnvelope::error('email delivery failed on this relay', 502);
        }
        return ApiEnvelope::ok(['generic' => true, 'maskedTo' => $masked, 'expires_min' => 10]);
    }

    /** POST /api/v3/email/verify/confirm {email, code} */
    public function emailVerifyConfirm(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $email = strtolower(trim((string)($b['email'] ?? '')));
        $code = trim((string)($b['code'] ?? ''));
        $key = 'identity/email-codes/' . hash('sha256', $email) . '.json';
        $rec = $email !== '' ? $this->store()->get($key) : null;
        if (!is_array($rec)) return ApiEnvelope::error('no pending verification', 404);
        if ((int)($rec['expires_ms'] ?? 0) < ApiEnvelope::nowMs()) {
            $this->store()->delete($key);
            return ApiEnvelope::error('verification code expired', 410);
        }
        if ((int)($rec['attempts'] ?? 0) >= 5) {
            $this->store()->delete($key);
            return ApiEnvelope::error('too many attempts; request a new code', 429);
        }
        if (!hash_equals((string)$rec['code_hash'], hash('sha256', $code . '::' . $email))) {
            $rec['attempts'] = (int)($rec['attempts'] ?? 0) + 1;
            $this->store()->put($key, $rec);
            return ApiEnvelope::error('incorrect code', 401);
        }
        $this->store()->delete($key);
        $row = $this->userByName(strtolower((string)($rec['username'] ?? '')));
        if ($row === null) return ApiEnvelope::error('account not found', 404);
        $row['email_verified'] = true;
        $this->saveUser($row);
        $token = $this->issueSession($row);
        $resetToken = null;
        if (($rec['purpose'] ?? '') === 'recovery') {
            $resetToken = bin2hex(random_bytes(24));
            $this->store()->put('identity/reset-tokens/' . hash('sha256', $resetToken) . '.json', [
                'username' => $row['username'],
                'expires_ms' => ApiEnvelope::nowMs() + 600000,
            ]);
        }
        return ApiEnvelope::ok(['ok' => true, 'username' => $row['username'],
            'purpose' => $rec['purpose'] ?? 'verify', 'reset_token' => $resetToken,
            'session' => $token, 'token' => $token,
            'displayName' => $row['display_name'] ?? $row['username']]);
    }

    // ---- Password change / reset ----
    private function passwordPolicyError(string $pw): ?string
    {
        if (strlen($pw) < 10) return 'password must be at least 10 characters';
        if (strlen($pw) > 128) return 'password too long';
        $classes = 0;
        foreach (['/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[^a-zA-Z0-9]/'] as $re) {
            if (preg_match($re, $pw)) $classes++;
        }
        return $classes < 2 ? 'password needs at least 2 of: lower, upper, digit, symbol' : null;
    }

    /** POST /api/v3/auth/password/change {current_password, new_password} — authenticated. */
    public function passwordChange(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        $b = $r->json() ?? [];
        if (!password_verify((string)($b['current_password'] ?? ''), (string)($row['password_hash'] ?? ''))) {
            return ApiEnvelope::error('current password is incorrect', 401);
        }
        $new = (string)($b['new_password'] ?? '');
        if (($err = $this->passwordPolicyError($new)) !== null) return ApiEnvelope::error($err, 422);
        $row['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
        $this->saveUser($row);
        $revoked = $this->revokeAllSessions((string)$row['user_id'], AuthContext::bearerToken($r));
        return ApiEnvelope::ok(['changed' => true, 'revoked_sessions' => $revoked]);
    }

    /** POST /api/v3/auth/password/reset {username, recovery_code, new_password} */
    public function passwordReset(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $u = strtolower(trim((string)($b['username'] ?? '')));
        $row = $u !== '' ? $this->userByName($u) : null;
        $new = (string)($b['new_password'] ?? '');
        if (($err = $this->passwordPolicyError($new)) !== null) return ApiEnvelope::error($err, 422);
        if ($row === null) return ApiEnvelope::error('recovery failed', 401);
        $uid = strtolower((string)($row['user_id'] ?? ''));
        $resetToken = trim((string)($b['reset_token'] ?? ''));
        if ($resetToken !== '') {
            $key = 'identity/reset-tokens/' . hash('sha256', $resetToken) . '.json';
            $rt = $this->store()->get($key);
            if (!is_array($rt) || strtolower((string)($rt['username'] ?? '')) !== $u
                || (int)($rt['expires_ms'] ?? 0) < ApiEnvelope::nowMs()) {
                return ApiEnvelope::error('recovery failed', 401);
            }
            $this->store()->delete($key); // single-use
        } else {
            $rec = $this->store()->get("security/recovery/{$uid}.json");
            $h = hash('sha256', strtolower(trim((string)($b['recovery_code'] ?? ''))));
            if (!is_array($rec) || !in_array($h, $rec['codes'] ?? [], true)
                || in_array($h, $rec['used'] ?? [], true)) {
                return ApiEnvelope::error('recovery failed', 401);
            }
            $rec['used'][] = $h;
            $this->store()->put("security/recovery/{$uid}.json", $rec);
        }
        $row['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
        $row['totp_secret'] = null;
        $row['totp_enabled'] = false;
        $row['secondary_hash'] = null;
        $this->saveUser($row);
        $revoked = $this->revokeAllSessions((string)$row['user_id']);
        return ApiEnvelope::ok(['reset' => true, 'revoked_sessions' => $revoked]);
    }

    // ---- Account summary / settings ----
    /** GET /api/v3/account/security — authenticated summary the identity UI validates against. */
    public function accountSecurity(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        return ApiEnvelope::ok(['user' => [
            'user_id' => $row['user_id'] ?? null,
            'username' => $row['username'] ?? '',
            'displayName' => $row['display_name'] ?? $row['username'] ?? '',
            'email' => $row['email'] ?? null,
            'emailVerified' => !empty($row['email_verified']),
            'totpEnabled' => !empty($row['totp_enabled']),
            'hasSecondary' => !empty($row['secondary_hash']),
            'fingerprint' => $row['fingerprint'] ?? '',
            'createdAt' => $row['created_ms'] ?? null,
        ]]);
    }

    /** POST /api/v3/account/settings {display_name?, email?} — authenticated. */
    public function accountSettings(Request $r): JsonResponse
    {
        $row = $this->authedUser($r);
        if ($row === null) return ApiEnvelope::error('unauthorized', 401);
        $b = $r->json() ?? [];
        if (array_key_exists('display_name', $b) || array_key_exists('displayName', $b)) {
            $name = trim((string)($b['display_name'] ?? $b['displayName'] ?? ''));
            if ($name === '' || mb_strlen($name) > 64) return ApiEnvelope::error('invalid display name', 422);
            $row['display_name'] = $name;
        }
        if (array_key_exists('email', $b)) {
            $email = strtolower(trim((string)$b['email']));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return ApiEnvelope::error('invalid email', 422);
            }
            if ($email !== strtolower((string)($row['email'] ?? ''))) {
                $row['email'] = $email !== '' ? $email : null;
                $row['email_verified'] = false;
            }
        }
        $this->saveUser($row);
        return $this->accountSecurity($r);
    }

    /** POST /api/v3/auth/secondary/verify {username, secret} — hash compare only. */
    public function secondaryVerify(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $u = strtolower(trim((string)($b['username'] ?? '')));
        $row = $u !== '' ? $this->userByName($u) : null;
        $secret = (string)($b['secret'] ?? '');
        if ($row === null || empty($row['secondary_hash']) || $secret === '') {
            return ApiEnvelope::error('invalid credentials', 401);
        }
        // Client stores secondaryHash = sha256(secret + '::' + username).
        $h = hash('sha256', $secret . '::' . $u);
        if (!hash_equals((string)$row['secondary_hash'], $h)) {
            return ApiEnvelope::error('invalid credentials', 401);
        }
        return ApiEnvelope::ok(['ok' => true]);
    }
}
