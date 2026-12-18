<?php
declare(strict_types=1);

namespace Nyx\Modules\Updates\Infrastructure\Manifest;

use Nyx\Core\Security\SsrfGuard;
use Nyx\Shared\Infrastructure\Storage\FileStore;

/**
 * Real update check against the official GitHub releases of MHDLabs/Nyx.
 * Cached for one hour. On any failure status is explicitly "unknown" with
 * update_available=null — never a fabricated false.
 */
final class UpdateService
{
    private const CACHE_TTL_MS = 3_600_000;
    private const RELEASES_URL = 'https://api.github.com/repos/MHDLabs/Nyx/releases?per_page=20';

    public function __construct(private FileStore $store) {}

    public static function currentVersion(): string
    {
        if (defined('NYX_VERSION')) {
            return (string)NYX_VERSION;
        }
        $f = dirname(__DIR__, 4) . '/VERSION';
        $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
        return $v !== '' ? $v : 'unknown';
    }

    /** Numeric dotted prefix, e.g. "1.45.0-scale" -> "1.45.0". */
    public static function numericVersion(string $v): ?string
    {
        return preg_match('/(\d+(?:\.\d+){1,3})/', $v, $m) ? $m[1] : null;
    }

    /** @return array<string,mixed> */
    public function currentCheck(bool $forceRefresh = false): array
    {
        $current = self::currentVersion();
        $now = (int)floor(microtime(true) * 1000);
        $cache = $this->store->get('.update_check_cache.json');
        if (!$forceRefresh && is_array($cache) && (int)($cache['checked_ms'] ?? 0) > $now - self::CACHE_TTL_MS
            && ($cache['current_version'] ?? null) === $current) {
            return $cache;
        }
        $result = [
            'current_version' => $current,
            'protocol' => defined('NYX_PROTOCOL') ? NYX_PROTOCOL : 3,
            'latest_version' => null,
            'update_available' => null,
            'status' => 'unknown',
            'checked_ms' => $now,
            'source' => 'github-releases:MHDLabs/Nyx',
        ];
        $fetch = (new SsrfGuard())->fetch(self::RELEASES_URL, 5, 524288);
        if ($fetch !== null && $fetch[0] === 200) {
            $releases = json_decode($fetch[1], true);
            if (is_array($releases)) {
                $latest = null;
                foreach ($releases as $rel) {
                    if (!is_array($rel) || !empty($rel['draft']) || !empty($rel['prerelease'])) {
                        continue;
                    }
                    $tag = (string)($rel['tag_name'] ?? '');
                    if (str_starts_with($tag, 'client-')) {
                        continue; // client releases are not relay updates
                    }
                    $ver = self::numericVersion($tag);
                    if ($ver !== null && ($latest === null || version_compare($ver, $latest, '>'))) {
                        $latest = $ver;
                    }
                }
                $curNum = self::numericVersion($current);
                $result['latest_version'] = $latest;
                if ($latest !== null && $curNum !== null) {
                    $result['update_available'] = version_compare($latest, $curNum, '>');
                    $result['status'] = $result['update_available'] ? 'update_available' : 'up_to_date';
                } elseif ($latest === null) {
                    $result['status'] = 'no_relay_release';
                }
            }
        }
        $this->store->put('.update_check_cache.json', $result);
        return $result;
    }
}
