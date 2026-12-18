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

$search = new SearchController();
$res = $search->globalSearch(new Request('GET', '/api/v3/search/global', ['q' => 'searchable'], [], [], []));
$payload = json_decode($res->content(), true);
check(is_array($payload) && ($payload['ok'] ?? false) === true, 'globalSearch returns ok envelope');
$messages = $payload['data']['messages'] ?? null;
check(is_array($messages) && count($messages) === 1, 'globalSearch includes exactly the matching message hit');
check(($messages[0]['id'] ?? '') === 'm1', 'message hit is m1');

$res = $search->globalSearch(new Request('GET', '/api/v3/search/global', ['q' => 'nomatchxyz'], [], [], []));
$payload = json_decode($res->content(), true);
check(($payload['data']['messages'] ?? null) === [], 'globalSearch with no match returns empty message list');

echo "=== All Global Search Message Hits Tests Passed ===\n";
