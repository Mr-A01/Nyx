<?php
declare(strict_types=1);

namespace Nyx\Modules\Conversations\Presentation\Http\Controllers;

use Nyx\Core\Http\JsonResponse;
use Nyx\Core\Http\Request;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Http\AuthContext;
use Nyx\Shared\Infrastructure\Messaging\AccessGuard;
use Nyx\Shared\Infrastructure\Storage\FileStore;

/**
 * Group-to-relay affinity — FOUNDATION (capability group-affinity-v1).
 *
 * Backend-controlled assignment contract: the relay that hosts a group
 * records ONE assignment per group (stable id, version, expiry) and every
 * member reads the same record, so members are not split by independent
 * per-device relay selection. Assignment creation/renewal/migration is
 * serialised with a file lock, so concurrent member requests converge on a
 * single record instead of racing.
 *
 * Honest limit: this is the assignment contract + storage, not a full
 * cross-relay guarantee. Message routing still happens on the hosting
 * relay; coordinated migration of group state between relays and conflict
 * resolution across relays are future work and are NOT claimed here.
 */
final class GroupAffinityController
{
    private const TTL_MS = 604800000; // 7 days

    private function store(): FileStore
    {
        $root = defined('DATA_DIR') ? DATA_DIR : (defined('NYX_DATA_DIR') ? NYX_DATA_DIR : '');
        return new FileStore($root);
    }

    private function relayId(): string
    {
        $id = trim((string)(getenv('NYX_RELAY_ID') ?: ''));
        if ($id !== '') {
            return $id;
        }
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return 'nyx-' . substr(hash('sha256', $host !== '' ? $host : 'relay'), 0, 16);
    }

    /**
     * POST /api/v3/groups/affinity {conv_id, migrate?:bool}
     * Members only. Returns the group's current assignment, creating or
     * renewing it when missing/expired. migrate=true (relay failure) bumps
     * the version and reassigns to this relay; assignment_id stays stable.
     */
    public function affinity(Request $r): JsonResponse
    {
        $uid = AuthContext::userId($r);
        if ($uid === '') {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $b = $r->json() ?? [];
        $convId = trim((string)($b['conv_id'] ?? $b['group_id'] ?? ''));
        if ($convId === '' || !preg_match('/^[A-Za-z0-9._-]{1,128}$/', $convId)) {
            return ApiEnvelope::error('conv_id required', 422);
        }
        $store = $this->store();
        $guard = new AccessGuard($store);
        if (!$guard->isMember($convId, $uid)) {
            return ApiEnvelope::error('forbidden', 403);
        }
        $migrate = !empty($b['migrate']);

        // Serialise assignment writes per group (concurrent members converge).
        $lockDir = $store->root() . '/affinity';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }
        $lockFh = @fopen($lockDir . '/' . hash('sha256', $convId) . '.lock', 'c');
        if ($lockFh !== false) {
            flock($lockFh, LOCK_EX);
        }
        try {
            $key = "affinity/{$convId}.json";
            $now = ApiEnvelope::nowMs();
            $rec = $store->get($key);
            $valid = is_array($rec) && (int)($rec['expires_ms'] ?? 0) > $now;
            if (!$valid || $migrate) {
                $version = is_array($rec) ? (int)($rec['version'] ?? 0) + 1 : 1;
                $rec = [
                    'assignment_id' => 'ga_' . substr(hash('sha256', 'nyx-group-affinity:' . $convId), 0, 24),
                    'conv_id' => $convId,
                    'relay_id' => $this->relayId(),
                    'relay_url' => trim((string)(getenv('NYX_PUBLIC_URL') ?: '')) ?: null,
                    'version' => $version,
                    'status' => $migrate && $version > 1 ? 'migrated' : 'active',
                    'created_ms' => is_array($rec) && isset($rec['created_ms']) ? (int)$rec['created_ms'] : $now,
                    'updated_ms' => $now,
                    'expires_ms' => $now + self::TTL_MS,
                ];
                $store->put($key, $rec);
            }
        } finally {
            if ($lockFh !== false) {
                flock($lockFh, LOCK_UN);
                fclose($lockFh);
            }
        }
        return ApiEnvelope::ok(['affinity' => $rec, 'capability' => 'group-affinity-v1']);
    }
}
