<?php
declare(strict_types=1);

/**
 * Regression tests for AUDIT §8 items 3 and 5:
 *  - POST /crypto/keys requires a session; body user_id cannot overwrite
 *    another user's public key; peer-key response carries public_key and
 *    the ecdh_public_key alias.
 *  - Attachment download/get: conversation members may access attachments
 *    belonging to their conversation, non-members may not, owner path is
 *    unchanged, and an existing attachment id cannot be claimed or
 *    overwritten by a different user (meta or upload).
 *
 * Run: php tests/Security/RelayAuthzRegressionTest.php
 */

$tmp = sys_get_temp_dir() . '/nyx_relay_authz_' . uniqid();
mkdir($tmp, 0755, true);
define('DATA_DIR', $tmp);
define('NYX_DATA_DIR', $tmp);

require_once __DIR__ . '/../../vendor/autoload.php';

use Nyx\Core\Http\JsonResponse;
use Nyx\Core\Http\Request;
use Nyx\Modules\Attachments\Presentation\Http\Controllers\AttachmentController;
use Nyx\Modules\Crypto\Presentation\Http\Controllers\CryptoController;
use Nyx\Modules\Messaging\Presentation\Http\Controllers\MessageController;
use Nyx\Shared\Infrastructure\Fs\SafeFs;
use Nyx\Shared\Infrastructure\Storage\FileStore;

echo "=== Running Relay Authz Regression Tests ===\n";

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new Exception($msg);
    }
}

function assertStatus(JsonResponse $res, int $expect, string $msg): void
{
    assertTrue($res->status() === $expect, "{$msg}: expected HTTP {$expect}, got {$res->status()}");
}

/** Decode a JsonResponse body (content is protected; test-only access). */
function bodyOf(JsonResponse $res): array
{
    $prop = new ReflectionProperty($res, 'content');
    $prop->setAccessible(true);
    $decoded = json_decode((string)$prop->getValue($res), true);
    return is_array($decoded) ? $decoded : [];
}

$store = new FileStore($tmp);
$now = (int)floor(microtime(true) * 1000);

/** Create a session for $uid and return its bearer token. */
function sessionFor(FileStore $store, string $uid, int $now): string
{
    $token = bin2hex(random_bytes(24));
    $store->put("sessions/{$token}.json", [
        'token' => $token, 'user_id' => $uid, 'username' => $uid,
        'expires_ms' => $now + 3600000,
    ]);
    return $token;
}

$tokens = [];
foreach (['victim', 'attacker', 'owner', 'member', 'member2', 'outsider'] as $uid) {
    $tokens[$uid] = sessionFor($store, $uid, $now);
}

/**
 * Build a request. AuthContext caches the resolved user in $GLOBALS for
 * the (single-request) process, so clear it before every call here.
 */
function req(string $method, string $path, array $query, array $body, ?string $token): Request
{
    unset($GLOBALS['nyx_auth']);
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $headers = $token !== null ? ['Authorization' => 'Bearer ' . $token] : [];
    return new Request($method, $path, $query, $body, $headers, []);
}

// ---------------------------------------------------------------- crypto
$crypto = new CryptoController();

// Victim publishes their own key.
$res = $crypto->registerKey(req('POST', '/api/v3/crypto/keys', [], [
    'user_id' => 'victim', 'public_key' => 'VICTIM_KEY',
], $tokens['victim']));
assertStatus($res, 200, 'own key publish');
assertTrue(($store->get('crypto/keys/victim.json')['public_key'] ?? '') === 'VICTIM_KEY', 'victim key stored');
echo "[PASS] Authenticated own key publish works.\n";

// Unauthenticated publish naming the victim must be rejected, key intact.
$res = $crypto->registerKey(req('POST', '/api/v3/crypto/keys', [], [
    'user_id' => 'victim', 'public_key' => 'EVIL_KEY',
], null));
assertStatus($res, 401, 'unauthenticated key publish');
assertTrue(($store->get('crypto/keys/victim.json')['public_key'] ?? '') === 'VICTIM_KEY', 'victim key unchanged after unauth publish');
echo "[PASS] Unauthenticated key publish rejected, victim key intact.\n";

