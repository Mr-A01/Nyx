<?php
declare(strict_types=1);

/**
 * Regression tests: federation fail-closed signatures, SSRF guard,
 * challenge-response peer registration, truthful health/metrics.
 * Run: php tests/Security/FederationSecurityTest.php
 */

$tmp = sys_get_temp_dir() . '/nyx_fed_sec_' . uniqid();
mkdir($tmp, 0755, true);
define('DATA_DIR', $tmp);
define('NYX_DATA_DIR', $tmp);

if (is_file(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Nyx\\')) {
            $f = __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($f)) {
                require_once $f;
            }
        }
    });
}

use Nyx\Core\Http\Request;
use Nyx\Core\Security\Authentication\PeerAuthenticator;
use Nyx\Core\Security\SsrfGuard;
use Nyx\Modules\Administration\Presentation\Http\Controllers\OpsController;
use Nyx\Modules\Federation\Presentation\Http\Controllers\FederationController;

$pass = 0;
function check(bool $cond, string $msg): void
{
    global $pass;
    if (!$cond) {
        throw new Exception('FAIL: ' . $msg);
    }
    $pass++;
    echo "ok - $msg\n";
}
function req(array $body, array $headers = []): Request
{
    return new Request('POST', '/x', [], $body, $headers, []);
}
function statusOf($resp): int
{
    return $resp->status();
}
function dataOf($resp): array
{
    $d = json_decode($resp->content(), true);
    return is_array($d['data'] ?? null) ? $d['data'] : [];
}

// --- SSRF guard ---
$dns = [
    'good.example' => ['93.184.216.34'],
    'rebind.example' => ['93.184.216.34', '127.0.0.1'],
    'priv.example' => ['10.0.0.5'],
    'v6loop.example' => ['::1'],
    'mapped.example' => ['::ffff:169.254.169.254'],
    'meta.example' => ['169.254.169.254'],
];
$guard = new SsrfGuard(static fn (string $h): array => $dns[$h] ?? []);
check($guard->isSafeUrl('https://good.example/relay'), 'public host allowed');
check(!$guard->isSafeUrl('https://rebind.example/'), 'mixed public/private DNS rejected');
check(!$guard->isSafeUrl('https://priv.example/'), 'private DNS rejected');
check(!$guard->isSafeUrl('https://v6loop.example/'), 'IPv6 loopback rejected');
check(!$guard->isSafeUrl('https://mapped.example/'), 'IPv4-mapped metadata rejected');
check(!$guard->isSafeUrl('http://169.254.169.254/latest/meta-data/'), 'metadata IP rejected');
check(!$guard->isSafeUrl('http://127.0.0.1/'), 'loopback literal rejected');
check(!$guard->isSafeUrl('http://[::1]/'), 'IPv6 loopback literal rejected');
check(!$guard->isSafeUrl('http://[::ffff:10.0.0.1]/'), 'mapped private literal rejected');
check(!$guard->isSafeUrl('https://localhost/'), 'localhost rejected');
check(!$guard->isSafeUrl('https://node.internal/'), '.internal rejected');
check(!$guard->isSafeUrl('file:///etc/passwd'), 'file scheme rejected');
check(!$guard->isSafeUrl('https://user:pass@good.example/'), 'userinfo rejected');
check(!$guard->isSafeUrl('https://unknown.example/'), 'no DNS records rejected');
check($guard->isSafeUrl('http://192.168.1.10:8080/', true), 'private allowed only with explicit flag');
check(!SsrfGuard::isPublicIp('100.64.0.1') && !SsrfGuard::isPublicIp('224.0.0.1')
    && !SsrfGuard::isPublicIp('fe80::1') && !SsrfGuard::isPublicIp('fd00::1')
    && SsrfGuard::isPublicIp('8.8.8.8') && SsrfGuard::isPublicIp('2606:4700:4700::1111'), 'IP classification');

// --- Peer signatures fail closed ---
$auth = new PeerAuthenticator($tmp);
check($auth->configuredSecret() === '', 'no secret configured initially');
$body = '{"messages":[]}';
$now = (int)floor(microtime(true) * 1000);
check(!$auth->verifyRequest($body, 'deadbeef', 'nonce-123456', $now), 'missing secret rejects (no auto-create)');
check(!is_file($tmp . '/.federation_secret'), 'verify path did not create secret');
file_put_contents($tmp . '/.federation_secret', 'test-secret-value');
$nonce = 'nonce-abcdef-1';
$sig = $auth->sign(PeerAuthenticator::canonical($now, $nonce, $body));
check($auth->verifyRequest($body, $sig, $nonce, $now), 'valid signed request accepted');
check(!$auth->verifyRequest($body, $sig, $nonce, $now), 'replay rejected');
check(!$auth->verifyRequest($body, null, 'nonce-abcdef-2', $now), 'unsigned rejected');
check(!$auth->verifyRequest($body, 'bad', 'nonce-abcdef-3', $now), 'invalid signature rejected');
$old = $now - 600_000;
$sigOld = $auth->sign(PeerAuthenticator::canonical($old, 'nonce-abcdef-4', $body));
check(!$auth->verifyRequest($body, $sigOld, 'nonce-abcdef-4', $old), 'expired timestamp rejected');
check(!$auth->verifyRequest($body, $sig, '', $now), 'missing nonce rejected');
check(!$auth->verifyRequest($body, $sig, 'nonce-abcdef-5', null), 'missing timestamp rejected');

