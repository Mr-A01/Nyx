<?php
declare(strict_types=1);
namespace Nyx\Modules\Attachments\Presentation\Http\Controllers;
use Nyx\Core\Http\Request; use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\IdGenerator\UlidLikeId;
use Nyx\Shared\Infrastructure\Storage\FileStore;
use Nyx\Shared\Infrastructure\Http\AuthContext;
use Nyx\Shared\Infrastructure\Messaging\AccessGuard;

final class AttachmentController {
    private function store(): FileStore {
        return new FileStore(defined('DATA_DIR') ? DATA_DIR : '');
    }
    private function blobDir(): string {
        $dir = (defined('DATA_DIR') ? DATA_DIR : '') . '/attachments/blobs';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        return $dir;
    }
    private function host(): string {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    private function urlFor(string $id): string {
        return $this->host() . '/nyx/api/v3/attachments/download?id=' . rawurlencode($id);
    }
    private function saveBlob(string $id, string $raw, array $metaIn = []): array {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id);
        $path = $this->blobDir() . '/' . $safe . '.bin';
        file_put_contents($path, $raw);
        $s = $this->store();
        $meta = $s->get("attachments/{$id}.json") ?? ['id' => $id];
        $meta = array_merge($meta, $metaIn);
        $meta['id'] = $id;
        $meta['size'] = strlen($raw);
        $meta['hash'] = hash('sha256', $raw);
        $meta['blob_path'] = "attachments/blobs/{$safe}.bin";
        $meta['uploaded_ms'] = ApiEnvelope::nowMs();
        $s->put("attachments/{$id}.json", $meta);
        return $meta;
    }

