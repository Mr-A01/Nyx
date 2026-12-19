<?php
declare(strict_types=1);

namespace Nyx\Core\Security;

/**
 * SSRF destination validation for outbound peer/relay requests.
 *
 * A URL is allowed only when the scheme is http/https, the host is not a
 * local/internal name, and EVERY address the host resolves to (A + AAAA)
 * is a public unicast address. Mixed public/private answers are rejected
 * (DNS-rebinding defence). Private destinations are permitted only when
 * the operator explicitly sets NYX_ALLOW_PRIVATE_PEERS=1.
 *
 * Callers must additionally disable redirects (or revalidate each hop with
 * this guard), verify TLS, and cap timeouts/response size; see fetch().
 */
final class SsrfGuard
{
    /** @var null|callable(string): list<string> */
    private $resolver;

    /** @param null|callable(string): list<string> $resolver injectable for tests */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    public static function allowPrivate(): bool
    {
        return filter_var(getenv('NYX_ALLOW_PRIVATE_PEERS') ?: 'false', FILTER_VALIDATE_BOOLEAN);
    }

    /** Returns null when allowed, otherwise a machine-readable reason. */
    public function checkUrl(string $url, ?bool $allowPrivate = null): ?string
    {
        $allowPrivate ??= self::allowPrivate();
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return 'invalid_url';
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return 'scheme_not_allowed';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'userinfo_not_allowed';
        }
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return 'missing_host';
        }
        // parse_url() itself rejects ports > 65535 (returns false above).
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1) {
            return 'invalid_port';
        }
        if (!$allowPrivate && ($host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal'))) {
            return 'local_hostname';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);
        if ($ips === []) {
            return 'dns_no_records';
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip) && !$allowPrivate) {
                return 'non_public_address';
            }
        }
        return null;
    }

    public function isSafeUrl(string $url, ?bool $allowPrivate = null): bool
    {
        return $this->checkUrl($url, $allowPrivate) === null;
    }

    /** @return list<string> */
    public function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host); // callable contract: list<string>
        }
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
                    if (is_string($ip) && $ip !== '') {
                        $ips[] = $ip;
                    }
                }
            }
        }
        if ($ips === []) {
            $byName = @gethostbynamel($host);
            if (is_array($byName)) {
                $ips = $byName;
            }
        }
        return array_values(array_unique($ips));
    }

    /** Public unicast only: rejects loopback/private/link-local/multicast/reserved/metadata. */
    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // IPv4-mapped / compatible IPv6: judge by the embedded IPv4.
            if (str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")
                || str_starts_with($packed, str_repeat("\x00", 12))) {
                return self::isPublicIp(implode('.', unpack('C4', substr($packed, 12)) ?: []));
            }
            $b = array_values(unpack('C16', $packed) ?: []);
            if ($b === []) {
                return false;
            }
            if ($packed === inet_pton('::1') || $packed === inet_pton('::')) {
                return false; // loopback / unspecified
            }
            if (($b[0] & 0xfe) === 0xfc) {
                return false; // fc00::/7 unique-local
            }
            if ($b[0] === 0xfe && ($b[1] & 0xc0) === 0x80) {
                return false; // fe80::/10 link-local
            }
            if ($b[0] === 0xff) {
                return false; // ff00::/8 multicast
            }
            if ($b[0] === 0x20 && $b[1] === 0x01 && $b[2] === 0x0d && $b[3] === 0xb8) {
                return false; // 2001:db8::/32 documentation
            }
            if ($b[0] === 0x01 && $b[1] === 0x00) {
                return false; // 100::/64 discard-only (approx. via first 16 bits 0100)
            }
            return ($b[0] & 0xe0) === 0x20; // only 2000::/3 global unicast
        }
        $o = array_values(unpack('C4', $packed) ?: []);
        if (count($o) !== 4) {
            return false;
        }
        [$a, $b] = [$o[0], $o[1]];
        if ($a === 0 || $a === 10 || $a === 127) {
            return false; // unspecified-net / private / loopback
        }
        if ($a === 172 && $b >= 16 && $b <= 31) {
            return false; // private
        }
        if ($a === 192 && $b === 168) {
            return false; // private
        }
        if ($a === 169 && $b === 254) {
            return false; // link-local incl. cloud metadata 169.254.169.254
        }
        if ($a === 100 && $b >= 64 && $b <= 127) {
            return false; // CGNAT shared address space
        }
        if ($a === 192 && $b === 0) {
            return false; // 192.0.0.0/24 + TEST-NET-1 192.0.2.0/24
        }
        if ($a === 198 && ($b === 18 || $b === 19 || $b === 51)) {
            return false; // benchmarking / TEST-NET-2
        }
        if ($a === 203 && $b === 0) {
            return false; // TEST-NET-3
        }
        if ($a >= 224) {
            return false; // multicast + reserved + broadcast
        }
        return true;
    }

    /**
     * Guarded GET: validates destination, no redirects, TLS verified,
     * bounded timeout and response size. Returns [status, body] or null.
     *
     * @return array{0:int,1:string}|null
     */
    public function fetch(string $url, int $timeoutSec = 5, int $maxBytes = 262144): ?array
    {
        if (!$this->isSafeUrl($url) || !function_exists('curl_init')) {
            return null;
        }
        $body = '';
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => max(1, $timeoutSec),
            CURLOPT_CONNECTTIMEOUT => min(3, max(1, $timeoutSec)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: NYX-RelayProbe/1'],
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0; // abort: response too large
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ok === false) {
            return null;
        }
        return [$code, $body];
    }
}
