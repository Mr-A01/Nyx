<?php
declare(strict_types=1);
namespace Nyx\Modules\Administration\Presentation\Http\Controllers;
use Nyx\Core\Http\Request; use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Storage\FileStore;
use Nyx\Shared\Infrastructure\Http\AuthContext;
use Nyx\Core\Maintenance\DataGc;
use Nyx\Modules\Mining\Domain\ActivityMeter;
use Nyx\Core\Security\SsrfGuard;
use Nyx\Core\Security\Authentication\AdminAuthenticator;
use Nyx\Modules\Updates\Infrastructure\Manifest\UpdateService;
final class OpsController {
    /** SSRF-guarded probe: validated destination, no redirects, capped. */
    private static function probe(string $base): array {
        $t0=microtime(true);
        $res=(new SsrfGuard())->fetch($base.'/api/v3/health',5,65536);
        $ms=(int)round((microtime(true)-$t0)*1000);
        if($res===null) return [false,0,$ms,null];
        $data=json_decode($res[1],true);
        $health=is_array($data['data']??null)?$data['data']:null;
        return [$res[0]>=200&&$res[0]<300,$res[0],$ms,$health];
    }
    /** Only measured/observed values; unknown metrics are null, never invented. */
    private static function relayRow(string $host, string $base, bool $ok, int $ms, int $now, bool $isSelf=false, ?array $health=null): array {
        $st = $isSelf ? 'ok' : ($ok ? ($ms>2500?'warn':'ok') : 'crit');
        return [
            'id'=>'nyx-'.preg_replace('/[^a-z0-9]/i','',$host?:'node'),
            'name'=>$host?:$base,'endpoint'=>$base,
            'country'=>null,'city'=>null,'latitude'=>null,'longitude'=>null,
            'location_verified'=>false,
            'status'=>$st,
            'status_reason'=>$isSelf?'Local observer (client measures RTT)':($ok?($st==='warn'?'Elevated latency':'Reachable'):'Unreachable'),
            'observed_at'=>$now,'last_success_at'=>($ok||$isSelf)?$now:null,
            'latency_ms'=>$isSelf?null:($ok?$ms:null),
            'latency_p50'=>null,'latency_p95'=>null,
            'success_rate'=>null,'uptime_percent'=>null,
            'uptime_24h'=>null,'uptime_7d'=>null,'uptime_30d'=>null,
            'incidents_30d'=>null,
            'active_users'=>is_array($health)&&isset($health['active_users'])?$health['active_users']:null,
            'capacity'=>is_array($health)&&isset($health['capacity'])?$health['capacity']:null,
            'is_self'=>$isSelf,'protocol_version'=>'3',
            'software_version'=>is_array($health)&&!empty($health['version'])?(string)$health['version']:null,
        ];
    }
    /** Distinct users with a live session seen in the last 5 minutes; null if unmeasurable. */
    public static function activeUsers(string $dataDir): ?int {
        $dir=rtrim($dataDir,'/').'/sessions';
        if($dataDir===''||!is_dir($dir)) return null;
        $now=ApiEnvelope::nowMs(); $users=[];
        foreach(glob($dir.'/*.json')?:[] as $f){
            $rec=json_decode((string)@file_get_contents($f),true);
            if(!is_array($rec)) continue;
            $exp=(int)($rec['expires_ms']??0);
            if($exp>0&&$exp<$now) continue;
            $seen=(int)($rec['last_seen_ms']??$rec['touched_ms']??$rec['created_ms']??0);
            if($seen>=$now-300000&&!empty($rec['user_id'])) $users[(string)$rec['user_id']]=true;
        }
        return count($users);
    }
    public function root(Request $r): JsonResponse {
        return ApiEnvelope::ok(['service'=>'nyx-relay','version'=>defined('NYX_VERSION')?NYX_VERSION:'1.44.0-modular','protocol'=>3,'host'=>$_SERVER['HTTP_HOST']??'localhost','time_ms'=>ApiEnvelope::nowMs(),'status'=>'ok']);
    }
    public function info(Request $r): JsonResponse {
        return ApiEnvelope::ok(['service'=>'nyx-relay','version'=>defined('NYX_VERSION')?NYX_VERSION:'1.44.0-modular','protocol'=>3,'architecture'=>'app-modules']);
    }
    public function health(Request $r): JsonResponse {
        $dataDir = defined('DATA_DIR') ? DATA_DIR : (defined('NYX_DATA_DIR') ? NYX_DATA_DIR : '');
        $peers = 0; $writable = false; $dbOk = false;
        if ($dataDir !== '' && is_dir($dataDir)) {
            $probe = rtrim($dataDir,'/').'/.health_probe';
            $writable = @file_put_contents($probe, (string)ApiEnvelope::nowMs(), LOCK_EX) !== false;
            if ($writable) {
                $realDir = realpath($dataDir);
                $realProbe = realpath($probe);
                if ($realDir !== false && $realProbe !== false
                    && dirname($realProbe) === $realDir
                    && basename($realProbe) === '.health_probe') {
                    @unlink($realProbe);
                }
            }
            try {
                $store = new FileStore($dataDir);
                $t = $store->get('topology/nodes.json');
                $dbOk = true; // store readable (null = empty store, still readable)
                if (is_array($t['nodes'] ?? null)) $peers = count($t['nodes']);
            } catch (\Throwable $e) { $dbOk = false; }
        }
        $maintenance = filter_var(getenv('NYX_MAINTENANCE') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        $ok = $dbOk && $writable && !$maintenance;
        $status = $maintenance ? 'maintenance' : ($ok ? 'ok' : 'degraded');
        $active = self::activeUsers($dataDir);
        $capacityRaw = getenv('NYX_RELAY_CAPACITY');
        $capacity = ($capacityRaw !== false && (int)$capacityRaw > 0) ? (int)$capacityRaw : null;
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $relayId = trim((string)(getenv('NYX_RELAY_ID') ?: ''));
        if ($relayId === '') $relayId = 'nyx-' . substr(hash('sha256', $host !== '' ? $host : 'relay'), 0, 16);
        return ApiEnvelope::ok([
            'relay_id' => $relayId,
            'status' => $status,
            'ok' => $ok,
            'service' => 'nyx-relay',
            'version' => UpdateService::currentVersion(),
            'protocol' => 3,
            'data_writable' => $writable,
            'db_ok' => $dbOk,
            'active_users' => $active,
            'capacity' => $capacity,
            'load_pct' => ($active !== null && $capacity !== null) ? round($active * 100.0 / $capacity, 2) : null,
            'capabilities' => ['messaging','e2ee','federation','groups','group-affinity-v1'],
            'peers_configured' => $peers,
            'time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'time_ms' => ApiEnvelope::nowMs(),
        ], $ok || $maintenance ? 200 : 503);
    }
    public function selftest(Request $r): JsonResponse {
        try { ActivityMeter::make()->record('selftest_pass', 1); } catch (\Throwable $e) {}
        $dataDir = defined('DATA_DIR') ? DATA_DIR : '';
        $basePath = defined('NYX_BASE') ? NYX_BASE : dirname(__DIR__, 6);
        $peers = 0;
        $store = new FileStore($dataDir);
        try {
            $t = $store->get('topology/nodes.json');
            if (is_array($t['nodes'] ?? null)) {
                $peers = count($t['nodes']);
            }
        } catch (\Throwable $e) {
        }
        $deep = ['ok' => false, 'tests' => []];
        try {
            $deep = (new \Nyx\Core\Health\SelfTest($basePath, $store))->run();
        } catch (\Throwable $e) {
            $deep = ['ok' => false, 'tests' => ['exception' => $e->getMessage()]];
        }
        $checks = array_merge([
            'peers_configured' => $peers,
            'version' => defined('NYX_VERSION') ? NYX_VERSION : '1.45.0-scale',
            'protocol' => defined('NYX_PROTOCOL') ? NYX_PROTOCOL : 3,
        ], is_array($deep['tests'] ?? null) ? $deep['tests'] : []);
        $ok = ($deep['ok'] ?? false) === true;
        return ApiEnvelope::ok(['ok' => $ok, 'checks' => $checks]);
    }
    public function metrics(Request $r): JsonResponse {
        return ApiEnvelope::ok(['time_ms'=>ApiEnvelope::nowMs(),'memory_bytes'=>memory_get_usage(true)]);
    }
    public function network(Request $r): JsonResponse {
        $store=new FileStore(defined('DATA_DIR')?DATA_DIR:'');
        $topo=$store->get('topology/nodes.json')??['nodes'=>[]];
        $selfHost=strtolower((string)($_SERVER['HTTP_HOST']??''));
        if(str_contains($selfHost,':')) $selfHost=explode(':',$selfHost,2)[0];
        $selfBase = rtrim('https://'.$selfHost.'/nyx','/');
        $now=ApiEnvelope::nowMs();
        $peers=[]; $relays=[];
        if($selfHost!==''){
            $relays[]=self::relayRow($selfHost,$selfBase,true,0,$now,true);
            $peers[]=['url'=>$selfBase,'host'=>$selfHost,'ok'=>true,'http'=>200,'latency_ms'=>null,'is_self'=>true];
        }
        foreach(($topo['nodes']??[]) as $n){
            if(!is_array($n)||empty($n['url'])) continue;
            $base=rtrim((string)$n['url'],'/');
            $host=strtolower((string)($n['host']??parse_url($base,PHP_URL_HOST)?:''));
            if($host!==''&&$selfHost!==''&&($host===$selfHost||str_contains($base,'//'.$selfHost))) continue;
            [$ok,$code,$ms,$peerHealth]=self::probe($base);
            $peers[]=['url'=>$base,'host'=>$host,'ok'=>$ok,'http'=>$code,'latency_ms'=>$ms,'is_self'=>false];
            if($ok){ try{ ActivityMeter::make()->record('peer_heartbeat',1); ActivityMeter::make()->record('relay_probe',1);}catch(\Throwable $e){} }
            $relays[]=self::relayRow($host,$base,$ok,$ms,$now,false,is_array($peerHealth)?$peerHealth:null);
        }
        $links=[];
        for($i=0;$i<count($relays);$i++){
            for($j=$i+1;$j<count($relays);$j++){
                $a=$relays[$i]; $b=$relays[$j];
                $bothOk=($a['status']??'')!=='crit' && ($b['status']??'')!=='crit';
                $links[]=[
                    'a'=>$a['id'],'b'=>$b['id'],
                    'source'=>$a['id'],'target'=>$b['id'],
                    'from'=>$a['name'],'to'=>$b['name'],'name'=>$b['name'],
                    'status'=>$bothOk?'ok':'crit',
                    'remote_version'=>$b['software_version']??null,
                ];
            }
        }
        $up=count(array_filter($relays,static fn($x)=>($x['status']??'')!=='crit'));
        $warn=count(array_filter($relays,static fn($x)=>($x['status']??'')==='warn'));
        $crit=count(array_filter($relays,static fn($x)=>($x['status']??'')==='crit'));
        $okc=count(array_filter($relays,static fn($x)=>($x['status']??'')==='ok'));
        $health=$crit && !$okc ? 'crit' : (($warn||$crit)?'warn':'ok');
        return ApiEnvelope::ok([
            'time_ms'=>$now,'peers'=>$peers,'relays'=>$relays,'links'=>$links,
            'count'=>count($relays),'online'=>$up,
            'mesh_health'=>$health,'network_health'=>$health,
            'counts'=>['relays'=>count($relays),'ok'=>$okc,'warn'=>$warn,'crit'=>$crit],
            'generated_at'=>$now,'demo'=>false,'observer'=>$selfHost?:'localhost',
            'version'=>defined('NYX_VERSION')?NYX_VERSION:'1.44.0-modular',
        ]);
    }

    /**
     * Manual maintenance GC — admin only (X-Nyx-Admin-Token, same pattern as
     * federation peer revocation). Also runs opportunistically on traffic.
     */
    public function gc(Request $r): JsonResponse
    {
        $dataRoot = defined('DATA_DIR') ? DATA_DIR : '';
        $admin = new AdminAuthenticator($dataRoot);
        if (!$admin->check((string)($r->header('X-Nyx-Admin-Token') ?? ''))) {
            return ApiEnvelope::error('unauthorized', 401);
        }
        $stats = DataGc::make()->run(200);
        $stats['operator'] = 'admin';
        $stats['ran_ms'] = ApiEnvelope::nowMs();
        return ApiEnvelope::ok($stats);
    }
}