    /** Client-chosen id, or a generated one; null when malformed. */
    private function requestedId(array $b): ?string {
        $raw = $b['id'] ?? null;
        if ($raw === null || $raw === '') return UlidLikeId::generate('att');
        if (!is_string($raw) && !is_int($raw)) return null;
        $id = (string)$raw;
        return preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $id) === 1 ? $id : null;
    }

    /**
     * An existing attachment id may only be (re)written by its owner.
     * Without this, any authenticated user could claim/overwrite another
     * user's attachment by reusing its id in meta/upload.
     */
    private function claimError(?array $existing, string $uid): ?JsonResponse {
        if (!is_array($existing)) return null;
        $owner = strtolower((string)($existing['user_id'] ?? ''));
        if ($owner !== '' && $owner === strtolower($uid)) return null;
        return ApiEnvelope::error('forbidden', 403);
    }

    /** Conversation ids this attachment is explicitly linked to. */
    private function linkedConversations(array $meta): array {
        $out = [];
        $candidates = [];
        if (is_array($meta['conversation_ids'] ?? null)) $candidates = $meta['conversation_ids'];
        foreach (['conv_id', 'conversation_id', 'space_id'] as $k) {
            if (isset($meta[$k])) $candidates[] = $meta[$k];
        }
        foreach ($candidates as $cid) {
            if (!is_string($cid) && !is_int($cid)) continue;
            $cid = (string)$cid;
            if (preg_match('/^[A-Za-z0-9._\-]{1,160}$/', $cid) === 1 && !in_array($cid, $out, true)) {
                $out[] = $cid;
            }
        }
        return $out;
    }

    /** Attachment ids referenced by a message's attachments list. */
    private static function referencedIds(mixed $attachments): array {
        $out = [];
        if (!is_array($attachments)) return $out;
        foreach ($attachments as $a) {
            if (is_string($a) && $a !== '') {
                $out[] = $a;
                continue;
            }
            if (!is_array($a)) continue;
            foreach (['id', 'serverId', 'attachment_id'] as $k) {
                if (!empty($a[$k]) && (is_string($a[$k]) || is_int($a[$k]))) $out[] = (string)$a[$k];
            }
            $url = (string)($a['url'] ?? '');
            if ($url !== '' && preg_match('/[?&]id=([A-Za-z0-9_\-]+)/', $url, $m) === 1) $out[] = $m[1];
        }
        return array_values(array_unique($out));
    }

    /**
     * Legacy linkage: a message in $convId references this attachment.
     * Only the owner's own message (or a forward, whose sender already had
     * read access to the source) grants access — referencing someone
     * else's attachment id in your own message must not share it.
     */
    private function messageReferences(string $convId, string $attId, string $owner): bool {
        $dir = $this->store()->root() . '/messages/' . $convId;
        if (!is_dir($dir)) return false;
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            if (str_contains(basename($f), '_index')) continue;
            $msg = json_decode((string)@file_get_contents($f), true);
            if (!is_array($msg)) continue;
            if (!in_array($attId, self::referencedIds($msg['attachments'] ?? null), true)) continue;
            $sender = strtolower((string)($msg['sender_id'] ?? ''));
            if (($owner !== '' && $sender === $owner) || !empty($msg['forwarded_from'])) return true;
        }
        return false;
    }

    /**
     * Owner, public flag, or a member of a conversation the attachment
     * belongs to (explicit link, or a legacy message reference).
     * Legacy ownerless records (no user_id) are NOT downloadable by
     * arbitrary authenticated users who learn the id; only an explicit
     * conversation link (or the public flag) grants access to those.
     */
    private function canAccess(array $meta, string $uid, string $convHint = ''): bool {
        if (!empty($meta['public'])) return true;
        if ($uid === '') return false;
        $owner = strtolower((string)($meta['user_id'] ?? ''));
        if ($owner !== '' && $owner === strtolower($uid)) return true;
        $attId = (string)($meta['id'] ?? '');
        if ($attId === '') return false;
        $guard = new AccessGuard($this->store());
        foreach ($this->linkedConversations($meta) as $cid) {
            if ($guard->isMember($cid, $uid)) return true;
        }
        $candidates = [];
        if ($convHint !== '' && preg_match('/^[A-Za-z0-9._\-]{1,160}$/', $convHint) === 1) {
            $candidates[] = $convHint;
        }
        $root = $this->store()->root() . '/memberships';
        foreach (array_unique([$uid, strtolower($uid)]) as $u) {
            if (preg_match('/^[A-Za-z0-9._@+\-=]+$/', $u) !== 1) continue;
            foreach (glob($root . '/*/' . $u . '.json') ?: [] as $f) {
                $candidates[] = basename(dirname($f));
            }
        }
        foreach (array_unique($candidates) as $cid) {
            if ($guard->isMember($cid, $uid) && $this->messageReferences($cid, $attId, $owner)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Link an attachment to a conversation it was sent/forwarded into, so
     * members (not only the uploader) can download it. Only the owner may
     * link via send; a forwarder may link because forward() already
     * verified read access to the source conversation.
     */
    public static function linkMessageAttachments(mixed $attachments, string $convId, string $actorId, bool $viaForward = false): void {
        if (preg_match('/^[A-Za-z0-9._\-]{1,160}$/', $convId) !== 1 || $actorId === '') return;
        $store = new FileStore(defined('DATA_DIR') ? DATA_DIR : '');
        foreach (self::referencedIds($attachments) as $attId) {
            if (preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $attId) !== 1) continue;
            $meta = $store->get("attachments/{$attId}.json");
            if (!is_array($meta)) continue;
            $owner = strtolower((string)($meta['user_id'] ?? ''));
            if (!$viaForward && $owner !== strtolower($actorId)) continue; // ownerless: no self-link
            $linked = is_array($meta['conversation_ids'] ?? null) ? $meta['conversation_ids'] : [];
            if (!in_array($convId, $linked, true)) $linked[] = $convId;
            $meta['conversation_ids'] = $linked;
            if (empty($meta['conv_id'])) $meta['conv_id'] = $convId;
            if (empty($meta['conversation_id'])) $meta['conversation_id'] = $convId;
            $store->put("attachments/{$attId}.json", $meta);
        }
    }

    /** Link at upload/meta time when the client names its conversation. */
    private function linkIfMember(string $attId, array $b, string $uid): void {
        $cid = (string)($b['conv_id'] ?? $b['conversation_id'] ?? '');
        if ($cid === '') return;
        if ((new AccessGuard($this->store()))->isMember($cid, $uid)) {
            self::linkMessageAttachments([['id' => $attId]], $cid, $uid);
        }
    }

    public function meta(Request $r): JsonResponse {
        $b = $r->json() ?? [];
        $uid = AuthContext::userId($r, $b);
        if ($uid === '') {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $id = $this->requestedId($b);
        if ($id === null) {
            return ApiEnvelope::error('invalid id', 422);
        }
        $existing = $this->store()->get("attachments/{$id}.json");
        $claim = $this->claimError($existing, $uid);
        if ($claim !== null) return $claim;
        $rec = [
            'id' => $id,
            'name' => (string)($b['name'] ?? 'file'),
            'mime' => (string)($b['mime'] ?? 'application/octet-stream'),
            'size' => (int)($b['size'] ?? 0),
            'hash' => (string)($b['hash'] ?? ''),
            'user_id' => $uid,
            'encrypted' => !empty($b['encrypted']),
            'created_ms' => ApiEnvelope::nowMs(),
            'url' => $this->urlFor($id),
        ];
        if (is_array($existing)) {
            // Owner re-declaring meta must not drop blob/link state.
            $rec = array_merge($existing, $rec);
            if (!empty($existing['blob_path'])) $rec['blob_path'] = $existing['blob_path'];
            if (($rec['hash'] ?? '') === '' && !empty($existing['hash'])) $rec['hash'] = $existing['hash'];
            if (($rec['size'] ?? 0) === 0 && !empty($existing['size'])) $rec['size'] = $existing['size'];
            if (!empty($existing['created_ms'])) $rec['created_ms'] = $existing['created_ms'];
        }
        $this->store()->put("attachments/{$id}.json", $rec);
        $this->linkIfMember($id, $b, $uid);
        return ApiEnvelope::ok($rec);
    }

    public function init(Request $r): JsonResponse {
        // alias for clients that call /attachments/init
        return $this->meta($r);
    }
    public function upload(Request $r): JsonResponse {
        $b = $r->json() ?? [];
        $uid = AuthContext::userId($r, $b);
        if ($uid === '') {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $id = $this->requestedId($b);
        if ($id === null) return ApiEnvelope::error('invalid id', 422);
        $claim = $this->claimError($this->store()->get("attachments/{$id}.json"), $uid);
        if ($claim !== null) return $claim;
        $raw = null;
        $name = (string)($b['name'] ?? 'file');
        $mime = (string)($b['mime'] ?? 'application/octet-stream');

        // Multipart FormData (browser XHR) — preferred path for small files
        if (!empty($_FILES) && is_array($_FILES)) {
            $file = $_FILES['file'] ?? $_FILES['attachment'] ?? null;
            if ($file === null) {
                $first = reset($_FILES);
                if (is_array($first)) $file = $first;
            }
            if (is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp = (string)($file['tmp_name'] ?? '');
                if ($tmp !== '' && is_uploaded_file($tmp)) {
                    $raw = (string)file_get_contents($tmp);
                    if ($name === 'file' && !empty($file['name'])) $name = (string)$file['name'];
                    if ($mime === 'application/octet-stream' && !empty($file['type'])) $mime = (string)$file['type'];
                }
            }
        }

        // JSON base64 fallback
        if ($raw === null) {
            $b64 = (string)($b['data'] ?? $b['data_base64'] ?? $b['base64'] ?? $b['content'] ?? '');
            if ($b64 === '') return ApiEnvelope::error('data (base64) or multipart file required', 422);
            if (str_contains($b64, ',')) $b64 = substr($b64, strpos($b64, ',') + 1);
            $decoded = base64_decode($b64, true);
            if ($decoded === false) return ApiEnvelope::error('invalid base64', 422);
            $raw = $decoded;
        }

        if (strlen($raw) > 12 * 1024 * 1024) return ApiEnvelope::error('blob too large (max 12MB)', 413);
        $meta = $this->saveBlob($id, $raw, [
            'name' => $name,
            'mime' => $mime,
            'user_id' => $uid,
            'encrypted' => !empty($b['encrypted']),
            'is_voice' => !empty($b['is_voice']) || !empty($b['isVoice']),
        ]);
        $this->linkIfMember($id, $b, $uid);
        return ApiEnvelope::ok([
            'id' => $id, 'size' => $meta['size'], 'hash' => $meta['hash'],
            'stored' => true, 'url' => $this->urlFor($id), 'host' => $this->host() . '/nyx',
            'mime' => $meta['mime'] ?? $mime, 'name' => $meta['name'] ?? $name,
        ]);
    }

    /** Alias for legacy client POST /api/v3/uploads */
    public function uploadLegacy(Request $r): JsonResponse {
        return $this->upload($r);
    }

    /** Raw binary body POST /api/v3/uploads/raw */
    public function uploadRaw(Request $r): JsonResponse {
        $uid = AuthContext::userId($r);
        if ($uid === '') {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $id = UlidLikeId::generate('att');
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') return ApiEnvelope::error('empty body', 422);
        if (strlen($raw) > 12 * 1024 * 1024) return ApiEnvelope::error('blob too large (max 12MB)', 413);
        $name = (string)($_SERVER['HTTP_X_NYX_FILENAME'] ?? 'file');
        $mime = (string)($_SERVER['HTTP_X_NYX_MIME'] ?? ($_SERVER['CONTENT_TYPE'] ?? 'application/octet-stream'));
        $mime = explode(';', $mime)[0];
        $isVoice = !empty($_SERVER['HTTP_X_NYX_IS_VOICE']);
        $meta = $this->saveBlob($id, $raw, [
            'name' => $name, 'mime' => $mime, 'is_voice' => $isVoice, 'encrypted' => false, 'user_id' => $uid,
        ]);
        return ApiEnvelope::ok([
            'id' => $id, 'size' => $meta['size'], 'hash' => $meta['hash'],
            'stored' => true, 'url' => $this->urlFor($id), 'host' => $this->host() . '/nyx',
            'mime' => $mime, 'name' => $name, 'isVoice' => $isVoice,
        ]);
    }

    public function get(Request $r): JsonResponse {
        $uid = AuthContext::userId($r);
        if ($uid === '') {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $id = (string)($r->query('id') ?? (($r->json() ?? [])['id'] ?? ''));
        if ($id === '') {
            return ApiEnvelope::error('id required', 422);
        }
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id) ?: '';
        if ($safe === '' || $safe !== $id) {
            return ApiEnvelope::error('invalid id', 422);
        }
        $meta = $this->store()->get("attachments/{$id}.json");
        if (!is_array($meta)) {
            return ApiEnvelope::error('not found', 404);
        }
        $convHint = (string)($r->query('conv_id') ?? $r->query('conversation_id') ?? '');
        if (!$this->canAccess($meta, $uid, $convHint)) {
            return ApiEnvelope::error('forbidden', 403);
        }
        $include = ($r->query('include_data') ?? '') === '1';
        if ($include) {
            $blob = $this->blobDir() . '/' . $safe . '.bin';
            if (is_file($blob)) {
                $meta['data_base64'] = base64_encode((string)file_get_contents($blob));
            }
        }
        $out = $meta;
        unset($out['blob_path']);
        $out['url'] = $this->urlFor($id);
        return ApiEnvelope::ok($out);
    }

    public function download(Request $r): JsonResponse {
        $id = (string)($r->query('id') ?? '');
        if ($id === '') {
            return ApiEnvelope::error('id required', 422);
        }
        $uid = AuthContext::userId($r);
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id) ?: '';
        if ($safe === '' || $safe !== $id) {
            return ApiEnvelope::error('invalid id', 422);
        }
        $meta = $this->store()->get("attachments/{$id}.json");
        if (!is_array($meta)) {
            return ApiEnvelope::error('not found', 404);
        }
        // Owner, public, or conversation member (ownerless legacy records
        // need an explicit conversation link; see canAccess).
        $convHint = (string)($r->query('conv_id') ?? $r->query('conversation_id') ?? '');
        if (!$this->canAccess($meta, $uid, $convHint)) {
            return ApiEnvelope::error('forbidden', 403);
        }
        $blob = $this->blobDir() . '/' . $safe . '.bin';
        if (!is_file($blob)) {
            return ApiEnvelope::error('blob not found', 404);
        }
        $mime = (string)($meta['mime'] ?? 'application/octet-stream');
        $name = (string)($meta['name'] ?? ($safe . '.bin'));
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($blob));
        header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
        header('Cache-Control: private, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        readfile($blob);
        exit;
    }
}