// Authenticated attacker naming the victim in the body must not overwrite
// the victim; the key lands under the attacker's own session identity.
$res = $crypto->registerKey(req('POST', '/api/v3/crypto/keys', [], [
    'user_id' => 'victim', 'public_key' => 'EVIL_KEY',
], $tokens['attacker']));
assertStatus($res, 200, 'attacker publish with foreign body user_id');
assertTrue((bodyOf($res)['data']['user_id'] ?? '') === 'attacker', 'publish derives user_id from session');
assertTrue(($store->get('crypto/keys/victim.json')['public_key'] ?? '') === 'VICTIM_KEY', 'victim key unchanged after foreign-body publish');
assertTrue(($store->get('crypto/keys/attacker.json')['public_key'] ?? '') === 'EVIL_KEY', 'attacker key stored under attacker');
echo "[PASS] Foreign body user_id ignored; victim key not overwritten.\n";

// Peer-key response carries public_key plus the ecdh_public_key alias.
$res = $crypto->getKey(req('GET', '/api/v3/crypto/keys', ['user_id' => 'victim'], [], $tokens['attacker']));
assertStatus($res, 200, 'peer key fetch');
$data = bodyOf($res)['data'] ?? [];
assertTrue(($data['public_key'] ?? '') === 'VICTIM_KEY', 'peer key public_key present');
assertTrue(($data['ecdh_public_key'] ?? '') === 'VICTIM_KEY', 'peer key ecdh_public_key alias present');
echo "[PASS] Peer key response includes public_key and ecdh_public_key alias.\n";

// Own rotation still works.
$res = $crypto->registerKey(req('POST', '/api/v3/crypto/keys', [], [
    'public_key' => 'VICTIM_KEY_2',
], $tokens['victim']));
assertStatus($res, 200, 'own key rotation');
assertTrue(($store->get('crypto/keys/victim.json')['public_key'] ?? '') === 'VICTIM_KEY_2', 'rotated key stored');
echo "[PASS] Own key rotation works.\n";

// ------------------------------------------------------------ attachments
$att = new AttachmentController();

// conv1: owner + member. conv2: outsider + member2.
foreach ([['conv1', 'owner'], ['conv1', 'member'], ['conv2', 'outsider'], ['conv2', 'member2']] as [$cid, $uid]) {
    $store->put("memberships/{$cid}/{$uid}.json", [
        'space_id' => $cid, 'user_id' => $uid, 'role' => 'member', 'joined_ms' => $now,
    ]);
}

// Owner uploads att1; a legacy message (pre-link) in conv1 references it.
$res = $att->upload(req('POST', '/api/v3/attachments/upload', [], [
    'id' => 'att1', 'name' => 'a.txt', 'mime' => 'text/plain',
    'data' => base64_encode('hello-members'),
], $tokens['owner']));
assertStatus($res, 200, 'owner upload');
$store->put('messages/conv1/msg1.json', [
    'id' => 'msg1', 'conv_id' => 'conv1', 'sender_id' => 'owner',
    'attachments' => [['id' => 'att1', 'name' => 'a.txt']], 'created_ms' => $now,
]);

// Member (not uploader) may get/download; owner unchanged; outsider denied.
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att1', 'include_data' => '1'], [], $tokens['member']));
assertStatus($res, 200, 'member attachment get');
assertTrue(base64_decode((string)(bodyOf($res)['data']['data_base64'] ?? '')) === 'hello-members', 'member receives blob');
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att1'], [], $tokens['owner']));
assertStatus($res, 200, 'owner attachment get');
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att1'], [], $tokens['outsider']));
assertStatus($res, 403, 'non-member attachment get');
$res = $att->download(req('GET', '/api/v3/attachments/download', ['id' => 'att1'], [], $tokens['outsider']));
assertStatus($res, 403, 'non-member attachment download');
$res = $att->download(req('GET', '/api/v3/attachments/download', ['id' => 'att1'], [], null));
assertStatus($res, 403, 'unauthenticated attachment download');
echo "[PASS] Conversation member can access attachment; non-member/anon denied; owner unchanged.\n";