// --- Gossip endpoint fail closed ---
$fed = new FederationController();
check(statusOf($fed->gossip(req(['messages' => []]))) === 403, 'unsigned gossip 403');
$gb = ['messages' => []];
$gNonce = 'gossip-nonce-1';
$gSig = $auth->sign(PeerAuthenticator::canonical($now, $gNonce, json_encode($gb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
check(statusOf($fed->gossip(req($gb, ['X-Nyx-Peer-Sig' => $gSig, 'X-Nyx-Peer-Nonce' => $gNonce, 'X-Nyx-Peer-Ts' => (string)$now]))) === 200, 'signed gossip accepted');

// --- Registration challenge-response ---
$kp = sodium_crypto_sign_keypair();
$pub = sodium_crypto_sign_publickey($kp);
$sec = sodium_crypto_sign_secretkey($kp);
$url = 'https://93.184.216.34/relay';
$r1 = $fed->registerPeer(req(['url' => $url, 'public_key' => base64_encode($pub)]));
check(statusOf($r1) === 202, 'registration step 1 returns challenge, does not register');
$challenge = (string)(dataOf($r1)['challenge'] ?? '');
check($challenge !== '' && dataOf($fed->peers(req([])))['count'] === 0, 'peer not registered before proof');
$badSig = sodium_crypto_sign_detached('wrong', $sec);
check(statusOf($fed->registerPeer(req(['url' => $url, 'public_key' => base64_encode($pub),
    'challenge' => $challenge, 'signature' => base64_encode($badSig)]))) === 403, 'bad registration signature rejected');
$r1 = $fed->registerPeer(req(['url' => $url, 'public_key' => base64_encode($pub)]));
$challenge = (string)(dataOf($r1)['challenge'] ?? '');
$sig2 = sodium_crypto_sign_detached('nyx-peer-register:' . $challenge . ':' . $url, $sec);
$r2 = $fed->registerPeer(req(['url' => $url, 'public_key' => base64_encode($pub),
    'challenge' => $challenge, 'signature' => base64_encode($sig2)]));
check(statusOf($r2) === 200 && dataOf($r2)['trusted'] === false, 'proof registers peer as untrusted by default');
check(statusOf($fed->registerPeer(req(['url' => 'http://127.0.0.1/', 'public_key' => base64_encode($pub)]))) === 422, 'SSRF peer URL rejected');
check(statusOf($fed->revokePeer(req(['host' => '93.184.216.34']))) === 401, 'revoke requires admin token');

// --- Health truthfulness ---
$ops = new OpsController();
$h = dataOf($ops->health(req([])));
check(($h['status'] ?? '') === 'ok' && ($h['db_ok'] ?? false) === true && ($h['data_writable'] ?? false) === true, 'health ok when subsystems ok');
check(array_key_exists('active_users', $h) && $h['active_users'] === null, 'active_users null when no sessions dir');
check(!empty($h['relay_id']) && ($h['protocol'] ?? 0) === 3 && !empty($h['time_utc']), 'health contract fields');
mkdir($tmp . '/sessions', 0755, true);
file_put_contents($tmp . '/sessions/t1.json', json_encode(['user_id' => 'u1', 'created_ms' => $now, 'expires_ms' => $now + 999999]));
file_put_contents($tmp . '/sessions/t2.json', json_encode(['user_id' => 'u1', 'created_ms' => $now, 'expires_ms' => $now + 999999]));
file_put_contents($tmp . '/sessions/t3.json', json_encode(['user_id' => 'u2', 'created_ms' => $now - 999999, 'expires_ms' => $now + 999999]));
check(OpsController::activeUsers($tmp) === 1, 'active_users counts distinct recent users only');
$net = dataOf($ops->network(req([])));
foreach ($net['relays'] ?? [] as $row) {
    check($row['uptime_percent'] === null && $row['success_rate'] === null
        && $row['latency_p50'] === null && $row['incidents_30d'] === null, 'no fake relay metrics');
    break;
}
$heal = dataOf($fed->heal(req([])));
check(($heal['status'] ?? '') === 'no_trusted_peers' && ($heal['checked'] ?? -1) === 0, 'heal reports real state, no fake success');

echo "ALL $pass CHECKS PASSED\n";
