<?php
declare(strict_types=1);

namespace Nyx\Modules\Federation\Infrastructure\Mesh;

use Nyx\Core\Security\SsrfGuard;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Storage\FileStore;

/**
 * Real peer-based mesh view: topology is the registered peer list, heal
 * re-checks each trusted peer's health endpoint (SSRF-guarded, no
 * redirects) and records the observed status. No fabricated topology.
 */
final class MeshEngineAdapter
{
    public function __construct(private string $legacyDir = '', private string $dataDir = '')
    {
        if ($this->dataDir === '' && defined('DATA_DIR')) {
            $this->dataDir = DATA_DIR;
        }
    }

    /** @return list<array<string,mixed>> */
    private function nodes(FileStore $store): array
    {
        $topo = $store->get('topology/nodes.json') ?? ['nodes' => []];
        $nodes = is_array($topo['nodes'] ?? null) ? $topo['nodes'] : [];
        return array_values(array_filter($nodes, 'is_array'));
    }

    /** @return array<string,mixed> */
    public function topology(): array
    {
        $nodes = $this->nodes(new FileStore($this->dataDir));
        return [
            'nodes' => $nodes,
            'count' => count($nodes),
            'trusted_count' => count(array_filter($nodes, static fn ($n) => !empty($n['trusted']))),
            'source' => 'registered-peers',
        ];
    }

    /** Re-check trusted peers and persist observed status/latency.
     *  @return array<string,mixed> */
    public function heal(): array
    {
        $store = new FileStore($this->dataDir);
        $nodes = $this->nodes($store);
        $guard = new SsrfGuard();
        $checked = 0;
        $reachable = 0;
        foreach ($nodes as &$n) {
            if (empty($n['trusted']) || empty($n['url'])) {
                continue;
            }
            $checked++;
            $t0 = microtime(true);
            $res = $guard->fetch(rtrim((string)$n['url'], '/') . '/api/v3/health', 5, 65536);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $ok = $res !== null && $res[0] >= 200 && $res[0] < 300;
            $n['status'] = $ok ? 'online' : 'unresponsive';
            $n['last_check_ms'] = ApiEnvelope::nowMs();
            $n['last_latency_ms'] = $ok ? $ms : null;
            if ($ok) {
                $n['last_ok_ms'] = ApiEnvelope::nowMs();
                $reachable++;
            }
        }
        unset($n);
        $store->put('topology/nodes.json', ['nodes' => $nodes, 'updated_ms' => ApiEnvelope::nowMs()]);
        return [
            'status' => $checked === 0 ? 'no_trusted_peers' : 'checked',
            'checked' => $checked,
            'reachable' => $reachable,
            'unreachable' => $checked - $reachable,
        ];
    }
}
