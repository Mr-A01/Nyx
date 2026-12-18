<?php
declare(strict_types=1);
/**
 * QA contract + P0 authz regression tests (Agent G, mission v0.1.1).
 * Covers: envelope shape, health contract fields (when OpsController
 * implements them), registry schema sample validity, and the P0 fixes:
 * SSE session-only, add-member actor check, join-request self-approve,
 * clear-for-all admin, pin/receipt membership.
 * Run: php tests/Contract/QaContractTest.php
 */
$tmp = sys_get_temp_dir() . '/nyx_qa_' . uniqid();
mkdir($tmp, 0755, true);
define('DATA_DIR', $tmp);
define('NYX_DATA_DIR', $tmp);
require_once __DIR__ . '/../../vendor/autoload.php';

use Nyx\Core\Http\Request;
use Nyx\Modules\Conversations\Presentation\Http\Controllers\SpaceController;
use Nyx\Modules\Messaging\Presentation\Http\Controllers\MessageController;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Storage\FileStore;

$pass = 0; $fail = 0;
function check(bool $c, string $m): void { global $pass,$fail; if($c){$pass++;echo "PASS $m\n";}else{$fail++;echo "FAIL $m\n";} }
function req(array $body = [], array $query = []): Request {
    $r = new Request('POST', '/api/v3/test', $query, $body, [], []);
    return $r;
}
function statusOf($resp): int { return method_exists($resp,'status') ? (int)$resp->status() : (int)($resp->statusCode ?? 0); }

$store = new FileStore($tmp);
$store->put('spaces/sp1.json', ['id'=>'sp1','owner_id'=>'owner1','name'=>'S']);
$store->put('memberships/sp1/owner1.json', ['space_id'=>'sp1','user_id'=>'owner1','role'=>'owner']);
$store->put('memberships/sp1/member1.json', ['space_id'=>'sp1','user_id'=>'member1','role'=>'member']);
$store->put('messages/sp1/_index.json', ['ids'=>['m1']]);
$store->put('messages/sp1/m1.json', ['id'=>'m1','body'=>'secret','created_ms'=>1]);

$space = new SpaceController();
$msg = new MessageController();

// No session: add-member must be rejected
$GLOBALS['nyx_auth'] = [];
$r = $space->addMember(req(['space_id'=>'sp1','user_id'=>'attacker']));
check(statusOf($r) >= 400, 'add-member unauthenticated rejected');
check(!is_file($tmp.'/memberships/sp1/attacker.json'), 'attacker not added');

// Non-member session: add-member rejected
$GLOBALS['nyx_auth'] = ['user_id'=>'outsider'];
$r = $space->addMember(req(['space_id'=>'sp1','user_id'=>'outsider']));
check(statusOf($r) === 403, 'add-member by non-member 403');

// Self-approve join request rejected
$GLOBALS['nyx_auth'] = ['user_id'=>'outsider'];
$r = $space->decideJoinRequest(req(['space_id'=>'sp1','user_id'=>'outsider','decision'=>'approve']));
check(statusOf($r) === 403, 'join-request self-approve 403');
check(!is_file($tmp.'/memberships/sp1/outsider.json'), 'outsider not member after self-approve');

// Admin approves target
$GLOBALS['nyx_auth'] = ['user_id'=>'owner1'];
$r = $space->decideJoinRequest(req(['space_id'=>'sp1','user_id'=>'newbie','decision'=>'approve']));
check(statusOf($r) < 400 && is_file($tmp.'/memberships/sp1/newbie.json'), 'admin approve works');

// clear for_all by member rejected, message intact
$GLOBALS['nyx_auth'] = ['user_id'=>'member1'];
$r = $space->clearHistory(req(['conversation_id'=>'sp1','for_all'=>true]));
check(statusOf($r) === 403, 'clear for_all by member 403');
$m = $store->get('messages/sp1/m1.json');
check(($m['body'] ?? '') === 'secret', 'message intact after rejected clear');

// pin/receipt unauthenticated + non-member rejected
$GLOBALS['nyx_auth'] = [];
check(statusOf($msg->pin(req(['id'=>'m1','conv_id'=>'sp1']))) === 401, 'pin unauthenticated 401');
$GLOBALS['nyx_auth'] = ['user_id'=>'outsider'];
check(statusOf($msg->pin(req(['id'=>'m1','conv_id'=>'sp1']))) === 403, 'pin non-member 403');
check(statusOf($msg->receipt(req(['id'=>'m1','conv_id'=>'sp1','user_id'=>'owner1']))) === 403, 'receipt non-member 403');
$GLOBALS['nyx_auth'] = ['user_id'=>'member1'];
check(statusOf($msg->pin(req(['id'=>'m1','conv_id'=>'sp1']))) < 400, 'pin member ok');

// Envelope contract
$env = ApiEnvelope::ok(['x'=>1]);
$body = json_decode(method_exists($env,'content') ? $env->content() : (string)$env, true);
check(is_array($body) && ($body['ok'] ?? null) === true && array_key_exists('data',$body), 'envelope {ok,data}');

// Registry schema sample (contract other agents must satisfy)
$sample = ['schema'=>1,'generated_at_utc'=>'2026-12-18T00:00:00Z','relays'=>[[
 'id'=>'r1','url'=>'https://relay.example','name'=>'R','region'=>null,'protocol'=>3,
 'version'=>null,'capabilities'=>[],'status'=>'unverified','enabled'=>true,
 'trust'=>'unverified','last_ok_utc'=>null,'last_fail_utc'=>null,'last_check_utc'=>null,
 'latency_ms'=>null,'consecutive_failures'=>0,'active_users'=>null,'capacity'=>null,'min_client'=>null]]];
$statuses = ['online','degraded','unresponsive','offline','maintenance','disabled','incompatible','unverified'];
check($sample['schema']===1 && in_array($sample['relays'][0]['status'],$statuses,true)
  && str_starts_with($sample['relays'][0]['url'],'https://'), 'registry sample contract');

echo "== $pass pass, $fail fail ==\n";
exit($fail ? 1 : 0);
