<?php
declare(strict_types=1);
/**
 * Lead routed fixes (mission v0.1.1): MFA pending-session gating,
 * ops/gc admin-only, search membership scoping, group affinity contract.
 * Run: php tests/Security/RoutedFixesTest.php
 */
$tmp = sys_get_temp_dir() . '/nyx_routed_' . uniqid();
mkdir($tmp, 0755, true);
define('DATA_DIR', $tmp);
define('NYX_DATA_DIR', $tmp);
require_once __DIR__ . '/../../vendor/autoload.php';

use Nyx\Core\Http\Request;
use Nyx\Core\Security\Authentication\SessionAuthenticator;
use Nyx\Modules\Administration\Presentation\Http\Controllers\OpsController;
use Nyx\Modules\Conversations\Presentation\Http\Controllers\GroupAffinityController;
use Nyx\Modules\Identity\Presentation\Http\Controllers\IdentityController;
use Nyx\Modules\Search\Presentation\Http\Controllers\SearchController;
use Nyx\Shared\Infrastructure\Http\AuthContext;
use Nyx\Shared\Infrastructure\Storage\FileStore;

$pass = 0;
function check(bool $c, string $m): void
{
    global $pass;
    if (!$c) {
        throw new Exception('FAIL: ' . $m);
    }
    $pass++;
    echo "ok - $m\n";
}
function req(string $path, array $body = [], array $headers = [], array $query = []): Request
{
    return new Request('POST', $path, $query, $body, $headers, []);
}
function dataOf($resp): array
{
    $d = json_decode($resp->content(), true);
    return is_array($d['data'] ?? null) ? $d['data'] : [];
}

$store = new FileStore($tmp);
$mkUser = static function (string $u, bool $totp) use ($store): string {
    $uid = 'uid-' . $u;
    $rec = [
        'user_id' => $uid, 'username' => $u, 'display_name' => $u,
        'password_hash' => password_hash('CorrectHorse9', PASSWORD_DEFAULT),
        'totp_enabled' => $totp, 'totp_secret' => $totp ? 'JBSWY3DPEHPK3PXP' : null,
        'email' => null, 'email_verified' => false, 'secondary_hash' => null,
    ];
    $store->put("identity/usernames/{$u}.json", $rec);
    $store->put("users/{$uid}.json", $rec);
    return $uid;
};
$id = new IdentityController();
$auth = new SessionAuthenticator($store);

// --- MFA pending gating ---
$mkUser('mfauser', true);
$login = dataOf($id->login(req('/api/v3/auth/login', ['username' => 'mfauser', 'password' => 'CorrectHorse9'])));
check(($login['mfaRequired'] ?? false) === true && !empty($login['token']), 'mfa login returns pending token + mfaRequired');
$pending = (string)$login['token'];
$h = ['Authorization' => 'Bearer ' . $pending];
check($auth->requireUser(req('/api/v3/messages/sync', [], $h)) === false, 'pending session rejected on normal endpoint');
check($auth->requireUser(req('/api/v3/auth/mfa/verify', [], $h)) !== false, 'pending session allowed on mfa/verify');
check($auth->requireUser(req('/api/v3/auth/logout', [], $h)) !== false, 'pending session allowed on logout');
$GLOBALS['nyx_auth'] = [];
check(AuthContext::userId(req('/api/v3/messages/sync', [], $h)) === '', 'AuthContext hides pending user on normal endpoint');
$sess = $store->get("sessions/{$pending}.json");
check(!empty($sess['mfa_pending']) && (int)$sess['expires_ms'] - (int)$sess['created_ms'] <= 600000, 'pending session short-lived (<=10 min)');

// --- non-MFA login unaffected ---
$mkUser('plainuser', false);
$login2 = dataOf($id->login(req('/api/v3/auth/login', ['username' => 'plainuser', 'password' => 'CorrectHorse9'])));
$h2 = ['Authorization' => 'Bearer ' . (string)$login2['token']];
check($auth->requireUser(req('/api/v3/messages/sync', [], $h2)) !== false, 'non-MFA session fully valid');
$GLOBALS['nyx_auth'] = [];
check(AuthContext::userId(req('/api/v3/messages/sync', [], $h2)) === 'uid-plainuser', 'AuthContext resolves non-MFA user');

