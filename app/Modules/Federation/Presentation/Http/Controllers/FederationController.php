<?php
declare(strict_types=1);

namespace Nyx\Modules\Federation\Presentation\Http\Controllers;

use Nyx\Core\Http\Request;
use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\IdGenerator\UlidLikeId;
use Nyx\Shared\Infrastructure\Storage\FileStore;
use Nyx\Core\Security\Authentication\PeerAuthenticator;
use Nyx\Core\Security\Authentication\AdminAuthenticator;
use Nyx\Core\Security\SsrfGuard;
use Nyx\Modules\Federation\Infrastructure\Mesh\MeshEngineAdapter;
use Nyx\Modules\Mining\Domain\ActivityMeter;

final class FederationController
{
    private function store(): FileStore
    {
        return new FileStore(defined('DATA_DIR') ? DATA_DIR : '');
    }

    /** @return list<array<string,mixed>> */
    private function nodes(): array
    {
        $topo = $this->store()->get('topology/nodes.json') ?? ['nodes' => []];
        $nodes = is_array($topo['nodes'] ?? null) ? $topo['nodes'] : [];
        return array_values(array_filter($nodes, 'is_array'));
    }

    public function peers(Request $r): JsonResponse
    {
        $nodes = $this->nodes();
        return ApiEnvelope::ok(['nodes' => $nodes, 'count' => count($nodes)]);
    }

    public function topology(Request $r): JsonResponse
    {
        $nodes = $this->nodes();
        return ApiEnvelope::ok([
            'nodes' => $nodes,
            'count' => count($nodes),
            'trusted_count' => count(array_filter($nodes, static fn ($n) => !empty($n['trusted']))),
            'source' => 'registered-peers',
        ]);
    }