// Member download returns the actual bytes (subprocess: success path exits).
$runner = $tmp . '/download_runner.php';
file_put_contents($runner, '<?php define("DATA_DIR", ' . var_export($tmp, true) . ');'
    . ' require ' . var_export(__DIR__ . '/../../vendor/autoload.php', true) . ';'
    . ' $r = new Nyx\Core\Http\Request("GET", "/api/v3/attachments/download", ["id" => "att1"], [],'
    . ' ["Authorization" => "Bearer " . ' . var_export($tokens['member'], true) . '], []);'
    . ' (new Nyx\Modules\Attachments\Presentation\Http\Controllers\AttachmentController())->download($r);');
// Array-command proc_open: fixed argv [PHP_BINARY, generated runner],
// no shell, no user input; subprocess needed because download() exits.
// nosemgrep: php.lang.security.exec-use.exec-use
$proc = proc_open( // nosemgrep: php.lang.security.exec-use.exec-use
    [PHP_BINARY, $runner],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);
$stdout = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
if (is_resource($proc)) {
    fclose($pipes[1]);
    fclose($pipes[2]);
}
$code = is_resource($proc) ? proc_close($proc) : 1;
assertTrue($code === 0 && $stdout === 'hello-members', 'member download streams blob');
echo "[PASS] Member attachment download streams the blob.\n";

// Send path links the attachment to the conversation: even with the
// message record gone, the explicit link grants members access.
$res = $att->upload(req('POST', '/api/v3/attachments/upload', [], [
    'id' => 'att2', 'name' => 'b.txt', 'mime' => 'text/plain',
    'data' => base64_encode('linked-bytes'),
], $tokens['owner']));
assertStatus($res, 200, 'owner upload att2');
$messages = new MessageController();
$res = $messages->send(req('POST', '/api/v3/messages/send', [], [
    'conv_id' => 'conv1', 'body' => 'see attached', 'insecure_ok' => true,
    'attachments' => [['id' => 'att2', 'name' => 'b.txt']],
], $tokens['owner']));
assertStatus($res, 200, 'owner send with attachment');
$linked = $store->get('attachments/att2.json')['conversation_ids'] ?? [];
assertTrue(in_array('conv1', $linked, true), 'send links attachment to conversation');
foreach (glob($tmp . '/messages/conv1/*.json') ?: [] as $f) {
    if (basename($f) !== 'msg1.json') {
        SafeFs::unlinkUnder($tmp, $f);
    }
}
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att2'], [], $tokens['member']));
assertStatus($res, 200, 'member access via explicit link');
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att2'], [], $tokens['outsider']));
assertStatus($res, 403, 'non-member denied despite link');
echo "[PASS] Message send links attachment; members gain access, non-members do not.\n";

// Referencing someone else's attachment in your own message must not
// share it with your conversation.
$res = $messages->send(req('POST', '/api/v3/messages/send', [], [
    'conv_id' => 'conv2', 'body' => 'forged reference', 'insecure_ok' => true,
    'attachments' => [['id' => 'att1', 'name' => 'a.txt']],
], $tokens['outsider']));
assertStatus($res, 200, 'outsider send with forged attachment reference');
$linked = $store->get('attachments/att1.json')['conversation_ids'] ?? [];
assertTrue(!in_array('conv2', $linked, true), 'forged reference does not link attachment');
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att1'], [], $tokens['member2']));
assertStatus($res, 403, 'forged reference grants no access');
echo "[PASS] Forged attachment reference grants no access.\n";

