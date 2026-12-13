<?php

namespace TrustPortIdentity\Beacon;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces TrustPort Beacon AI Defender decisions and local attack heuristics
 * before requests reach application routes.
 */
class DefenderMiddleware
{
    public function __construct(
        private readonly DefenderClient $defender,
        private readonly BeaconClient $beacon,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->defender->isEnabled() || $this->shouldIgnore($request)) {
            return $next($request);
        }

        $this->defender->syncDecisions();
        $ip = $this->defender->extractIp($request);

        $blockReason = $this->defender->checkIp($ip) ?? $this->defender->checkLocalHeuristics($request);
        if ($blockReason !== null) {
            $this->defender->incrementBlockedCount();
            $this->reportSecurityBlock($request, $ip, $blockReason);

            if (!$this->defender->isSimulated()) {
                return response()->json([
                    'error' => 'forbidden',
                    'code' => 'BEACON_DEFENDER_BLOCKED',
                    'message' => 'Access restricted by TrustPort Beacon AI Defender firewall.',
                    'reason' => $blockReason,
                ], $this->defender->getBlockStatusCode(), [
                    'X-Beacon-Defender' => 'blocked',
                ]);
            }
        }

        $response = $next($request);

        $status = $response->getStatusCode();
        $arrestReason = $this->defender->recordSuspiciousStatus($ip, $status, '/' . ltrim($request->path(), '/'));
        if ($arrestReason !== null) {
            $this->reportSecurityBlock($request, $ip, $arrestReason);
        }

        return $response;
    }

    private function reportSecurityBlock(Request $request, string $ip, string $reason): void
    {
        try {
            $trace = new ActiveTrace($request->header('traceparent'));
            $this->beacon->report($trace, [
                'method' => $request->method(),
                'url' => $request->fullUrl(),
                'ip' => $ip,
                'user_agent' => (string) $request->userAgent(),
                'status_code' => $this->defender->getBlockStatusCode(),
            ], 0.1, [
                'type' => 'BeaconDefenderBlocked',
                'message' => $reason,
                'handled' => true,
            ]);
        } catch (\Throwable) {
        }
    }

    private function shouldIgnore(Request $request): bool
    {
        $patterns = config('beacon.ignore_paths', ['up', 'health', 'api/health']);
        foreach ((array) $patterns as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern !== '' && $request->is($pattern)) {
                return true;
            }
        }

        return false;
    }
}