// --- ops/gc admin-only ---
$ops = new OpsController();
check($ops->gc(req('/api/v3/ops/gc', [], $h2))->status() === 401, 'ops/gc rejects regular authenticated user');
file_put_contents($tmp . '/.admin_token', 'test-admin-token');
check($ops->gc(req('/api/v3/ops/gc', [], ['X-Nyx-Admin-Token' => 'wrong']))->status() === 401, 'ops/gc rejects wrong admin token');
check($ops->gc(req('/api/v3/ops/gc', [], ['X-Nyx-Admin-Token' => 'test-admin-token']))->status() === 200, 'ops/gc accepts admin token');

// --- search membership scoping ---
$store->put('spaces/priv1.json', ['id' => 'priv1', 'name' => 'Private', 'is_public' => false]);
$store->put('memberships/priv1/uid-plainuser.json', ['space_id' => 'priv1', 'user_id' => 'uid-plainuser', 'role' => 'member']);
$store->put('messages/priv1/_index.json', ['ids' => ['m1']]);
$store->put('messages/priv1/m1.json', ['id' => 'm1', 'body' => 'needle secret text', 'created_ms' => 1]);
$search = new SearchController();
$GLOBALS['nyx_auth'] = [];
$memberHits = dataOf($search->messages(req('/api/v3/search/messages', [], $h2, ['q' => 'needle'])));
check(count($memberHits['hits'] ?? []) === 1, 'member finds own conversation message');
$mkUser('outsider', false);
$login3 = dataOf($id->login(req('/api/v3/auth/login', ['username' => 'outsider', 'password' => 'CorrectHorse9'])));
$h3 = ['Authorization' => 'Bearer ' . (string)$login3['token']];
$GLOBALS['nyx_auth'] = [];
$outsiderHits = dataOf($search->messages(req('/api/v3/search/messages', [], $h3, ['q' => 'needle'])));
check(count($outsiderHits['hits'] ?? []) === 0, 'non-member gets no private message hits');
$GLOBALS['nyx_auth'] = [];
check($search->messages(req('/api/v3/search/messages', [], [], ['q' => 'needle']))->status() === 401, 'anonymous search rejected');

// --- group affinity contract ---
$store->put('memberships/priv1/uid-outsider.json', ['space_id' => 'priv1', 'user_id' => 'uid-outsider', 'role' => 'member']);
$aff = new GroupAffinityController();
$GLOBALS['nyx_auth'] = [];
$a1 = dataOf($aff->affinity(req('/api/v3/groups/affinity', ['conv_id' => 'priv1'], $h2)))['affinity'] ?? [];
$GLOBALS['nyx_auth'] = [];
$a2 = dataOf($aff->affinity(req('/api/v3/groups/affinity', ['conv_id' => 'priv1'], $h3)))['affinity'] ?? [];
check(!empty($a1['assignment_id']) && $a1['assignment_id'] === $a2['assignment_id'], 'members share same assignment id');
check(($a1['version'] ?? 0) === 1 && ($a2['version'] ?? 0) === 1, 'concurrent-style assigns converge on version 1');
check(!empty($a1['relay_id']) && (int)$a1['expires_ms'] > (int)$a1['created_ms'], 'assignment has relay + expiry');
$mkUser('stranger', false);
$login4 = dataOf($id->login(req('/api/v3/auth/login', ['username' => 'stranger', 'password' => 'CorrectHorse9'])));
$GLOBALS['nyx_auth'] = [];
check($aff->affinity(req('/api/v3/groups/affinity', ['conv_id' => 'priv1'], ['Authorization' => 'Bearer ' . (string)$login4['token']]))->status() === 403, 'non-member affinity forbidden');
// expiry -> renew bumps version, stable id
$rec = $store->get('affinity/priv1.json');
$rec['expires_ms'] = 1;
$store->put('affinity/priv1.json', $rec);
$GLOBALS['nyx_auth'] = [];
$a3 = dataOf($aff->affinity(req('/api/v3/groups/affinity', ['conv_id' => 'priv1'], $h2)))['affinity'] ?? [];
check(($a3['version'] ?? 0) === 2 && $a3['assignment_id'] === $a1['assignment_id'], 'expired assignment renews version, stable id');
// migrate bumps version + status
$GLOBALS['nyx_auth'] = [];
$a4 = dataOf($aff->affinity(req('/api/v3/groups/affinity', ['conv_id' => 'priv1', 'migrate' => true], $h2)))['affinity'] ?? [];
check(($a4['version'] ?? 0) === 3 && ($a4['status'] ?? '') === 'migrated', 'migration bumps version, status migrated');

echo "RoutedFixesTest: {$pass} checks PASS\n";
