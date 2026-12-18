<?php
declare(strict_types=1);

/**
 * Regression test: globalSearch must include message hits.
 *
 * It previously decoded the messages() response via a getContent() method
 * that JsonResponse never had, so the message section was always empty.
 * Response::content() is the real accessor.
 *
 * Run: php tests/Unit/GlobalSearchMessageHitsTest.php
 */

$tmp = sys_get_temp_dir() . '/nyx_global_search_' . uniqid();
mkdir($tmp, 0755, true);
define('DATA_DIR', $tmp);
define('NYX_DATA_DIR', $tmp);

require_once __DIR__ . '/../../vendor/autoload.php';

use Nyx\Core\Http\Request;
use Nyx\Modules\Search\Presentation\Http\Controllers\SearchController;
use Nyx\Shared\Infrastructure\Storage\FileStore;

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new Exception($msg);
    }
    echo "[PASS] {$msg}\n";
}

$store = new FileStore($tmp);
$store->put('messages/conv1/_index.json', ['ids' => ['m1', 'm2']]);
$store->put('messages/conv1/m1.json', [
    'id' => 'm1', 'body' => 'hello searchable world', 'created_ms' => 1000,
]);
$store->put('messages/conv1/m2.json', [
    'id' => 'm2', 'body' => 'unrelated text', 'created_ms' => 2000,
]);

// Message search is membership-scoped: caller must be a conv1 member.
$store->put('spaces/conv1.json', ['id' => 'conv1', 'is_public' => false]);
$store->put('memberships/conv1/uid-searcher.json', ['space_id' => 'conv1', 'user_id' => 'uid-searcher', 'role' => 'member']);
$tok = bin2hex(random_bytes(24));
$store->put("sessions/{$tok}.json", ['token' => $tok, 'user_id' => 'uid-searcher', 'username' => 'searcher', 'expires_ms' => (int)(microtime(true) * 1000) + 3600000]);
$authH = ['Authorization' => 'Bearer ' . $tok];

$search = new SearchController();
$res = $search->globalSearch(new Request('GET', '/api/v3/search/global', ['q' => 'searchable'], [], $authH, []));
$payload = json_decode($res->content(), true);
check(is_array($payload) && ($payload['ok'] ?? false) === true, 'globalSearch returns ok envelope');
$messages = $payload['data']['messages'] ?? null;
check(is_array($messages) && count($messages) === 1, 'globalSearch includes exactly the matching message hit');
check(($messages[0]['id'] ?? '') === 'm1', 'message hit is m1');

$GLOBALS['nyx_auth'] = [];
$res = $search->globalSearch(new Request('GET', '/api/v3/search/global', ['q' => 'nomatchxyz'], [], $authH, []));
$payload = json_decode($res->content(), true);
check(($payload['data']['messages'] ?? null) === [], 'globalSearch with no match returns empty message list');

// Non-member must not see the private hit.
$tok2 = bin2hex(random_bytes(24));
$store->put("sessions/{$tok2}.json", ['token' => $tok2, 'user_id' => 'uid-outsider', 'username' => 'outsider', 'expires_ms' => (int)(microtime(true) * 1000) + 3600000]);
$GLOBALS['nyx_auth'] = [];
$res = $search->globalSearch(new Request('GET', '/api/v3/search/global', ['q' => 'searchable'], [], ['Authorization' => 'Bearer ' . $tok2], []));
$payload = json_decode($res->content(), true);
check(($payload['data']['messages'] ?? null) === [], 'globalSearch hides private hits from non-members');

echo "=== All Global Search Message Hits Tests Passed ===\n";