    private function rateLimited(string $bucket, int $limit, int $windowSec): bool
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $key = 'federation/ratelimit/' . hash('sha256', $bucket . '|' . $ip) . '.json';
        $s = $this->store();
        $now = ApiEnvelope::nowMs();
        $rec = $s->get($key) ?? ['hits' => []];
        $hits = array_values(array_filter(
            is_array($rec['hits'] ?? null) ? $rec['hits'] : [],
            static fn ($t) => is_int($t) && $t > $now - $windowSec * 1000
        ));
        if (count($hits) >= $limit) {
            return true;
        }
        $hits[] = $now;
        $s->put($key, ['hits' => $hits]);
        return false;
    }

    /**
     * Peer registration, challenge-response:
     *  1. POST {url, public_key} (ed25519, base64) -> {challenge, expires_ms}
     *  2. POST {url, public_key, challenge, signature} where signature is
     *     base64 ed25519 over "nyx-peer-register:<challenge>:<url>".
     * Registered peers are untrusted until the operator lists the host in
     * NYX_TRUSTED_PEERS (comma-separated) or sets NYX_AUTO_TRUST_PEERS=1.
     * Untrusted peers are recorded but never used for gossip/heal routing.
     */
    public function registerPeer(Request $r): JsonResponse
    {
        if ($this->rateLimited('register', 10, 3600)) {
            return ApiEnvelope::error('rate limited', 429);
        }
        $b = $r->json() ?? [];
        $url = rtrim((string)($b['url'] ?? $b['base'] ?? ''), '/');
        $pubB64 = (string)($b['public_key'] ?? '');
        $pub = base64_decode($pubB64, true);
        if ($url === '' || $pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return ApiEnvelope::error('url and ed25519 public_key required', 422);
        }
        $guard = new SsrfGuard();
        $reason = $guard->checkUrl($url);
        if ($reason !== null) {
            return ApiEnvelope::error('peer url not allowed: ' . $reason, 422);
        }
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
        $s = $this->store();
        $challenge = (string)($b['challenge'] ?? '');
        $signature = base64_decode((string)($b['signature'] ?? ''), true);
        if ($challenge === '' || $signature === false) {
            $challenge = bin2hex(random_bytes(24));
            $expires = ApiEnvelope::nowMs() + 300_000;
            $s->put('federation/challenges/' . hash('sha256', $challenge) . '.json', [
                'url' => $url, 'public_key' => $pubB64, 'expires_ms' => $expires,
            ]);
            return ApiEnvelope::ok(['challenge' => $challenge, 'expires_ms' => $expires,
                'sign' => 'nyx-peer-register:<challenge>:<url>'], 202);
        }
        $rec = $s->get('federation/challenges/' . hash('sha256', $challenge) . '.json');
        if (!is_array($rec) || (int)($rec['expires_ms'] ?? 0) < ApiEnvelope::nowMs()
            || ($rec['url'] ?? '') !== $url || ($rec['public_key'] ?? '') !== $pubB64) {
            return ApiEnvelope::error('invalid or expired challenge', 403);
        }
        $s->delete('federation/challenges/' . hash('sha256', $challenge) . '.json');
        $msg = 'nyx-peer-register:' . $challenge . ':' . $url;
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $msg, $pub)) {
            return ApiEnvelope::error('invalid registration signature', 403);
        }
        $trustedHosts = array_filter(array_map('trim', explode(',', strtolower((string)(getenv('NYX_TRUSTED_PEERS') ?: '')))));
        $trusted = in_array($host, $trustedHosts, true)
            || filter_var(getenv('NYX_AUTO_TRUST_PEERS') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        $nodes = $this->nodes();
        $found = false;
        foreach ($nodes as &$n) {
            if (($n['url'] ?? '') === $url || ($n['host'] ?? '') === $host) {
                if (($n['public_key'] ?? $pubB64) !== $pubB64) {
                    return ApiEnvelope::error('peer key mismatch for existing host', 409);
                }
                $n['url'] = $url; $n['host'] = $host; $n['public_key'] = $pubB64;
                $n['trusted'] = $trusted; $n['updated_ms'] = ApiEnvelope::nowMs();
                $found = true;
                break;
            }
        }
        unset($n);
        if (!$found) {
            if (count($nodes) >= 64) {
                return ApiEnvelope::error('peer registry full', 507);
            }
            $nodes[] = ['url' => $url, 'host' => $host, 'public_key' => $pubB64,
                'trusted' => $trusted, 'added_ms' => ApiEnvelope::nowMs(),
                'status' => 'unverified', 'last_check_ms' => null];
        }
        $s->put('topology/nodes.json', ['nodes' => $nodes, 'updated_ms' => ApiEnvelope::nowMs()]);
        return ApiEnvelope::ok(['registered' => true, 'host' => $host, 'trusted' => $trusted, 'count' => count($nodes)]);
    }

    /** Admin-only peer revocation. */
    public function revokePeer(Request $r): JsonResponse
    {
        $dataRoot = defined('DATA_DIR') ? DATA_DIR : '';
        $admin = new AdminAuthenticator($dataRoot);
        if (!$admin->check((string)($r->header('X-Nyx-Admin-Token') ?? ''))) {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $b = $r->json() ?? [];
        $host = strtolower((string)($b['host'] ?? parse_url((string)($b['url'] ?? ''), PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return ApiEnvelope::error('host required', 422);
        }
        $nodes = array_values(array_filter($this->nodes(), static fn ($n) => ($n['host'] ?? '') !== $host));
        $this->store()->put('topology/nodes.json', ['nodes' => $nodes, 'updated_ms' => ApiEnvelope::nowMs()]);
        return ApiEnvelope::ok(['revoked' => $host, 'count' => count($nodes)]);
    }

    /**
     * Ingest gossiped messages — fail closed: a valid peer signature over
     * "timestamp_ms.nonce.body", fresh timestamp and one-time nonce are
     * always required. A missing federation secret rejects everything.
     */
    public function gossip(Request $r): JsonResponse
    {
        $b = $r->json() ?? [];
        $dataRoot = defined('DATA_DIR') ? DATA_DIR : '';
        $sig = (string)($r->header('X-Nyx-Peer-Sig') ?? ($b['peer_sig'] ?? ''));
        $nonce = (string)($r->header('X-Nyx-Peer-Nonce') ?? ($b['peer_nonce'] ?? ''));
        $tsRaw = $r->header('X-Nyx-Peer-Ts') ?? ($b['peer_ts'] ?? null);
        $ts = is_numeric($tsRaw) ? (int)$tsRaw : null;
        $rawBody = json_encode($b, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $peerAuth = new PeerAuthenticator($dataRoot);
        if (!$peerAuth->verifyRequest((string)$rawBody, $sig !== '' ? $sig : null, $nonce !== '' ? $nonce : null, $ts)) {
            return ApiEnvelope::error('invalid peer signature', 403);
        }

        $messages = $b['messages'] ?? [];
        if (!is_array($messages)) {
            $messages = [];
        }
        if ($messages === [] && !empty($b['id']) && !empty($b['conv_id'])) {
            $messages = [$b];
        }
        $s = $this->store();
        $stored = 0;
        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $convId = preg_replace('/[^a-zA-Z0-9._\\-:]/', '', (string)($msg['conv_id'] ?? '')) ?? '';
            $id = preg_replace('/[^a-zA-Z0-9._\\-:]/', '', (string)($msg['id'] ?? $msg['message_id'] ?? '')) ?? '';
            if ($convId === '' || $id === '') {
                continue;
            }
            // Only allow ciphertext / content_hash — strip spoofable plaintext body on wire
            $safe = [
                'id' => $id,
                'message_id' => $id,
                'conv_id' => $convId,
                'conversation_id' => $convId,
                'sender_id' => (string)($msg['sender_id'] ?? 'federated'),
                'ciphertext' => $msg['ciphertext'] ?? null,
                'content_hash' => $msg['content_hash'] ?? null,
                'signature' => $msg['signature'] ?? null,
                'created_ms' => (int)($msg['created_ms'] ?? ApiEnvelope::nowMs()),
                'e2ee' => !empty($msg['ciphertext']),
                'stored' => true,
                'via' => 'gossip',
            ];
            // Do not accept plaintext over federation
            $safe['body'] = '';
            $path = "messages/{$convId}/{$id}.json";
            if ($s->get($path)) {
                continue;
            }
            $s->put($path, $safe);
            $key = "messages/{$convId}/_index.json";
            $idx = $s->get($key);
            if (!is_array($idx)) {
                $idx = ['ids' => []];
            }
            $ids = is_array($idx['ids'] ?? null) ? $idx['ids'] : [];
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
                $idx['ids'] = array_slice($ids, -5000);
                $idx['updated_ms'] = ApiEnvelope::nowMs();
                $s->put($key, $idx);
            }
            $stored++;
            try { ActivityMeter::make()->record('storage_keep', 1); ActivityMeter::make()->record('message_relay', 1); } catch (\Throwable $e) {}
        }
        $qid = UlidLikeId::generate();
        return ApiEnvelope::ok(['queued' => true, 'id' => $qid, 'stored' => $stored, 'received' => count($messages)]);
    }

    public function heal(Request $r): JsonResponse
    {
        $dataRoot = defined('DATA_DIR') ? DATA_DIR : '';
        $result = (new MeshEngineAdapter('', $dataRoot))->heal();
        $status = ($result['status'] ?? '') === 'unsupported' ? 501 : 200;
        return ApiEnvelope::ok($result + ['time_ms' => ApiEnvelope::nowMs()], $status);
    }
}
