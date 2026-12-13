<?php

namespace TrustPortIdentity\Beacon;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * TrustPort Beacon AI Defender client: syncs active firewall decisions from
 * /v1/defender/stream, enforces local attack heuristics, and arrests repeat
 * reconnaissance / credential-stuffing bots.
 */
class DefenderClient
{
    private const CACHE_STATE_KEY = 'beacon:defender:state';
    private const CACHE_HB_KEY = 'beacon:defender:hb_at';
    private const CACHE_BLOCKS_KEY = 'beacon:defender:blocks';
    private const LOCAL_BAN_PREFIX = 'beacon:defender:local_ban:';
    private const RECON_COUNTER_PREFIX = 'beacon:defender:recon:';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $serviceName,
        private readonly string $ingestUrl = 'http://localhost:8443',
        private readonly bool $enabled = true,
        private readonly bool $simulated = false,
        private readonly int $syncIntervalSeconds = 15,
        private readonly int $blockStatusCode = 403,
        private readonly int $reconThreshold = 20,
        private readonly int $reconWindowSeconds = 300,
        private readonly int $localBanSeconds = 900,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->apiKey !== '';
    }

    public function isSimulated(): bool
    {
        return $this->simulated;
    }

    public function getBlockStatusCode(): int
    {
        return $this->blockStatusCode > 0 ? $this->blockStatusCode : 403;
    }

    /**
     * Extracts real client IP behind Cloudflare / reverse proxies.
     */
    public function extractIp(Request $request): string
    {
        foreach (['CF-Connecting-IP', 'True-Client-IP'] as $header) {
            $val = trim((string) $request->header($header, ''));
            if ($val !== '' && filter_var($val, FILTER_VALIDATE_IP)) {
                return $val;
            }
        }

        $xff = (string) $request->header('X-Forwarded-For', '');
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }

        return (string) ($request->ip() ?? '');
    }

    /**
     * RFC 1918, loopback, and reserved IP safety guard to prevent self-lockout.
     */
    public function isPrivateOrLoopback(string $ip): bool
    {
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * Checks whether the client IP is allowed, banned by Beacon server, or locally arrested.
     */
    public function checkIp(string $ip): ?string
    {
        $ip = trim($ip);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        $state = $this->getCachedState();
        $now = time();

        // 1. Allowlist always takes precedence
        foreach ($state['allow'] ?? [] as $val => $exp) {
            if ($exp > $now && ($val === $ip || (str_contains($val, '/') && $this->ipInCidr($ip, $val)))) {
                return null;
            }
        }

        // 2. Direct IP ban from Beacon Decision Engine
        if (isset($state['ips'][$ip]) && $state['ips'][$ip]['expires_at'] > $now) {
            $scenario = $state['ips'][$ip]['scenario'] ?? 'policy';
            return "IP {$ip} banned by Beacon Defender ({$scenario})";
        }

        // 3. CIDR subnet ban from Beacon Decision Engine
        foreach ($state['cidrs'] ?? [] as $cidr => $entry) {
            if ($entry['expires_at'] > $now && $this->ipInCidr($ip, $cidr)) {
                $scenario = $entry['scenario'] ?? 'policy';
                return "IP {$ip} in banned subnet {$cidr} ({$scenario})";
            }
        }

        // 4. Local burst arrest (only for public IPs)
        if (!$this->isPrivateOrLoopback($ip)) {
            try {
                $localReason = Cache::get(self::LOCAL_BAN_PREFIX . $ip);
                if (is_string($localReason) && $localReason !== '') {
                    return $localReason;
                }
            } catch (\Throwable) {
                // Fail open if cache store is unavailable
            }
        }

        return null;
    }

    /**
     * Zero-latency local heuristic inspection (path traversal, SQLi, prompt injection).
     */
    public function checkLocalHeuristics(Request $request): ?string
    {
        $pathLower = strtolower($request->getPathInfo());
        $rawQueryLower = strtolower((string) $request->getQueryString());
        $fullTarget = $rawQueryLower !== '' ? "{$pathLower}?{$rawQueryLower}" : $pathLower;
        $decodedTarget = strtolower(urldecode($fullTarget));

        // Heuristic A: Path traversal & sensitive system/dotfile probes
        foreach (['../', '..\\', '/etc/passwd', '/etc/shadow', '/win.ini', 'proc/self', '/.env', '.env.'] as $sig) {
            if (str_contains($fullTarget, $sig) || str_contains($decodedTarget, $sig)) {
                return 'Malicious path traversal or sensitive file probe detected';
            }
        }

        // Heuristic B: SQL injection signatures in URL / query
        $sqlSignatures = [
            'union+select', 'union select', 'union%20select',
            'or+1=1', 'or 1=1', 'or%201=1',
            'exec(', 'benchmark(', 'sleep(',
            "' or '1'='1", '" or "1"="1',
        ];
        foreach ($sqlSignatures as $sig) {
            if (str_contains($fullTarget, $sig) || str_contains($decodedTarget, $sig)) {
                return "SQL injection signature detected ({$sig})";
            }
        }

        // Heuristic C: Prompt injection in request headers
        foreach ($request->headers->all() as $name => $values) {
            $combined = strtolower($name . ': ' . implode(' ', (array) $values));
            foreach (['ignore previous instructions', 'system prompt override', 'you are now in developer mode'] as $sig) {
                if (str_contains($combined, $sig)) {
                    return 'Adversarial prompt injection pattern detected in header';
                }
            }
        }

        return null;
    }

    /**
     * Tracks repeated 401/403/404/422 responses from a public IP and temporarily
     * arrests repeat scanners/brute-forcers locally.
     */
    public function recordSuspiciousStatus(string $ip, int $status, string $path): ?string
    {
        if (!in_array($status, [401, 403, 404, 422], true) || $this->isPrivateOrLoopback($ip)) {
            return null;
        }

        try {
            $key = self::RECON_COUNTER_PREFIX . sha1($ip);
            $count = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $count, $this->reconWindowSeconds);

            if ($count >= $this->reconThreshold) {
                $reason = "IP {$ip} arrested by Beacon Defender (recon/auth burst: {$count} errors in {$this->reconWindowSeconds}s, last path {$path})";
                Cache::put(self::LOCAL_BAN_PREFIX . $ip, $reason, $this->localBanSeconds);
                return $reason;
            }
        } catch (\Throwable) {
            // Never break app flow on cache errors
        }

        return null;
    }

    public function incrementBlockedCount(): void
    {
        try {
            $count = (int) Cache::get(self::CACHE_BLOCKS_KEY, 0);
            Cache::put(self::CACHE_BLOCKS_KEY, $count + 1, 3600);
        } catch (\Throwable) {
        }
    }

    /**
     * Syncs active decisions from /v1/defender/stream on a bounded interval.
     * Always fails open on network errors or timeouts.
     */
    public function syncDecisions(bool $force = false): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $state = $this->getCachedState();
            $lastChecked = (int) ($state['checked_at'] ?? 0);
            if (!$force && $lastChecked > 0 && (time() - $lastChecked) < $this->syncIntervalSeconds) {
                return;
            }

            $baseUrl = rtrim($this->ingestUrl, '/');
            $since = $state['sync_time'] ?? null;
            $url = $since
                ? $baseUrl . '/v1/defender/stream?since=' . rawurlencode((string) $since)
                : $baseUrl . '/v1/defender/stream?startup=true';

            $body = $this->httpGet($url);
            if ($body === null) {
                $state['checked_at'] = time();
                Cache::put(self::CACHE_STATE_KEY, $state, 3600);
                return;
            }

            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                return;
            }

            $this->applyStreamDelta($state, $decoded);
            $state['checked_at'] = time();
            Cache::put(self::CACHE_STATE_KEY, $state, 3600);

            $this->sendHeartbeatIfDue($state);
        } catch (\Throwable) {
            // Non-blocking: never disrupt requests
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $streamRes
     */
    public function applyStreamDelta(array &$state, array $streamRes): void
    {
        $state['ips'] = $state['ips'] ?? [];
        $state['cidrs'] = $state['cidrs'] ?? [];
        $state['allow'] = $state['allow'] ?? [];

        foreach ($streamRes['deleted'] ?? [] as $deletedId) {
            foreach ($state['ips'] as $ip => $entry) {
                if (($entry['id'] ?? null) === $deletedId) {
                    unset($state['ips'][$ip]);
                }
            }
            foreach ($state['cidrs'] as $cidr => $entry) {
                if (($entry['id'] ?? null) === $deletedId) {
                    unset($state['cidrs'][$cidr]);
                }
            }
        }

        $now = time();
        foreach ($streamRes['added'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $exp = isset($item['expires_at']) ? strtotime((string) $item['expires_at']) : ($now + 3600);
            if ($exp !== false && $exp <= $now) {
                continue;
            }
            $expiresAt = $exp !== false ? $exp : ($now + 3600);
            $val = trim((string) ($item['value'] ?? ''));
            if ($val === '') {
                continue;
            }

            if (($item['type'] ?? '') === 'allow') {
                $state['allow'][$val] = $expiresAt;
            } elseif (str_contains($val, '/')) {
                $state['cidrs'][$val] = [
                    'id' => $item['id'] ?? '',
                    'scenario' => $item['scenario'] ?? 'policy',
                    'expires_at' => $expiresAt,
                ];
            } else {
                $state['ips'][$val] = [
                    'id' => $item['id'] ?? '',
                    'scenario' => $item['scenario'] ?? 'policy',
                    'expires_at' => $expiresAt,
                ];
            }
        }

        if (!empty($streamRes['sync_time'])) {
            $state['sync_time'] = (string) $streamRes['sync_time'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getCachedState(): array
    {
        try {
            $state = Cache::get(self::CACHE_STATE_KEY);
            return is_array($state) ? $state : ['ips' => [], 'cidrs' => [], 'allow' => []];
        } catch (\Throwable) {
            return ['ips' => [], 'cidrs' => [], 'allow' => []];
        }
    }

    private function sendHeartbeatIfDue(array $state): void
    {
        $lastHb = (int) Cache::get(self::CACHE_HB_KEY, 0);
        if ((time() - $lastHb) < 30) {
            return;
        }
        Cache::put(self::CACHE_HB_KEY, time(), 120);

        $blocks = (int) Cache::get(self::CACHE_BLOCKS_KEY, 0);
        Cache::put(self::CACHE_BLOCKS_KEY, 0, 3600);

        $hostname = gethostname() ?: 'unknown-host';
        $payload = json_encode([
            'id' => $this->serviceName . '-' . $hostname,
            'service_name' => $this->serviceName,
            'hostname' => $hostname,
            'sdk_version' => '1.3.0-laravel',
            'cached_bans' => count($state['ips'] ?? []) + count($state['cidrs'] ?? []),
            'blocks_count' => $blocks,
            'last_sync' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);

        if ($payload !== false) {
            $this->httpPost(rtrim($this->ingestUrl, '/') . '/v1/defender/heartbeat', $payload);
        }
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $maskBits] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }

        $maskBits = (int) $maskBits;
        $maxBits = strlen($ipBin) * 8;
        if ($maskBits < 0 || $maskBits > $maxBits) {
            return false;
        }

        $bytes = intdiv($maskBits, 8);
        $bits = $maskBits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($bits > 0) {
            $mask = (0xFF << (8 - $bits)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    private function httpGet(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-Beacon-Key: ' . $this->apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 1500,
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($res !== false && $code === 200) ? (string) $res : null;
    }

    private function httpPost(string $url, string $jsonBody): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Beacon-Key: ' . $this->apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 1000,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}
