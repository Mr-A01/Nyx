<?php
declare(strict_types=1);

namespace Nyx\Core\Security\Authentication;

use Nyx\Shared\Infrastructure\Fs\SafeFs;

/**
 * HMAC peer auth for federation gossip. Fail-closed: verification requires
 * a configured secret (env NYX_FEDERATION_SECRET or .federation_secret file);
 * a missing secret never disables verification and is never auto-created on
 * the verify path. Signed payload is "timestamp_ms.nonce.body" with a
 * 5-minute tolerance and one-time nonce replay cache.
 */
final class PeerAuthenticator
{
    private const NONCE_TTL_MS = 600_000; // 10 minutes
    public const TIMESTAMP_TOLERANCE_MS = 300_000; // 5 minutes

    public function __construct(private string $dataDir) {}

    public function federationSecret(): string
    {
        $f = rtrim($this->dataDir, '/') . '/.federation_secret';
        if (is_file($f)) {
            $s = trim((string) file_get_contents($f));
            if ($s !== '') {
                return $s;
            }
        }
        $s = bin2hex(random_bytes(32));
        @file_put_contents($f, $s, LOCK_EX);
        @chmod($f, 0640);
        return $s;
    }

    /** Configured secret only; '' when none. Never creates one. */
    public function configuredSecret(): string
    {
        $env = trim((string)(getenv('NYX_FEDERATION_SECRET') ?: ''));
        if ($env !== '') {
            return $env;
        }
        foreach (['/.federation_secret', '/federation_secret.txt'] as $name) {
            $f = rtrim($this->dataDir, '/') . $name;
            if (is_file($f)) {
                $s = trim((string) file_get_contents($f));
                if ($s !== '') {
                    return $s;
                }
            }
        }
        return '';
    }

    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->federationSecret());
    }

    /** Canonical signed payload binding timestamp + nonce + body. */
    public static function canonical(int $timestampMs, string $nonce, string $body): string
    {
        return $timestampMs . '.' . $nonce . '.' . $body;
    }

    public function verify(string $body, ?string $signature): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }
        $secret = $this->configuredSecret();
        if ($secret === '') {
            return false; // fail closed: missing secret != verification off
        }
        return hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    /**
     * Full gossip verification: signature over canonical payload, timestamp
     * within tolerance, mandatory one-time nonce. All fields required.
     */
    public function verifyRequest(string $body, ?string $signature, ?string $nonce, ?int $timestampMs): bool
    {
        if ($signature === null || $signature === '' || $nonce === null || $nonce === '' || $timestampMs === null) {
            return false;
        }
        $now = (int) floor(microtime(true) * 1000);
        if (abs($now - $timestampMs) > self::TIMESTAMP_TOLERANCE_MS) {
            return false; // expired / future-dated
        }
        return $this->verifyAndConsume(self::canonical($timestampMs, $nonce, $body), $signature, $nonce);
    }

    /**
     * Verify HMAC and consume a one-time nonce (replay protection).
     */
    public function verifyAndConsume(string $body, ?string $signature, ?string $nonce = null): bool
    {
        if (!$this->verify($body, $signature)) {
            return false;
        }
        if ($nonce === null || $nonce === '') {
            return false; // nonce is mandatory (replay protection)
        }
        $nonce = preg_replace('/[^a-zA-Z0-9_\-]/', '', $nonce) ?? '';
        if (strlen($nonce) < 8 || strlen($nonce) > 128) {
            return false;
        }
        $dir = rtrim($this->dataDir, '/') . '/federation/nonces';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $path = $dir . '/' . hash('sha256', $nonce) . '.json';
        if (is_file($path)) {
            return false; // replay
        }
        $now = (int) floor(microtime(true) * 1000);
        @file_put_contents($path, json_encode([
            'nonce' => $nonce,
            'used_ms' => $now,
            'expires_ms' => $now + self::NONCE_TTL_MS,
        ], JSON_UNESCAPED_SLASHES), LOCK_EX);
        $this->gcNonces($dir, $now);
        return true;
    }

    private function gcNonces(string $dir, int $now): void
    {
        // Opportunistic light GC
        if (random_int(1, 20) !== 1) {
            return;
        }
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            $rec = json_decode((string) @file_get_contents($f), true);
            if (!is_array($rec) || $now > (int)($rec['expires_ms'] ?? 0)) {
                SafeFs::unlinkUnder(defined('DATA_DIR')?DATA_DIR:'', $f);
            }
        }
    }
}