// Client-chosen id overwrite protection (upload and meta), owner re-upload ok.
$hashBefore = $store->get('attachments/att1.json')['hash'] ?? '';
$res = $att->upload(req('POST', '/api/v3/attachments/upload', [], [
    'id' => 'att1', 'name' => 'evil.txt', 'data' => base64_encode('pwned'),
], $tokens['outsider']));
assertStatus($res, 403, 'foreign upload reusing attachment id');
$res = $att->meta(req('POST', '/api/v3/attachments/meta', [], [
    'id' => 'att1', 'name' => 'evil.txt',
], $tokens['outsider']));
assertStatus($res, 403, 'foreign meta reusing attachment id');
$metaAfter = $store->get('attachments/att1.json') ?? [];
assertTrue(($metaAfter['user_id'] ?? '') === 'owner', 'attachment owner unchanged after claim attempts');
assertTrue(($metaAfter['hash'] ?? '') === $hashBefore, 'attachment blob unchanged after claim attempts');
$res = $att->upload(req('POST', '/api/v3/attachments/upload', [], [
    'id' => 'att1', 'name' => 'a.txt', 'mime' => 'text/plain',
    'data' => base64_encode('hello-members-v2'),
], $tokens['owner']));
assertStatus($res, 200, 'owner re-upload of own attachment id');
echo "[PASS] Existing attachment id cannot be claimed/overwritten by another user.\n";

// Unauthenticated upload/meta rejected at the controller too.
$res = $att->upload(req('POST', '/api/v3/attachments/upload', [], [
    'id' => 'att3', 'data' => base64_encode('x'),
], null));
assertStatus($res, 401, 'unauthenticated upload');
$res = $att->meta(req('POST', '/api/v3/attachments/meta', [], ['id' => 'att3'], null));
assertStatus($res, 401, 'unauthenticated meta');
echo "[PASS] Unauthenticated attachment upload/meta rejected.\n";

// Legacy ownerless attachment: knowing the id is not enough, and
// referencing it in your own message must not self-link it.
$store->put('attachments/att-legacy.json', [
    'id' => 'att-legacy', 'name' => 'legacy.txt', 'mime' => 'text/plain',
    'user_id' => '', 'created_ms' => $now,
]);
@mkdir($tmp . '/attachments/blobs', 0755, true);
file_put_contents($tmp . '/attachments/blobs/att-legacy.bin', 'legacy-bytes');
$res = $att->download(req('GET', '/api/v3/attachments/download', ['id' => 'att-legacy'], [], $tokens['outsider']));
assertStatus($res, 403, 'ownerless download by arbitrary authenticated user');
$res = $messages->send(req('POST', '/api/v3/messages/send', [], [
    'conv_id' => 'conv2', 'body' => 'claim legacy', 'insecure_ok' => true,
    'attachments' => [['id' => 'att-legacy', 'name' => 'legacy.txt']],
], $tokens['outsider']));
assertStatus($res, 200, 'outsider send referencing ownerless attachment');
$linked = $store->get('attachments/att-legacy.json')['conversation_ids'] ?? [];
assertTrue(!in_array('conv2', $linked, true), 'ownerless attachment is not self-linked');
$res = $att->download(req('GET', '/api/v3/attachments/download', ['id' => 'att-legacy'], [], $tokens['member2']));
assertStatus($res, 403, 'ownerless download after self-link attempt');
// But an explicit pre-existing conversation link still grants members access.
$legacyMeta = $store->get('attachments/att-legacy.json');
$legacyMeta['conversation_ids'] = ['conv1'];
$store->put('attachments/att-legacy.json', $legacyMeta);
$res = $att->get(req('GET', '/api/v3/attachments/get', ['id' => 'att-legacy'], [], $tokens['member']));
assertStatus($res, 200, 'ownerless access via explicit conversation link');
echo "[PASS] Ownerless legacy attachment: no arbitrary download, no self-link; explicit link still works.\n";

// Cleanup.
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $f) {
    if ($f->isDir()) {
        @rmdir($f->getPathname());
    } else {
        SafeFs::unlinkUnder($tmp, $f->getPathname());
    }
}
@rmdir($tmp);
echo "=== All Relay Authz Regression Tests Passed Successfully ===\n";
